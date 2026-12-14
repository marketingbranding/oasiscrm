<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CoordinatorAgendaReminderService
{
    public const REASON_PLAN = 'plan';

    public const REASON_RESULT = 'result';

    public const TYPE_PLAN = 'coordinator_plan_reminder';

    public const TYPE_RESULT = 'coordinator_agenda_reminder';

    public function __construct(private readonly FallbackCoordinatorService $fallback) {}

    /**
     * @param  array<int, int>  $salesIds
     * @return array{sent: int, needs_confirmation: array<int, int>}
     */
    public function send(
        User $coordinator,
        array $salesIds,
        bool $confirmRecent = false,
        string $reason = self::REASON_RESULT,
        ?string $notes = null,
        ?string $date = null,
    ): array {
        abort_unless($this->fallback->isLeader($coordinator), 403);
        abort_unless(in_array($reason, [self::REASON_PLAN, self::REASON_RESULT], true), 422);

        $salesIds = array_values(array_unique(array_map('intval', $salesIds)));
        $recipients = User::query()->whereIn('id', $salesIds)->get();

        if ($salesIds === [] || $recipients->count() !== count($salesIds)
            || $recipients->contains(fn (User $sales): bool => ! $this->fallback->canActFor($coordinator, $sales))) {
            throw new HttpException(403, 'Pilih Sales aktif yang boleh Anda tangani.');
        }

        $date = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            ? $date
            : CarbonImmutable::today(config('app.timezone'))->toDateString();
        $type = $this->typeFor($reason);
        $recentIds = UserNotification::query()
            ->whereIn('user_id', $salesIds)
            ->where('type', $type)
            ->where('created_at', '>=', now()->subHours(24))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $needsConfirmation = $confirmRecent ? [] : $recentIds;
        $recipientIds = $confirmRecent ? $salesIds : array_values(array_diff($salesIds, $recentIds));
        $recipients = User::query()->whereIn('id', $recipientIds)->get();
        $notes = filled($notes) ? mb_substr(trim((string) $notes), 0, 200) : null;
        $title = $reason === self::REASON_PLAN ? 'Pengingat menyusun rencana' : 'Pengingat melengkapi hasil';
        $sender = $coordinator->name.' ('.$this->fallback->positionLabel($coordinator).')';
        $message = $reason === self::REASON_PLAN
            ? $sender.' mengingatkan Anda menyusun Rencana Harian untuk '.$this->dateLabel($date).'.'
            : $sender.' mengingatkan Anda melengkapi hasil atau bukti kegiatan minggu ini.';

        foreach ($recipients as $sales) {
            UserNotification::create([
                'user_id' => $sales->id,
                'type' => $type,
                'title' => $title,
                'message' => $notes !== null ? $message.' Catatan: '.$notes : $message,
                'action_url' => route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => $date]),
                'actor_user_id' => $coordinator->id,
                'data' => [
                    'reason' => $reason,
                    'coordinator_user_id' => $coordinator->id,
                    'actor_name' => $coordinator->name,
                    'actor_position' => $this->fallback->positionLabel($coordinator),
                    'date' => $date,
                    'notes' => $notes,
                ],
            ]);
        }

        return ['sent' => $recipients->count(), 'needs_confirmation' => $needsConfirmation];
    }

    /**
     * Waktu pengingat terakhir per sales dan alasan.
     *
     * @param  array<int, int>  $salesIds
     * @return array<string, string>
     */
    public function lastReminded(array $salesIds): array
    {
        if ($salesIds === []) {
            return [];
        }

        return UserNotification::query()
            ->whereIn('user_id', $salesIds)
            ->whereIn('type', [self::TYPE_PLAN, self::TYPE_RESULT])
            ->where('created_at', '>=', now()->subHours(24))
            ->orderBy('created_at')
            ->get(['user_id', 'type', 'created_at'])
            ->groupBy(fn (UserNotification $notification): string => $notification->user_id.'|'.$notification->type)
            ->map(fn ($rows) => $rows->last()->created_at?->format('H.i'))
            ->all();
    }

    public static function typeFor(string $reason): string
    {
        return $reason === self::REASON_PLAN ? self::TYPE_PLAN : self::TYPE_RESULT;
    }

    private function dateLabel(string $date): string
    {
        return CarbonImmutable::parse($date, config('app.timezone'))->locale('id')->translatedFormat('l, j F');
    }
}
