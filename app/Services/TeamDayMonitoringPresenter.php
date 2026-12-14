<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\User;
use App\Support\SalesAgendaDurationFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TeamDayMonitoringPresenter
{
    public function __construct(
        private readonly SalesAgendaReceiptService $receiptService,
        private readonly LeadAttentionService $leadAttention,
    ) {}

    /**
     * @param  array<int, array{title: string, sales: Collection<int, User>}>  $groups
     * @return array{date: CarbonImmutable, coordinator_options: Collection, groups: Collection, sales_count: int, submitted_count: int, completed_count: int, achieved_count: int, agenda_count: int, summary: string, status_counts: array{belum_kirim: int, kurang: int, tercapai: int}, target_label: string, attention: array{without_agenda: Collection, without_agenda_preview: Collection, without_agenda_remaining: int, stale_leads: Collection, stale_days: int, missing_evidence: Collection, stale_by_sales: Collection, stale_by_sales_preview: Collection, stale_by_sales_remaining: int, missing_evidence_by_sales: Collection, missing_evidence_by_sales_preview: Collection, missing_evidence_by_sales_remaining: int}, ruler: array{start: string, end: string, start_minutes: int, end_minutes: int, labels: array<int, int>, current: array{visible: bool, left: float, label: string}}, now: CarbonImmutable}
     */
    public function present(User $actor, array $groups, CarbonImmutable $date, array $filters = []): array
    {
        $coordinatorFilter = filled($filters['monitor_coordinator_id'] ?? null) ? (int) $filters['monitor_coordinator_id'] : null;
        $salesFilter = filled($filters['sales_user_id'] ?? $filters['sales_id'] ?? null)
            ? (int) ($filters['sales_user_id'] ?? $filters['sales_id'])
            : null;
        $selectedGroups = collect($groups)
            ->when($coordinatorFilter, fn (Collection $items): Collection => $items->where('coordinator_id', $coordinatorFilter))
            ->map(function (array $group) use ($salesFilter): array {
                if ($salesFilter === null) {
                    return $group;
                }

                $group['sales'] = $group['sales']->filter(fn (User $sales): bool => (int) $sales->id === $salesFilter)->values();

                return $group;
            })
            ->filter(fn (array $group): bool => $group['sales']->isNotEmpty())
            ->values();
        $sales = $selectedGroups->flatMap(fn (array $group): Collection => $group['sales'])->unique('id')->values();
        $salesIds = $sales->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $branchIds = $sales->pluck('branch_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all();
        $projectIds = $sales->flatMap(fn (User $salesUser): Collection => $salesUser->relationLoaded('assignedProjects')
            ? $salesUser->assignedProjects->pluck('id')
            : collect())->map(fn (mixed $id): int => (int) $id)->unique()->all();
        $schedules = $sales->pluck('branch_id')->unique()->mapWithKeys(fn (mixed $branchId): array => [
            (int) $branchId => $this->receiptService->schedule($date, $branchId === null ? null : (int) $branchId),
        ]);
        $agendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->when($branchIds !== [], fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($projectIds !== [], fn ($query) => $query->where(fn ($query) => $query->whereIn('sales_project_id', $projectIds)->orWhereNull('sales_project_id')))
            ->whereDate('scheduled_date', $date->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->with(['owner:id,name', 'evidence'])
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->filter(function (ContentItem $agenda) use ($schedules): bool {
                $schedule = $schedules->get((int) $agenda->branch_id);

                return $schedule !== null && (! $schedule['requires_target'] || ! $agenda->is_outside_schedule);
            })->values();

        $submissions = $salesIds === []
            ? collect()
            : SalesAgendaDaySubmission::query()
                ->whereIn('owner_user_id', $salesIds)
                ->whereDate('scheduled_date', $date->toDateString())
                ->get(['owner_user_id', 'target_minutes'])
                ->keyBy('owner_user_id');
        $summaries = $sales->mapWithKeys(function (User $salesUser) use ($agendas, $date, $schedules, $submissions): array {
            $salesAgendas = $agendas->where('owner_user_id', $salesUser->id)->values();
            $submission = $submissions->get($salesUser->id);
            $schedule = $schedules->get((int) $salesUser->branch_id) ?? $this->defaultSchedule();
            $normalMinutes = (int) $salesAgendas->sum(fn (ContentItem $agenda): int => $this->receiptService->effectiveMinutes($date, $agenda->start_time, $agenda->end_time, $salesUser->branch_id));
            $targetMinutes = $submission ? (int) $submission->target_minutes : (int) $schedule['target_minutes'];
            $summary = [
                'normal_minutes' => $normalMinutes,
                'target_minutes' => $targetMinutes,
                'remaining_minutes' => $schedule['requires_target'] ? max(0, $targetMinutes - $normalMinutes) : 0,
                'completed_count' => $salesAgendas->where('status', 'done')->count(),
                'agenda_count' => $salesAgendas->count(),
                'submitted' => $submission !== null,
                'requires_target' => $schedule['requires_target'],
                'schedule' => $schedule,
            ];

            return [$salesUser->id => $this->row($salesUser, $summary, $salesAgendas)];
        });
        $staleLeads = $salesIds === []
            ? collect()
            : $this->leadAttention->attentionQueryFor(
                SalesLead::query()
                    ->whereIn('sales_user_id', $salesIds)
                    ->when($branchIds !== [], fn ($query) => $query->whereIn('branch_id', $branchIds))
                    ->when($projectIds !== [], fn ($query) => $query->whereIn('project_id', $projectIds))
                    ->activeForLeadViews(),
                $date->endOfDay(),
            )->with('sales:id,name')->latest('lead_date')->get();
        $missingEvidence = $agendas->filter(fn (ContentItem $agenda): bool => $agenda->status === 'done'
            && $agenda->evidence->whereNull('purged_at')->isEmpty())->groupBy('owner_user_id');
        $missingEvidenceBySales = $missingEvidence->map(fn (Collection $items): array => [
            'id' => (int) $items->first()->owner_user_id,
            'name' => $items->first()->owner?->name ?? 'Sales',
            'count' => $items->count(),
        ])->values();
        $renderedGroups = $selectedGroups
            ->map(fn (array $group): array => [
                'coordinator_id' => $group['coordinator_id'] ?? null,
                'title' => $group['title'],
                'rows' => collect($group['sales'])->map(fn (User $salesUser): array => $summaries->get($salesUser->id))->values(),
            ])->values();
        $allGroups = $renderedGroups;
        $statusFilter = $filters['monitor_status'] ?? 'all';
        if ($statusFilter !== 'all') {
            $renderedGroups = $renderedGroups->map(function (array $group) use ($statusFilter): array {
                $group['rows'] = $group['rows']->filter(fn (array $row): bool => match ($statusFilter) {
                    'belum_kirim' => $row['status'] === 'Belum kirim',
                    'kurang' => str_starts_with($row['status'], 'Kurang '),
                    'tercapai' => $row['status'] === 'Tercapai',
                    default => true,
                })->values();

                return $group;
            })->filter(fn (array $group): bool => $group['rows']->isNotEmpty())->values();
        }
        $allRows = $summaries->values();
        $targetMinutes = (int) ($schedules->first()['target_minutes'] ?? 0);
        $freeDay = $sales->isNotEmpty() && $schedules->every(fn (array $schedule): bool => ! $schedule['requires_target']);
        $missingAgenda = $allRows->filter(fn (array $row): bool => $row['requires_target'] && $row['agenda_count'] === 0)->values();
        $statusCounts = [
            'belum_kirim' => $allRows->filter(fn (array $row): bool => $row['status'] === 'Belum kirim')->count(),
            'kurang' => $allRows->filter(fn (array $row): bool => str_starts_with($row['status'], 'Kurang '))->count(),
            'tercapai' => $allRows->filter(fn (array $row): bool => $row['status'] === 'Tercapai')->count(),
        ];
        $ruler = $this->ruler($agendas, $schedules, $date);
        $attentionPreview = fn (Collection $items): array => [
            'items' => $items->take(5)->values(),
            'remaining' => max(0, $items->count() - 5),
        ];
        $staleBySales = $staleLeads->groupBy('sales_user_id')->map(fn (Collection $leads): array => [
            'name' => $leads->first()->sales?->name ?? 'Sales',
            'count' => $leads->count(),
        ])->sortByDesc('count')->values();
        $withoutAgendaPreview = $attentionPreview($missingAgenda);
        $staleBySalesPreview = $attentionPreview($staleBySales);
        $missingEvidenceBySalesPreview = $attentionPreview($missingEvidenceBySales);

        return [
            'date' => $date,
            'coordinator_options' => collect($groups)->filter(fn (array $group): bool => filled($group['coordinator_id'] ?? null))->map(fn (array $group): array => [
                'id' => (int) $group['coordinator_id'],
                'title' => $group['title'],
            ])->values(),
            'groups' => $renderedGroups,
            'groups_all' => $allGroups,
            'total_minutes' => $allRows->sum('minutes'),
            'total_target_minutes' => $allRows->where('requires_target', true)->sum('target_minutes'),
            'sales_count' => $sales->count(),
            'submitted_count' => $allRows->filter(fn (array $row): bool => $row['requires_target'] && $row['submitted'])->count(),
            'completed_count' => $allRows->sum('completed_count'),
            'achieved_count' => $statusCounts['tercapai'],
            'agenda_count' => $allRows->sum('agenda_count'),
            'summary' => $this->summary($allRows, $selectedGroups, $targetMinutes, $freeDay),
            'status_counts' => $statusCounts,
            'target_label' => SalesAgendaDurationFormatter::format($targetMinutes),
            'attention' => [
                'without_agenda' => $missingAgenda,
                'without_agenda_preview' => $withoutAgendaPreview['items'],
                'without_agenda_remaining' => $withoutAgendaPreview['remaining'],
                'stale_leads' => $staleLeads,
                'stale_by_sales' => $staleBySales,
                'stale_by_sales_preview' => $staleBySalesPreview['items'],
                'stale_by_sales_remaining' => $staleBySalesPreview['remaining'],
                'stale_days' => $this->leadAttention->staleDays(),
                'missing_evidence' => $missingEvidence,
                'missing_evidence_by_sales' => $missingEvidenceBySales,
                'missing_evidence_by_sales_preview' => $missingEvidenceBySalesPreview['items'],
                'missing_evidence_by_sales_remaining' => $missingEvidenceBySalesPreview['remaining'],
            ],
            'ruler' => $ruler,
            'now' => CarbonImmutable::now(config('app.timezone')),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, array<string, mixed>>  $groups
     */
    private function summary(Collection $rows, Collection $groups, int $targetMinutes, bool $freeDay): string
    {
        if ($freeDay) {
            return 'Hari bebas, tanpa target.';
        }

        $submitted = $rows->where('requires_target', true)->where('submitted', true)->count();
        $achieved = $rows->where('status', 'Tercapai')->count();
        $summary = $submitted.' dari '.$rows->count().' sales sudah kirim rencana hari ini dan '.$achieved.' mencapai '.SalesAgendaDurationFormatter::format($targetMinutes).'.';
        $missing = $rows->where('status', 'Belum kirim');
        if ($missing->isEmpty()) {
            return $summary;
        }

        $missingTeamTitles = $groups->filter(function (array $group) use ($missing): bool {
            $ids = collect($group['sales'])->pluck('id');

            return $missing->contains(fn (array $row): bool => $ids->contains($row['id'])) && $missing->every(fn (array $row): bool => $ids->contains($row['id']));
        })->pluck('title')->values();
        $suffix = $missingTeamTitles->count() === 1 ? ', semuanya di '.$missingTeamTitles->first() : '';

        return $summary.' '.ucfirst($this->numberWord($missing->count())).' belum kirim'.$suffix.'.';
    }

    private function numberWord(int $number): string
    {
        return [0 => 'nol', 1 => 'satu', 2 => 'dua', 3 => 'tiga', 4 => 'empat', 5 => 'lima', 6 => 'enam', 7 => 'tujuh', 8 => 'delapan', 9 => 'sembilan', 10 => 'sepuluh'][$number] ?? (string) $number;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  Collection<int, ContentItem>  $agendas
     * @return array<string, mixed>
     */
    private function row(User $sales, array $summary, Collection $agendas): array
    {
        $status = ! $summary['requires_target'] ? 'Hari bebas'
            : (! $summary['submitted'] ? 'Belum kirim'
                : ($summary['remaining_minutes'] > 0 ? 'Kurang '.SalesAgendaDurationFormatter::format($summary['remaining_minutes'])
                    : 'Tercapai'));

        return [
            'id' => $sales->id,
            'name' => $sales->name,
            'sales' => $sales,
            'agendas' => $agendas,
            'minutes' => $summary['normal_minutes'],
            'total_label' => SalesAgendaDurationFormatter::format($summary['normal_minutes']),
            'target_minutes' => $summary['target_minutes'],
            'remaining_minutes' => $summary['remaining_minutes'],
            'submitted' => $summary['submitted'],
            'requires_target' => $summary['requires_target'],
            'is_free_day' => (bool) ($summary['schedule']['is_free_day'] ?? false),
            'break_start' => $summary['schedule']['break_start'] ?? null,
            'break_end' => $summary['schedule']['break_end'] ?? null,
            'completed_count' => $summary['completed_count'],
            'agenda_count' => $summary['agenda_count'],
            'status' => $status,
        ];
    }

    /**
     * @param  Collection<int, ContentItem>  $agendas
     * @param  Collection<int, array<string, mixed>>  $schedules
     * @return array{start: string, end: string, start_minutes: int, end_minutes: int, labels: array<int, int>, current: array{visible: bool, left: float, label: string}}
     */
    private function ruler(Collection $agendas, Collection $schedules, CarbonImmutable $date): array
    {
        $scheduleStarts = $schedules->map(fn (array $schedule): int => $this->minutes($schedule['start_time'] ?? null, 8 * 60));
        $scheduleEnds = $schedules->map(fn (array $schedule): int => $this->minutes($schedule['end_time'] ?? null, 17 * 60));
        $agendaStarts = $agendas->map(fn (ContentItem $agenda): int => $this->minutes($agenda->start_time, 8 * 60));
        $agendaEnds = $agendas->map(fn (ContentItem $agenda): int => $this->minutes($agenda->end_time, 17 * 60));
        $start = min($scheduleStarts->min() ?? 8 * 60, $agendaStarts->min() ?? 8 * 60);
        $end = max($scheduleEnds->max() ?? 17 * 60, $agendaEnds->max() ?? 17 * 60);
        $now = CarbonImmutable::now(config('app.timezone'));
        $length = max(1, $end - $start);
        $currentMinutes = ($now->hour * 60) + $now->minute;
        $labels = collect(range($start, $end, 240))
            ->push($end)
            ->unique()
            ->sort()
            ->filter(fn (int $label): bool => $label === $end || $end - $label > 60)
            ->values()
            ->all();

        return [
            'start' => $this->formatTime($start),
            'end' => $this->formatTime($end),
            'start_minutes' => $start,
            'end_minutes' => $end,
            'labels' => $labels,
            'current' => [
                'visible' => $date->isSameDay($now),
                'left' => (float) max(0, min(100, (($currentMinutes - $start) / $length) * 100)),
                'label' => str_replace(':', '.', $this->formatTime($currentMinutes)),
            ],
        ];
    }

    /** @return array{is_weekend: bool, is_free_day: bool, start_time: ?string, end_time: ?string, break_start: ?string, break_end: ?string, target_minutes: int, requires_target: bool} */
    private function defaultSchedule(): array
    {
        return [
            'is_weekend' => false,
            'is_free_day' => false,
            'start_time' => '08:00',
            'end_time' => '17:00',
            'break_start' => null,
            'break_end' => null,
            'target_minutes' => 0,
            'requires_target' => true,
        ];
    }

    private function minutes(?string $time, int $fallback): int
    {
        if (blank($time)) {
            return $fallback;
        }

        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    }

    private function formatTime(int $minutes): string
    {
        return str_pad((string) intdiv($minutes, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}
