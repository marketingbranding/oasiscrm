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
     * @return array{date: CarbonImmutable, coordinator_options: Collection, groups: Collection, sales_count: int, submitted_count: int, completed_count: int, agenda_count: int, attention: array{without_agenda: Collection, stale_leads: Collection, missing_evidence: Collection}, ruler: array{start: string, end: string, start_minutes: int, end_minutes: int}}
     */
    public function present(User $actor, array $groups, CarbonImmutable $date, array $filters = []): array
    {
        $coordinatorFilter = filled($filters['monitor_coordinator_id'] ?? null) ? (int) $filters['monitor_coordinator_id'] : null;
        $selectedGroups = collect($groups)
            ->when($coordinatorFilter, fn (Collection $items): Collection => $items->where('coordinator_id', $coordinatorFilter))
            ->values();
        $sales = $selectedGroups->flatMap(fn (array $group): Collection => $group['sales'])->unique('id')->values();
        $salesIds = $sales->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $branchIds = $sales->pluck('branch_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all();
        $projectIds = $sales->flatMap(fn (User $salesUser): Collection => $salesUser->relationLoaded('assignedProjects')
            ? $salesUser->assignedProjects->pluck('id')
            : collect())->map(fn (mixed $id): int => (int) $id)->unique()->all();
        $agendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->when($branchIds !== [], fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($projectIds !== [], fn ($query) => $query->where(fn ($query) => $query->whereIn('sales_project_id', $projectIds)->orWhereNull('sales_project_id')))
            ->whereDate('scheduled_date', $date->toDateString())
            ->where('is_outside_schedule', false)
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->with(['owner:id,name', 'evidence'])
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();

        $submissions = $salesIds === []
            ? collect()
            : SalesAgendaDaySubmission::query()
                ->whereIn('owner_user_id', $salesIds)
                ->whereDate('scheduled_date', $date->toDateString())
                ->get(['owner_user_id', 'target_minutes'])
                ->keyBy('owner_user_id');
        $schedules = $sales->pluck('branch_id')->unique()->mapWithKeys(fn (mixed $branchId): array => [
            (int) $branchId => $this->receiptService->schedule($date, (int) $branchId),
        ]);
        $summaries = $sales->mapWithKeys(function (User $salesUser) use ($agendas, $date, $schedules, $submissions): array {
            $salesAgendas = $agendas->where('owner_user_id', $salesUser->id)->values();
            $submission = $submissions->get($salesUser->id);
            $schedule = $schedules->get((int) $salesUser->branch_id);
            $normalMinutes = (int) $salesAgendas->sum(fn (ContentItem $agenda): int => $this->receiptService->effectiveMinutes($date, $agenda->start_time, $agenda->end_time, $salesUser->branch_id));
            $targetMinutes = $submission ? (int) $submission->target_minutes : (int) $schedule['target_minutes'];
            $summary = [
                'normal_minutes' => $normalMinutes,
                'target_minutes' => $targetMinutes,
                'remaining_minutes' => $schedule['requires_target'] ? max(0, $targetMinutes - $normalMinutes) : 0,
                'completed_count' => $salesAgendas->where('status', 'done')->count(),
                'agenda_count' => $salesAgendas->count(),
                'submitted' => $submission !== null,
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
        $renderedGroups = $selectedGroups
            ->map(fn (array $group): array => [
                'coordinator_id' => $group['coordinator_id'] ?? null,
                'title' => $group['title'],
                'rows' => collect($group['sales'])->map(fn (User $salesUser): array => $summaries->get($salesUser->id))->values(),
            ])->values();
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
        $ruler = $this->ruler($agendas, $schedules);

        return [
            'date' => $date,
            'coordinator_options' => collect($groups)->filter(fn (array $group): bool => filled($group['coordinator_id'] ?? null))->map(fn (array $group): array => [
                'id' => (int) $group['coordinator_id'],
                'title' => $group['title'],
            ])->values(),
            'groups' => $renderedGroups,
            'sales_count' => $sales->count(),
            'submitted_count' => $summaries->where('submitted', true)->count(),
            'completed_count' => $summaries->sum('completed_count'),
            'agenda_count' => $summaries->sum('agenda_count'),
            'attention' => [
                'without_agenda' => $summaries->filter(fn (array $row): bool => $row['agenda_count'] === 0)->values(),
                'stale_leads' => $staleLeads,
                'missing_evidence' => $missingEvidence,
            ],
            'ruler' => $ruler,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  Collection<int, ContentItem>  $agendas
     * @return array<string, mixed>
     */
    private function row(User $sales, array $summary, Collection $agendas): array
    {
        $status = ! $summary['submitted'] ? 'Belum kirim'
            : ($summary['remaining_minutes'] > 0 ? 'Kurang '.SalesAgendaDurationFormatter::format($summary['remaining_minutes'])
                : 'Tercapai');

        return [
            'id' => $sales->id,
            'name' => $sales->name,
            'sales' => $sales,
            'agendas' => $agendas,
            'minutes' => $summary['normal_minutes'],
            'target_minutes' => $summary['target_minutes'],
            'remaining_minutes' => $summary['remaining_minutes'],
            'submitted' => $summary['submitted'],
            'completed_count' => $summary['completed_count'],
            'agenda_count' => $summary['agenda_count'],
            'status' => $status,
        ];
    }

    /**
     * @param  Collection<int, ContentItem>  $agendas
     * @param  Collection<int, array<string, mixed>>  $schedules
     * @return array{start: string, end: string, start_minutes: int, end_minutes: int}
     */
    private function ruler(Collection $agendas, Collection $schedules): array
    {
        $start = $schedules->map(fn (array $schedule): int => $this->minutes($schedule['start_time'] ?? null, 8 * 60))->min() ?? 8 * 60;
        $end = $schedules->map(fn (array $schedule): int => $this->minutes($schedule['end_time'] ?? null, 17 * 60))->max() ?? 17 * 60;
        $agendaEnd = $agendas->map(fn (ContentItem $agenda): int => $this->minutes($agenda->end_time, $end))->max();
        $end = max($end, (int) $agendaEnd);

        return [
            'start' => $this->formatTime($start),
            'end' => $this->formatTime($end),
            'start_minutes' => $start,
            'end_minutes' => $end,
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
