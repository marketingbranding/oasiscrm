<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesAgendaDaySubmission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SalesAgendaReceiptService
{
    public const TARGET_MINUTES = SalesAgendaDaySubmission::TARGET_MINUTES;

    public function __construct(
        private readonly CrmAuthorizationService $authorization,
        private readonly SalesWorkCalendarService $calendar,
        private readonly CollaborationNotificationService $notifications,
        private readonly FallbackCoordinatorService $fallback,
    ) {}

    /**
     * @return array{
     *     normal_minutes: int,
     *     target_minutes: int,
     *     remaining_minutes: int,
     *     completed_count: int,
     *     agenda_count: int,
     *     submitted: bool,
     *     extra_count: int,
     *     late_activity_count: int,
     *     is_weekend: bool,
     *     is_free_day: bool,
     *     requires_target: bool,
     *     schedule: array{is_weekend: bool, is_free_day: bool, start_time: ?string, end_time: ?string, break_start: ?string, break_end: ?string, target_minutes: int, requires_target: bool, break_excluded_from: ?string, break_excluded: bool},
     * }
     */
    public function summarize(User $owner, CarbonImmutable $date): array
    {
        $schedule = $this->schedule($date, $owner->branch_id);
        $normalAgendas = ($schedule['is_free_day'] ? $this->agendaQuery($owner, $date) : $this->normalAgendaQuery($owner, $date))
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->get(['id', 'duration_minutes', 'status', 'start_time', 'end_time']);
        $extraAgendas = $this->agendaQuery($owner, $date)
            ->where('is_outside_schedule', true)
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->count();
        $normalMinutes = (int) $normalAgendas->sum(fn (ContentItem $agenda): int => $this->effectiveMinutes($date, $agenda->start_time, $agenda->end_time, $owner->branch_id));
        $submission = $this->submissionQuery($owner, $date)->first();
        $targetMinutes = $submission ? (int) $submission->target_minutes : $schedule['target_minutes'];

        return [
            'normal_minutes' => $normalMinutes,
            'target_minutes' => $targetMinutes,
            'remaining_minutes' => $schedule['requires_target'] ? max(0, $targetMinutes - $normalMinutes) : 0,
            'completed_count' => $normalAgendas->where('status', 'done')->count(),
            'agenda_count' => $normalAgendas->count(),
            'submitted' => $submission !== null,
            'extra_count' => $schedule['is_free_day'] ? 0 : $extraAgendas,
            'late_activity_count' => $normalAgendas->filter(fn (ContentItem $agenda): bool => $this->isLate($date, $agenda))->count(),
            'is_weekend' => $schedule['is_weekend'],
            'is_free_day' => $schedule['is_free_day'],
            'requires_target' => $schedule['requires_target'],
            'schedule' => $schedule,
        ];
    }

    /**
     * @return array{is_weekend: bool, is_free_day: bool, start_time: ?string, end_time: ?string, break_start: ?string, break_end: ?string, target_minutes: int, requires_target: bool, break_excluded_from: ?string, break_excluded: bool}
     */
    private function isLate(CarbonImmutable $date, ContentItem $agenda): bool
    {
        if (in_array($agenda->status, ['done', 'cancelled', 'rescheduled'], true)) {
            return false;
        }

        $now = CarbonImmutable::now(config('app.timezone'));
        if ($date->isBefore($now->startOfDay())) {
            return true;
        }

        if (! $date->isSameDay($now) || blank($agenda->end_time)) {
            return false;
        }

        $endTime = substr((string) $agenda->end_time, 0, 5);
        $endAt = CarbonImmutable::parse($date->toDateString().' '.$endTime, config('app.timezone'));

        return $now->gte($endAt);
    }

    /**
     * @return array{is_weekend: bool, is_free_day: bool, start_time: ?string, end_time: ?string, break_start: ?string, break_end: ?string, target_minutes: int, requires_target: bool, break_excluded_from: ?string, break_excluded: bool}
     */
    public function schedule(CarbonImmutable $date, ?int $branchId = null): array
    {
        return $this->calendar->schedule($date, $branchId);
    }

    public function assertTimeSlotAvailable(User $owner, CarbonImmutable $date, string $startTime, string $endTime, ?int $ignoreAgendaId = null): void
    {
        $startMinute = $this->timeToMinutes($startTime);
        $endMinute = $this->timeToMinutes($endTime);

        if ($startMinute < 0 || $endMinute > (23 * 60 + 59) || $endMinute <= $startMinute) {
            throw new RuntimeException('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
        }

        $query = $this->agendaQuery($owner, $date)
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->whereNotNull('start_time')
            ->whereNotNull('end_time');

        if ($ignoreAgendaId !== null) {
            $query->where('id', '<>', $ignoreAgendaId);
        }

        $overlap = $query->lockForUpdate()->get(['title', 'start_time', 'end_time'])->first(function (ContentItem $agenda) use ($startMinute, $endMinute): bool {
            return $startMinute < $this->timeToMinutes(substr((string) $agenda->end_time, 0, 5))
                && $endMinute > $this->timeToMinutes(substr((string) $agenda->start_time, 0, 5));
        });

        if ($overlap) {
            $start = substr((string) $overlap->start_time, 0, 5);
            $end = substr((string) $overlap->end_time, 0, 5);
            throw new RuntimeException('Jam ini bentrok dengan agenda lain ('.$overlap->title.' '.$start.'–'.$end.'). Pilih jam lain.');
        }
    }

    public function canAddNormal(User $owner, CarbonImmutable $date, int $durationMinutes, ?int $effectiveMinutes = null): bool
    {
        if ($durationMinutes < 1 || $this->submissionQuery($owner, $date)->exists()) {
            return false;
        }

        $summary = $this->summarize($owner, $date);

        return true;
    }

    public function updateSubmitted(User $actor, ContentItem $agenda, array $data): ContentItem
    {
        $this->assertSubmittedEditable($actor, $agenda);
        $date = CarbonImmutable::parse($agenda->scheduled_date);
        $this->submissionQuery($agenda->owner, $date)->lockForUpdate()->first();
        if (! $agenda->is_outside_schedule) {
            $this->assertTimeSlotAvailable($agenda->owner, $date, $data['start_time'], $data['end_time'], $agenda->id);
        }

        $duration = $this->durationMinutes($data['start_time'], $data['end_time']);
        $before = $this->agendaSnapshot($agenda);
        $agenda->update([
            'sales_activity_category' => $data['sales_activity_category'],
            'title' => $data['title'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_minutes' => $duration,
            'location' => $data['location'] ?? null,
            'updated_by' => $actor->id,
        ]);
        $after = $this->agendaSnapshot($agenda->fresh());
        $agenda->revisions()->create([
            'actor_user_id' => $actor->id,
            'reason' => $data['reason'],
            'before_snapshot' => $before,
            'after_snapshot' => $after,
        ]);
        $result = $agenda->fresh(['owner', 'revisions.actor']);
        DB::afterCommit(function () use ($result, $actor, $data): void {
            $this->notifications->salesAgendaRevised($result, $actor, $data['reason']);
        });

        $currentSummary = $this->summarize($agenda->owner, $date);

        return $result->setAttribute('submitted_remaining_minutes', $currentSummary['remaining_minutes']);
    }

    public function updateDraft(User $actor, ContentItem $agenda, array $data): ContentItem
    {
        $this->assertDraftEditable($actor, $agenda);
        $date = CarbonImmutable::parse($agenda->scheduled_date);

        try {
            $this->assertTimeSlotAvailable($agenda->owner, $date, $data['start_time'], $data['end_time'], $agenda->id);
        } catch (RuntimeException $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }

        $duration = $this->durationMinutes($data['start_time'], $data['end_time']);
        $agenda->update([
            'sales_activity_category' => $data['sales_activity_category'],
            'title' => $data['title'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_minutes' => $duration,
            'location' => $data['location'] ?? null,
            'updated_by' => $actor->id,
        ]);

        return $agenda->fresh();
    }

    public function deleteDraft(User $actor, ContentItem $agenda, ?string $reason = null): bool
    {
        $isOutsideSchedule = (bool) $agenda->is_outside_schedule;
        if ($isOutsideSchedule) {
            $this->assertOutsideScheduleDeletable($actor, $agenda);
        } else {
            $this->assertDraftEditable($actor, $agenda);
        }

        $hasEvidence = $agenda->hasActiveEvidence();
        $hasResult = filled($agenda->activity_result);
        $mustCancel = $agenda->status === 'done' || $hasEvidence || $hasResult;

        if ($mustCancel) {
            if (blank($reason)) {
                throw new RuntimeException('Alasan pembatalan wajib diisi.');
            }

            $agenda->update(['status' => 'cancelled', 'updated_by' => $actor->id]);
            $agenda->logActivity('agenda_cancelled', ['reason' => trim($reason)]);

            return true;
        }

        $agenda->delete();

        return false;
    }

    public function canUpdateNormal(User $owner, CarbonImmutable $date, int $ignoreAgendaId, int $durationMinutes, int $effectiveMinutes, ?int $targetMinutes = null): bool
    {
        if ($durationMinutes < 1) {
            return false;
        }

        return true;
    }

    public function submission(User $owner, CarbonImmutable $date): ?SalesAgendaDaySubmission
    {
        return $this->submissionQuery($owner, $date)->first();
    }

    public function submittedRemainingMinutes(User $owner, CarbonImmutable $date): ?int
    {
        $submission = $this->submission($owner, $date);
        if (! $submission) {
            return null;
        }

        return max(0, (int) $submission->target_minutes - $this->normalAgendaMinutes($owner, $date));
    }

    public function submit(User $owner, CarbonImmutable $date): SalesAgendaDaySubmission
    {
        $existing = $this->submissionQuery($owner, $date)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($owner, $date): SalesAgendaDaySubmission {
            $existing = $this->submissionQuery($owner, $date)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $summary = $this->summarize($owner, $date);
            if (! $summary['requires_target'] && $summary['agenda_count'] < 1) {
                throw new RuntimeException(($summary['is_weekend'] ? 'Agenda akhir pekan' : 'Agenda hari libur').' harus memiliki minimal satu agenda sebelum dikirim ke Koordinator.');
            }

            if ($summary['requires_target'] && $summary['normal_minutes'] < $summary['target_minutes']) {
                $remaining = $summary['target_minutes'] - $summary['normal_minutes'];
                throw new RuntimeException('Rencana baru '.$summary['normal_minutes'].' dari '.$summary['target_minutes'].' menit. Tambah '.$remaining.' menit lagi untuk mengirim.');
            }

            return SalesAgendaDaySubmission::create([
                'owner_user_id' => $owner->id,
                'scheduled_date' => $date->toDateString(),
                'target_minutes' => $summary['target_minutes'],
                'normal_minutes_at_submission' => $summary['normal_minutes'],
                'is_weekend' => $summary['is_weekend'],
                'is_free_day' => $summary['schedule']['is_free_day'],
                'submitted_at' => now(),
            ]);
        });
    }

    public function deferToNextDay(User $actor, ContentItem $agenda): ContentItem
    {
        return DB::transaction(fn (): ContentItem => $this->deferToNextDayLocked($actor, $agenda));
    }

    public function deferToNextDayLocked(User $actor, ContentItem $agenda): ContentItem
    {
        if ((int) $agenda->owner_user_id !== (int) $actor->id) {
            throw new AuthorizationException('Anda tidak dapat menunda Agenda Sales ini.');
        }

        if (! $this->isSalesAgenda($agenda)) {
            throw new RuntimeException('Item yang dipilih bukan Agenda Sales.');
        }

        if (in_array($agenda->status, ['cancelled', 'rescheduled'], true)) {
            throw new RuntimeException('Agenda ini tidak dapat ditunda.');
        }

        if ($agenda->rescheduledItems()->exists()) {
            throw new RuntimeException('Agenda ini sudah memiliki Agenda lanjutan.');
        }

        $current = ContentItem::query()->lockForUpdate()->findOrFail($agenda->id);
        if ($current->rescheduledItems()->exists()) {
            throw new RuntimeException('Agenda ini sudah memiliki Agenda lanjutan.');
        }

        $copy = $current->replicate([
            'scheduled_date',
            'status',
            'completed_at',
            'activity_result',
            'daily_plan_id',
            'sort_order',
            'rescheduled_from_id',
            'is_outside_schedule',
            'updated_by',
        ]);
        $copy->fill([
            'scheduled_date' => CarbonImmutable::parse($current->scheduled_date)->addDay()->toDateString(),
            'status' => 'planned',
            'completed_at' => null,
            'activity_result' => null,
            'daily_plan_id' => null,
            'sort_order' => null,
            'rescheduled_from_id' => $current->id,
            'is_outside_schedule' => false,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $copy->save();
        $copy->assignees()->sync([$copy->owner_user_id]);

        $current->update(['status' => 'rescheduled', 'updated_by' => $actor->id]);

        return $copy;
    }

    public function isScheduleEditable(User $actor, ContentItem $agenda): bool
    {
        return (int) $agenda->owner_user_id === (int) $actor->id
            && $agenda->status === 'planned'
            && ! $this->submissionQuery($actor, CarbonImmutable::parse($agenda->scheduled_date))->exists();
    }

    public function canEditDraft(User $actor, ContentItem $agenda, ?bool $submitted = null): bool
    {
        try {
            if ($submitted !== null) {
                // Keep this fast path identical to assertDraftEditable(); it avoids a submission query in list views.
                if (! $this->isSalesAgenda($agenda) || (int) $agenda->owner_user_id !== (int) $actor->id || $agenda->status !== 'planned') {
                    return false;
                }

                return ! $submitted;
            }

            $this->assertDraftEditable($actor, $agenda);

            return true;
        } catch (AuthorizationException|RuntimeException) {
            return false;
        }
    }

    public function canEditSubmitted(User $actor, ContentItem $agenda, ?bool $submitted = null): bool
    {
        try {
            if ($submitted !== null) {
                // Keep this fast path identical to assertSubmittedEditable(); it avoids a submission query in list views.
                return $this->isSalesAgenda($agenda)
                    && (int) $agenda->owner_user_id === (int) $actor->id
                    && $agenda->scheduled_date?->isToday()
                    && ! in_array($agenda->status, ['done', 'cancelled', 'rescheduled'], true)
                    && $submitted;
            }

            $this->assertSubmittedEditable($actor, $agenda);

            return true;
        } catch (AuthorizationException|RuntimeException) {
            return false;
        }
    }

    /**
     * WP-2.27 G7: koordinator hanya boleh mengubah kegiatan buatannya sendiri
     * selama belum ada hasil/bukti (selaras CoordinatorSalesMonitoringService::canManageAgenda).
     * Kegiatan buatan Sales tidak pernah bisa diubah koordinator dari sini.
     */
    private function assertAgendaEditor(User $actor, ContentItem $agenda): void
    {
        if ((int) $agenda->owner_user_id === (int) $actor->id) {
            return;
        }

        $isOwnCoordinatorAgenda = (int) $agenda->created_by === (int) $actor->id
            && $agenda->owner !== null
            && $this->fallback->canActFor($actor, $agenda->owner)
            && blank($agenda->activity_result)
            && ! $agenda->evidence()->whereNull('purged_at')->exists();

        if (! $isOwnCoordinatorAgenda) {
            throw new AuthorizationException('Anda tidak dapat mengubah Agenda Sales ini.');
        }
    }

    private function assertSubmittedEditable(User $actor, ContentItem $agenda): void
    {
        if (! $this->isSalesAgenda($agenda)) {
            throw new RuntimeException('Item yang dipilih bukan Agenda Sales.');
        }

        $this->assertAgendaEditor($actor, $agenda);

        $date = CarbonImmutable::parse($agenda->scheduled_date);
        if (! $date->isToday()) {
            throw new RuntimeException('Agenda terkirim hanya dapat diubah pada hari yang sama.');
        }

        if (in_array($agenda->status, ['done', 'cancelled', 'rescheduled'], true)) {
            throw new RuntimeException('Agenda yang sudah selesai, dibatalkan, atau ditunda tidak dapat diubah.');
        }

        if (! $this->submission($agenda->owner, $date)) {
            throw new RuntimeException('Agenda ini belum dikirim ke Koordinator.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function agendaSnapshot(ContentItem $agenda): array
    {
        return collect([
            'sales_activity_category',
            'title',
            'start_time',
            'end_time',
            'duration_minutes',
            'location',
        ])->mapWithKeys(fn (string $field): array => [$field => $agenda->getAttribute($field)])->all();
    }

    private function assertOutsideScheduleDeletable(User $actor, ContentItem $agenda): void
    {
        if (! $this->isSalesAgenda($agenda)) {
            throw new RuntimeException('Item yang dipilih bukan Agenda Sales.');
        }

        $this->assertAgendaEditor($actor, $agenda);

        if (! in_array($agenda->status, ['planned', 'done'], true)) {
            throw new RuntimeException('Agenda yang sudah dibatalkan atau ditunda tidak dapat diubah.');
        }
    }

    private function assertDraftEditable(User $actor, ContentItem $agenda): void
    {
        if (! $this->isSalesAgenda($agenda)) {
            throw new RuntimeException('Item yang dipilih bukan Agenda Sales.');
        }

        $this->assertAgendaEditor($actor, $agenda);

        if ($agenda->status !== 'planned') {
            throw new RuntimeException('Agenda yang sudah diproses tidak dapat diubah dari rencana draft.');
        }

        if ($this->submissionQuery($agenda->owner, CarbonImmutable::parse($agenda->scheduled_date))->exists()) {
            throw new RuntimeException('Rencana agenda sudah dikirim ke Koordinator. Agenda tidak dapat diubah.');
        }
    }

    private function agendaQuery(User $owner, CarbonImmutable $date): Builder
    {
        $query = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $owner->id)
            ->whereDate('scheduled_date', $date->toDateString());

        if ($owner->isSales()) {
            $query
                ->whereIn('branch_id', $this->authorization->visibleBranchIds($owner, 'sales_pocketbook', 'view'))
                ->where(function (Builder $scoped) use ($owner): void {
                    $scoped
                        ->whereNull('sales_project_id')
                        ->orWhereIn('sales_project_id', $this->authorization->visibleProjectIds($owner, 'sales_pocketbook', 'view'));
                });
        }

        return $query;
    }

    private function normalAgendaQuery(User $owner, CarbonImmutable $date): Builder
    {
        return $this->agendaQuery($owner, $date)
            ->where('is_outside_schedule', false)
            ->whereNotIn('status', ['cancelled', 'rescheduled']);
    }

    private function normalAgendaMinutesLocked(User $owner, CarbonImmutable $date, ?int $ignoreAgendaId = null): int
    {
        return (int) $this->normalAgendaQuery($owner, $date)
            ->lockForUpdate()
            ->when($ignoreAgendaId !== null, fn (Builder $query) => $query->where('id', '<>', $ignoreAgendaId))
            ->get(['start_time', 'end_time'])
            ->sum(fn (ContentItem $agenda): int => $this->effectiveMinutes($date, $agenda->start_time, $agenda->end_time, $owner->branch_id));
    }

    private function normalAgendaMinutes(User $owner, CarbonImmutable $date, ?int $ignoreAgendaId = null): int
    {
        return (int) $this->normalAgendaQuery($owner, $date)
            ->when($ignoreAgendaId !== null, fn (Builder $query) => $query->where('id', '<>', $ignoreAgendaId))
            ->get(['start_time', 'end_time'])
            ->sum(fn (ContentItem $agenda): int => $this->effectiveMinutes($date, $agenda->start_time, $agenda->end_time, $owner->branch_id));
    }

    private function submissionQuery(User $owner, CarbonImmutable $date): Builder
    {
        return SalesAgendaDaySubmission::query()
            ->where('owner_user_id', $owner->id)
            ->whereDate('scheduled_date', $date->toDateString());
    }

    public function effectiveMinutes(CarbonImmutable $date, ?string $startTime, ?string $endTime, ?int $branchId = null): int
    {
        return $this->calendar->effectiveMinutes($date, $startTime, $endTime, $branchId);
    }

    public function isBreakAgenda(CarbonImmutable $date, ?string $startTime, ?string $endTime, ?int $branchId = null): bool
    {
        if ($this->calendar->isFreeDay($date, $branchId) || $startTime === null || $endTime === null) {
            return false;
        }

        $startMinute = $this->timeToMinutes($startTime);
        $endMinute = $this->timeToMinutes($endTime);
        $schedule = $this->schedule($date, $branchId);

        return $startMinute < $this->timeToMinutes($schedule['break_end'])
            && $endMinute > $this->timeToMinutes($schedule['break_start']);
    }

    private function isSalesAgenda(ContentItem $agenda): bool
    {
        return $agenda->item_type === 'agenda'
            && $agenda->agenda_type === ContentItem::SALES_AGENDA_TYPE;
    }

    private function timeToMinutes(?string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr((string) $time, 0, 5)));

        return ($hours * 60) + $minutes;
    }

    private function durationMinutes(string $startTime, string $endTime): int
    {
        return CarbonImmutable::createFromFormat('H:i', $startTime)
            ->diffInMinutes(CarbonImmutable::createFromFormat('H:i', $endTime));
    }
}
