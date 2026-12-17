<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnnouncementService
{
    public const TARGET_ROLES = [
        'sales' => 'Sales',
        'sales_coordinator' => 'Koordinator',
        'supervisor' => 'SPV',
        'branch_manager' => 'BM',
        'manager' => 'Manager',
        'ass_manager' => 'Ass. Manager',
        'admin' => 'Admin cabang',
        'pusat' => 'Pusat',
    ];

    public const NOTIFICATION_TYPE = 'announcement';

    /** @return Builder<User> */
    public function recipientQuery(array $roleSlugs): Builder
    {
        $wantsAdminCabang = in_array('admin', $roleSlugs, true);

        return User::query()
            ->where('is_active', true)
            ->where('account_status', AccountStatus::Active->value)
            ->where(function (Builder $query) use ($roleSlugs, $wantsAdminCabang): void {
                $query->whereHas('role', fn (Builder $roleQuery) => $roleQuery->whereIn('slug', $roleSlugs));

                if ($wantsAdminCabang) {
                    $query->orWhere(fn (Builder $staffQuery) => $staffQuery
                        ->where('staff_type', 'admin_cabang')
                        ->whereHas('role', fn (Builder $roleQuery) => $roleQuery->where('slug', 'staff')));
                }
            });
    }

    /** @return Collection<int, User> */
    public function recipients(array $roleSlugs): Collection
    {
        return $this->recipientQuery($roleSlugs)->with(['role:id,slug,name', 'branch:id,name'])->orderBy('name')->get();
    }

    /** @return array<string, int> */
    public function activeUserCountByRole(): array
    {
        $counts = User::query()
            ->where('users.is_active', true)
            ->where('users.account_status', AccountStatus::Active->value)
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->selectRaw('roles.slug as slug, count(*) as total')
            ->groupBy('roles.slug')
            ->pluck('total', 'slug')
            ->map(fn ($total) => (int) $total)
            ->all();

        $staffAdminCabang = User::query()
            ->where('is_active', true)
            ->where('account_status', AccountStatus::Active->value)
            ->where('staff_type', 'admin_cabang')
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'staff'))
            ->count();

        $counts['admin'] = ($counts['admin'] ?? 0) + $staffAdminCabang;

        return $counts;
    }

    /** @return Collection<int, Announcement> */
    public function pendingFor(User $user): Collection
    {
        $roleSlug = $user->role?->slug;
        if ($roleSlug === null) {
            return collect();
        }

        $announcements = Announcement::query()
            ->sent()
            ->with('sentBy:id,name')
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Announcement $announcement) => $this->userMatchesTargets($user, $announcement->target_roles ?? []))
            ->values();

        if ($announcements->isEmpty()) {
            return collect();
        }

        $read = AnnouncementRead::query()
            ->where('user_id', $user->id)
            ->whereIn('announcement_id', $announcements->pluck('id'))
            ->get()
            ->keyBy('announcement_id');

        return $announcements
            ->reject(fn (Announcement $announcement) => $read->get($announcement->id)?->display_version === $announcement->display_version)
            ->values();
    }

    public function markRead(Announcement $announcement, User $user): void
    {
        AnnouncementRead::query()->updateOrCreate(
            [
                'announcement_id' => $announcement->id,
                'user_id' => $user->id,
                'display_version' => $announcement->display_version,
            ],
            ['read_at' => now()],
        );
    }

    public function canReceive(Announcement $announcement, User $user): bool
    {
        return $announcement->isSent()
            && $this->userMatchesTargets($user, $announcement->target_roles ?? []);
    }

    public function userMatchesTargets(User $user, array $roleSlugs): bool
    {
        if (in_array($user->role?->slug, $roleSlugs, true)) {
            return true;
        }

        return in_array('admin', $roleSlugs, true) && $user->isAdminCabang();
    }

    public function send(Announcement $announcement, User $actor): void
    {
        $announcement->forceFill([
            'status' => Announcement::STATUS_SENT,
            'sent_at' => now(),
            'sent_by' => $actor->id,
            'updated_by' => $actor->id,
        ])->save();

        $this->syncNotifications($announcement);
    }

    public function reshow(Announcement $announcement, User $actor): void
    {
        $announcement->forceFill([
            'display_version' => $announcement->display_version + 1,
            'updated_by' => $actor->id,
        ])->save();

        $this->syncNotifications($announcement);
    }

    /**
     * @return array{recipients: Collection<int, User>, read: Collection<int, AnnouncementRead>, unread: Collection<int, User>, read_count: int}
     */
    public function readStats(Announcement $announcement): array
    {
        $recipients = $announcement->isSent()
            ? $this->recipients($announcement->target_roles ?? [])
            : collect();

        $read = AnnouncementRead::query()
            ->where('announcement_id', $announcement->id)
            ->where('display_version', $announcement->display_version)
            ->with('user.role:id,slug,name', 'user.branch:id,name')
            ->orderBy('read_at')
            ->get();

        $readUserIds = $read->pluck('user_id')->all();

        return [
            'recipients' => $recipients,
            'read' => $read,
            'unread' => $recipients->reject(fn (User $user) => in_array($user->id, $readUserIds, true))->values(),
            'read_count' => $read->count(),
        ];
    }

    /** @return Collection<int, Announcement> */
    public function listForManagement(): Collection
    {
        $announcements = Announcement::query()
            ->with(['sentBy:id,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        if ($announcements->isEmpty()) {
            return $announcements;
        }

        $readCounts = AnnouncementRead::query()
            ->join('announcements', 'announcements.id', '=', 'announcement_reads.announcement_id')
            ->whereIn('announcement_reads.announcement_id', $announcements->pluck('id'))
            ->whereColumn('announcement_reads.display_version', 'announcements.display_version')
            ->selectRaw('announcement_reads.announcement_id as announcement_id, count(*) as total')
            ->groupBy('announcement_reads.announcement_id')
            ->pluck('total', 'announcement_id');

        $roleCounts = $this->activeUserCountByRole();

        return $announcements->each(function (Announcement $announcement) use ($readCounts, $roleCounts): void {
            $announcement->setAttribute('recipient_total', collect($announcement->target_roles ?? [])->sum(fn ($slug) => $roleCounts[$slug] ?? 0));
            $announcement->setAttribute('read_total', (int) ($readCounts[$announcement->id] ?? 0));
        });
    }

    public function bodyHtml(string $body): string
    {
        $lines = preg_split('/\R/u', e($body)) ?: [];
        $html = '';
        $list = null;
        $paragraph = [];

        $flushParagraph = function () use (&$paragraph, &$html): void {
            if ($paragraph !== []) {
                $html .= '<p>'.implode('<br>', $paragraph).'</p>';
                $paragraph = [];
            }
        };
        $closeList = function () use (&$list, &$html): void {
            if ($list !== null) {
                $html .= "</{$list}>";
                $list = null;
            }
        };
        $inline = fn (string $text): string => preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text) ?? $text;

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $flushParagraph();
                $closeList();

                continue;
            }

            if (preg_match('/^[-*]\s+(.*)$/', $trimmed, $matches)) {
                $flushParagraph();
                if ($list !== 'ul') {
                    $closeList();
                    $html .= '<ul>';
                    $list = 'ul';
                }
                $html .= '<li>'.$inline($matches[1]).'</li>';

                continue;
            }

            if (preg_match('/^\d+\.\s+(.*)$/', $trimmed, $matches)) {
                $flushParagraph();
                if ($list !== 'ol') {
                    $closeList();
                    $html .= '<ol>';
                    $list = 'ol';
                }
                $html .= '<li>'.$inline($matches[1]).'</li>';

                continue;
            }

            $closeList();
            $paragraph[] = $inline($trimmed);
        }

        $flushParagraph();
        $closeList();

        return $html;
    }

    private function syncNotifications(Announcement $announcement): void
    {
        $recipients = $this->recipientQuery($announcement->target_roles ?? [])->get(['id']);
        $now = now();
        $url = route('announcements.show', $announcement);

        foreach ($recipients->chunk(200) as $chunk) {
            $rows = $chunk->map(fn (User $user) => [
                'user_id' => $user->id,
                'type' => self::NOTIFICATION_TYPE,
                'title' => 'Pengumuman: '.$announcement->title,
                'message' => str($announcement->body)->stripTags()->limit(120)->toString(),
                'action_url' => $url,
                'related_type' => 'announcement',
                'related_id' => $announcement->id,
                'dedupe_key' => 'announcement:'.$announcement->id.':'.$user->id,
                'data' => json_encode(['display_version' => $announcement->display_version]),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            DB::table('user_notifications')->upsert(
                $rows,
                ['dedupe_key'],
                ['title', 'message', 'action_url', 'data', 'read_at', 'updated_at'],
            );
        }

        UserNotification::query()
            ->where('type', self::NOTIFICATION_TYPE)
            ->where('related_type', 'announcement')
            ->where('related_id', $announcement->id)
            ->whereNotIn('user_id', $recipients->pluck('id'))
            ->delete();
    }
}
