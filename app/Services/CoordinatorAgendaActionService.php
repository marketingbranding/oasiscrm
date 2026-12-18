<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ContentItem;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * WP-2.36: aksi per kegiatan oleh Koordinator (fallback SPV/BM, superadmin):
 * pindah tanggal dan hapus/batalkan kegiatan Sales. Mengubah aturan G.7
 * WP-2.27 yang disetujui pemilik (17 Des 2026).
 */
class CoordinatorAgendaActionService
{
    /** @var array<int, string> */
    public const CANCEL_REASONS = [
        'Salah tanggal',
        'Dobel',
        'Salah isi',
        'Tidak jadi dilakukan',
    ];

    public const MOVE_RANGE_DAYS = 14;

    public function __construct(
        private readonly FallbackCoordinatorService $fallback,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesAgendaReceiptService $receipts,
    ) {}

    public function canAct(User $actor, ContentItem $agenda): bool
    {
        // Owner bisa saja terproyeksi sebagian (mis. owner:id,name di panel
        // SPV) sehingga role/status-nya kosong; selalu nilai dari baris penuh.
        $owner = User::query()->find($agenda->owner_user_id) ?? $agenda->owner;

        if ($owner === null
            || (int) $actor->id === (int) $owner->id
            || ! $actor->is_active
            || ! $actor->isAccountActive()
            || (filled($agenda->item_type) && $agenda->item_type !== 'agenda')
            || (filled($agenda->agenda_type) && $agenda->agenda_type !== ContentItem::SALES_AGENDA_TYPE)) {
            return false;
        }

        if ($this->fallback->canActFor($actor, $owner)) {
            return true;
        }

        return $actor->hasPermission('work_planner.manage_all')
            && ! $this->workspaceAccess->isBranchScopedOperator($actor);
    }

    public function assertCanAct(User $actor, ContentItem $agenda): void
    {
        if (! $this->canAct($actor, $agenda)) {
            throw new AuthorizationException('Anda tidak dapat mengubah kegiatan Sales ini.');
        }
    }

    public function move(User $actor, ContentItem $agenda, string $targetDate): ContentItem
    {
        $this->assertCanAct($actor, $agenda);

        return DB::transaction(function () use ($actor, $agenda, $targetDate): ContentItem {
            $current = ContentItem::query()->lockForUpdate()->findOrFail($agenda->id);
            $this->assertCanAct($actor, $current);

            if (in_array($current->status, ['cancelled', 'rescheduled'], true)) {
                throw ValidationException::withMessages(['tanggal_tujuan' => 'Kegiatan yang dibatalkan atau ditunda tidak dapat dipindah.']);
            }

            $from = CarbonImmutable::parse($current->scheduled_date);
            $to = CarbonImmutable::parse($targetDate);

            if ($to->lt($from->subDays(self::MOVE_RANGE_DAYS)) || $to->gt($from->addDays(self::MOVE_RANGE_DAYS))) {
                throw ValidationException::withMessages(['tanggal_tujuan' => 'Tanggal tujuan harus dalam rentang 14 hari dari tanggal kegiatan.']);
            }

            if (filled($current->start_time) && filled($current->end_time)
                && substr((string) $current->end_time, 0, 5) <= substr((string) $current->start_time, 0, 5)) {
                throw ValidationException::withMessages(['tanggal_tujuan' => 'Jam kegiatan melewati tengah malam, tidak dapat dipindah.']);
            }

            $owner = $current->owner;
            if ($owner !== null && filled($current->start_time) && filled($current->end_time)) {
                try {
                    $this->receipts->assertTimeSlotAvailable($owner, $to, substr((string) $current->start_time, 0, 5), substr((string) $current->end_time, 0, 5), $current->id);
                } catch (RuntimeException $exception) {
                    throw ValidationException::withMessages(['tanggal_tujuan' => $exception->getMessage()]);
                }
            }

            $current->forceFill([
                'scheduled_date' => $to->toDateString(),
                'updated_by' => $actor->id,
            ])->save();

            $current->logActivity('agenda_moved_by_coordinator', [
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
            ]);

            $moved = $current->fresh();
            DB::afterCommit(function () use ($moved, $actor, $to): void {
                $label = CarbonImmutable::parse($to->toDateString())->locale('id')->translatedFormat('j F Y');
                UserNotification::create([
                    'user_id' => $moved->owner_user_id,
                    'type' => 'coordinator_agenda_moved',
                    'title' => 'Kegiatan dipindahkan koordinator',
                    'message' => $actor->name.' memindahkan "'.$moved->title.'" ke '.$label.'.',
                    'action_url' => route('sales-agendas.show', $moved),
                    'related_type' => 'content_item',
                    'related_id' => $moved->id,
                    'actor_user_id' => $actor->id,
                    'data' => [
                        'agenda_id' => $moved->id,
                        'title' => $moved->title,
                        'to_date' => $to->toDateString(),
                        'actor_name' => $actor->name,
                    ],
                ]);
            });

            return $moved;
        });
    }

    /**
     * @return array{cancelled: bool}
     */
    public function remove(User $actor, ContentItem $agenda, string $reason, ?string $note): array
    {
        $this->assertCanAct($actor, $agenda);
        $reason = trim($reason);
        $note = filled($note) ? trim((string) $note) : null;

        return DB::transaction(function () use ($actor, $agenda, $reason, $note): array {
            $current = ContentItem::query()->lockForUpdate()->findOrFail($agenda->id);
            $this->assertCanAct($actor, $current);

            $mustCancel = $current->status === 'done'
                || $current->hasActiveEvidence()
                || filled($current->activity_result);

            if (! $mustCancel) {
                // Hapus permanen: catat dulu snapshot kegiatannya di ActivityLog.
                $current->logActivity('agenda_deleted_by_coordinator', [
                    'title' => $current->title,
                    'scheduled_date' => $current->scheduled_date?->toDateString(),
                    'start_time' => $current->start_time ? substr((string) $current->start_time, 0, 5) : null,
                    'end_time' => $current->end_time ? substr((string) $current->end_time, 0, 5) : null,
                    'reason' => $reason,
                    'alasan' => $reason,
                    'keterangan' => $note,
                    'actor_id' => $actor->id,
                    'actor_name' => $actor->name,
                ]);
                $current->tasks()->delete();
                $current->delete();
                $this->notifyRemoved($actor, (int) $agenda->id, (int) $agenda->owner_user_id, (string) $agenda->title, $reason, $note, false);

                return ['cancelled' => false];
            }

            $current->forceFill([
                'status' => 'cancelled',
                'updated_by' => $actor->id,
            ])->save();
            $current->logActivity('agenda_cancelled', [
                'reason' => $reason,
                'alasan' => $reason,
                'keterangan' => $note,
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
            ]);
            $this->notifyRemoved($actor, (int) $current->id, (int) $current->owner_user_id, (string) $current->title, $reason, $note, true);

            return ['cancelled' => true];
        });
    }

    private function notifyRemoved(User $actor, int $agendaId, int $ownerUserId, string $title, string $reason, ?string $note, bool $cancelled): void
    {
        $message = $actor->name.($cancelled ? ' membatalkan "' : ' menghapus "').$title.'": '.$reason.($note ? ' — '.$note : '');
        $callback = function () use ($actor, $agendaId, $ownerUserId, $title, $reason, $note, $cancelled, $message): void {
            UserNotification::create([
                'user_id' => $ownerUserId,
                'type' => $cancelled ? 'coordinator_agenda_cancelled' : 'coordinator_agenda_deleted',
                'title' => $cancelled ? 'Kegiatan dibatalkan koordinator' : 'Kegiatan dihapus koordinator',
                'message' => $message,
                'action_url' => route('sales-agendas.show', $agendaId),
                'related_type' => 'content_item',
                'related_id' => $agendaId,
                'actor_user_id' => $actor->id,
                'data' => [
                    'agenda_id' => $agendaId,
                    'title' => $title,
                    'reason' => $reason,
                    'keterangan' => $note,
                    'actor_name' => $actor->name,
                ],
            ]);
        };

        // Notifikasi dibuat setelah commit agar tidak menunjuk baris yang gagal.
        DB::afterCommit($callback);
    }

    /**
     * Catat alasan pembatalan terakhir pada atribut cancellation_reason /
     * cancellation_note untuk ringkasan "N kegiatan dibatalkan" (WP-2.36 C).
     *
     * @param  Collection<int, mixed>|EloquentCollection<int, ContentItem>  $agendas
     */
    public function annotateCancellationReasons(Collection $agendas): void
    {
        $items = $agendas->filter(fn (mixed $agenda): bool => $agenda instanceof ContentItem && $agenda->status === 'cancelled')->values();
        if ($items->isEmpty()) {
            return;
        }

        $logs = ActivityLog::query()
            ->where('subject_type', ContentItem::class)
            ->whereIn('subject_id', $items->pluck('id')->all())
            ->whereIn('event', ['agenda_cancelled', 'agenda_deleted_by_coordinator'])
            ->latest('id')
            ->get(['subject_id', 'properties']);

        $latest = [];
        foreach ($logs as $log) {
            $latest[(int) $log->subject_id] ??= $log;
        }

        foreach ($items as $agenda) {
            $properties = $latest[(int) $agenda->id]?->properties ?? [];
            $agenda->setAttribute('cancellation_reason', $properties['reason'] ?? $properties['alasan'] ?? null);
            $agenda->setAttribute('cancellation_note', $properties['keterangan'] ?? null);
        }
    }
}
