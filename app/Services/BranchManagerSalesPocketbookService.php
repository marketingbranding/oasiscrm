<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\SalesLeadTarget;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Ringkasan cabang untuk Branch Manager: peta cabang, kartu proyek,
 * daftar keputusan, dan corong lead. Hanya membaca, memakai scope
 * SalesTeamScopeService dan sumber angka yang sudah dipakai layar lain.
 */
class BranchManagerSalesPocketbookService
{
    public function __construct(
        private readonly SupervisorSalesMonitoringService $monitoring,
        private readonly LeadAttentionService $leadAttention,
        private readonly SalesFeeReportService $feeReport,
        private readonly SalesAgendaReceiptService $receiptService,
    ) {}

    /**
     * @param  array{branch_ids: array<int, int>, project_ids: array<int, int>}  $scope
     * @param  array<string, mixed>  $dayBoard
     * @return array<string, mixed>
     */
    public function build(User $actor, array $scope, ?int $projectId, array $dayBoard): array
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $monthStart = $today->startOfMonth();
        $monthEnd = $today->endOfMonth();
        $projectIds = $projectId !== null ? [$projectId] : $scope['project_ids'];
        $team = $this->monitoring->team($actor, ['branch_ids' => $scope['branch_ids'], 'project_ids' => $projectIds], includeHistorical: true);
        $sales = $team['sales'];
        $salesIds = $sales->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $coordinatorNames = $team['coordinator_names_by_sales_id'];
        $directLabel = SupervisorSalesMonitoringService::DIRECT_COORDINATOR_LABEL;
        $directBmLabel = SupervisorSalesMonitoringService::BM_DIRECT_LABEL;
        $directLabels = [$directLabel, $directBmLabel];
        $salesProjects = $sales->mapWithKeys(fn (User $user): array => [
            (int) $user->id => $this->resolvedProjectId($user),
        ]);
        $salesNames = $sales->pluck('name', 'id');
        $projects = LeadMaster::query()
            ->whereIn('id', $projectIds)
            ->orderBy('project_name')
            ->get(['id', 'project_name']);

        $newLeads = SalesLead::query()
            ->activeForLeadViews()
            ->whereIn('sales_user_id', $salesIds)
            ->whereIn('branch_id', $scope['branch_ids'])
            ->whereIn('project_id', $projectIds)
            ->whereBetween('lead_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->selectRaw('sales_user_id, project_id, COUNT(*) AS total')
            ->groupBy('sales_user_id', 'project_id')
            ->get();
        $movement = $this->feeReport->stageMovementCounts(
            $salesIds,
            $monthStart->startOfDay(),
            $monthEnd->endOfDay(),
            count($scope['branch_ids']) === 1 ? $scope['branch_ids'][0] : null,
            $projectIds,
        );
        $targets = SalesLeadTarget::query()
            ->whereIn('sales_user_id', $salesIds)
            ->where('period_year', $monthStart->year)
            ->where('period_month', $monthStart->month)
            ->get(['sales_user_id', 'lead_target', 'target_leads'])
            ->mapWithKeys(fn (SalesLeadTarget $target): array => [
                (int) $target->sales_user_id => (int) ($target->lead_target ?? $target->target_leads ?? 0),
            ]);
        $staleLeads = $salesIds === [] ? collect() : $this->leadAttention->contactStaleLeads(
            SalesLead::query()
                ->whereIn('sales_user_id', $salesIds)
                ->whereIn('branch_id', $scope['branch_ids'])
                ->whereIn('project_id', $projectIds)
                ->activeForLeadViews()
        );
        $staleBySales = $staleLeads->groupBy('sales_user_id')->map->count();
        $staleByProject = $staleLeads->groupBy('project_id')->map->count();
        $todayRows = collect($dayBoard['groups_all'] ?? [])
            ->flatMap(fn (array $group): Collection => $group['rows'])
            ->keyBy(fn (array $row): int => (int) $row['id']);

        $lastWeekStart = $today->subWeek()->startOfWeek();
        $lastWeekEnd = $today->subWeek()->endOfWeek();
        $lastWeekAgendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->whereDate('scheduled_date', '>=', $lastWeekStart->toDateString())
            ->whereDate('scheduled_date', '<=', $lastWeekEnd->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->get(['owner_user_id', 'scheduled_date', 'start_time', 'end_time', 'branch_id', 'is_outside_schedule']);
        $lastWeekPlans = SalesAgendaDaySubmission::query()
            ->whereIn('owner_user_id', $salesIds)
            ->whereDate('scheduled_date', '>=', $lastWeekStart->toDateString())
            ->whereDate('scheduled_date', '<=', $lastWeekEnd->toDateString())
            ->get(['owner_user_id', 'scheduled_date'])
            ->groupBy('owner_user_id')
            ->map->count();
        $lastWeekMinutes = $lastWeekAgendas->groupBy('owner_user_id')->map(
            fn (Collection $agendas, $salesId): int => (int) $agendas->sum(
                fn (ContentItem $agenda): int => $this->receiptService->effectiveMinutes(
                    CarbonImmutable::parse($agenda->scheduled_date),
                    $agenda->start_time,
                    $agenda->end_time,
                    $agenda->branch_id !== null ? (int) $agenda->branch_id : null,
                )
            )
        );

        $projectCards = [];
        $projectsWithoutSales = [];
        $funnelStageKeys = ['lead_baru', 'dihubungi', 'tatap_muka', 'survey', 'utj'];
        $projectFunnel = [];
        $branchLeadCount = 0;
        $branchTarget = 0;
        $branchUtj = 0;
        $branchPlansSubmitted = 0;
        $branchPlansTotal = 0;
        $projectsWithoutCoordinator = [];
        $projectsWithoutTarget = [];
        $unsubmittedByProject = [];
        $activityWithoutPlan = [];
        foreach ($projects as $project) {
            $projectSales = $sales->filter(fn (User $user): bool => ($salesProjects[$user->id] ?? null) === (int) $project->id)->values();
            $projectSalesIds = $projectSales->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $projectLeadCount = (int) $newLeads->where('project_id', $project->id)->sum('total');
            $projectTarget = (int) $projectSales->sum(fn (User $user): int => $targets[$user->id] ?? 0);
            $projectMovement = array_fill_keys($funnelStageKeys, 0);
            $projectMovement['lead_baru'] = $projectLeadCount;
            foreach ($projectSalesIds as $salesId) {
                foreach (['dihubungi', 'tatap_muka', 'survey', 'utj'] as $stage) {
                    $projectMovement[$stage] += (int) ($movement[$salesId][$stage] ?? 0);
                }
            }
            $projectCoordinators = collect($projectSalesIds)
                ->flatMap(fn (int $salesId): array => array_values(array_filter(
                    $coordinatorNames[$salesId] ?? [],
                    fn (?string $name): bool => filled($name) && ! in_array($name, $directLabels, true),
                )))
                ->unique()
                ->sort()
                ->values();
            $coordinatorCounts = [];
            foreach ($projectSalesIds as $salesId) {
                foreach (array_unique(array_filter($coordinatorNames[$salesId] ?? [], fn (?string $name): bool => filled($name) && ! in_array($name, $directLabels, true))) as $coordinatorName) {
                    $coordinatorCounts[$coordinatorName] = ($coordinatorCounts[$coordinatorName] ?? 0) + 1;
                }
            }
            ksort($coordinatorCounts);
            $directSalesCount = $projectSales->filter(
                fn (User $user): bool => array_intersect($directLabels, $coordinatorNames[$user->id] ?? []) !== []
            )->count();
            $directSpvCount = $projectSales->filter(
                fn (User $user): bool => in_array($directLabel, $coordinatorNames[$user->id] ?? [], true)
            )->count();
            $directBmCount = $projectSales->filter(
                fn (User $user): bool => in_array($directBmLabel, $coordinatorNames[$user->id] ?? [], true)
            )->count();
            $projectSubmitted = $projectSalesIds === [] ? 0 : $projectSales->filter(
                fn (User $user): bool => ($todayRows[$user->id]['submitted'] ?? false) && ($todayRows[$user->id]['requires_target'] ?? false)
            )->count();
            $projectStale = (int) ($staleByProject[$project->id] ?? 0);
            $pace = $this->pace($projectLeadCount, $projectTarget, $today);
            if ($projectSales->isEmpty()) {
                $projectsWithoutSales[] = $project->project_name;

                continue;
            }
            $projectCards[] = [
                'id' => (int) $project->id,
                'name' => $project->project_name,
                'sales_count' => $projectSales->count(),
                'coordinators' => $projectCoordinators->all(),
                'coordinator_rows' => collect($coordinatorCounts)
                    ->map(fn (int $count, string $name): array => ['name' => $name, 'sales_count' => $count])
                    ->values()
                    ->all(),
                'direct_sales_count' => $directSalesCount,
                'direct_spv_count' => $directSpvCount,
                'direct_bm_count' => $directBmCount,
                'lead_count' => $projectLeadCount,
                'target' => $projectTarget,
                'pace' => $pace,
                'plans_submitted' => $projectSubmitted,
                'plans_total' => $projectSales->count(),
                'stale_count' => $projectStale,
                'stale_sales' => $projectSales
                    ->map(fn (User $user): array => ['name' => $user->name, 'count' => (int) ($staleBySales[$user->id] ?? 0)])
                    ->filter(fn (array $row): bool => $row['count'] > 0)
                    ->sortByDesc('count')
                    ->values()
                    ->all(),
                'untargeted_sales_count' => $projectSales->filter(fn (User $user): bool => ($targets[$user->id] ?? 0) <= 0)->count(),
                'unsubmitted_sales_count' => $projectSales->count() - $projectSubmitted,
                'movement' => $projectMovement,
            ];
            $projectFunnel[] = [
                'name' => $project->project_name,
                'counts' => $projectMovement,
            ];
            $branchLeadCount += $projectLeadCount;
            $branchTarget += $projectTarget;
            $branchUtj += $projectMovement['utj'];
            $branchPlansSubmitted += $projectSubmitted;
            $branchPlansTotal += $projectSales->count();

            if ($projectCoordinators->isEmpty()) {
                $projectsWithoutCoordinator[] = [
                    'id' => (int) $project->id,
                    'name' => $project->project_name,
                    'sales_count' => $projectSales->count(),
                ];
            }
            if ($projectTarget <= 0) {
                $projectsWithoutTarget[] = $project->project_name;
            }
            if ($projectSubmitted < $projectSales->count()) {
                $unsubmittedByProject[] = [
                    'name' => $project->project_name,
                    'count' => $projectSales->count() - $projectSubmitted,
                    'total' => $projectSales->count(),
                ];
            }
            foreach ($projectSales as $salesUser) {
                if (($lastWeekMinutes[$salesUser->id] ?? 0) > 0 && ($lastWeekPlans[$salesUser->id] ?? 0) === 0) {
                    $activityWithoutPlan[] = [
                        'name' => $salesUser->name,
                        'first_name' => explode(' ', trim((string) $salesUser->name))[0],
                        'user_id' => (int) $salesUser->id,
                        'project_id' => (int) $project->id,
                    ];
                }
            }
        }

        usort($activityWithoutPlan, fn (array $a, array $b): int => $a['name'] <=> $b['name']);
        $activityWithoutPlan = array_slice($activityWithoutPlan, 0, 2);

        $monthName = $today->locale('id')->translatedFormat('F');
        $decisionItems = [];
        if ($projectsWithoutCoordinator !== []) {
            $totalDirect = array_sum(array_column($projectsWithoutCoordinator, 'sales_count'));
            $decisionItems[] = [
                'tone' => 'red',
                'title' => 'Proyek tanpa koordinator: '.implode(', ', array_column($projectsWithoutCoordinator, 'name')),
                'detail' => $totalDirect.' sales langsung ke SPV atau BM',
                'tag' => 'Diatur pusat',
                'label' => 'Lihat '.$totalDirect.' sales',
                'url' => route('sales-pocketbook.index', array_filter([
                    'tab' => 'report',
                    'project_id' => count($projectsWithoutCoordinator) === 1 ? $projectsWithoutCoordinator[0]['id'] : null,
                ])),
            ];
        }
        if ($projectsWithoutTarget !== []) {
            $decisionItems[] = [
                'tone' => 'red',
                'title' => 'Target lead '.$monthName.' belum ditetapkan: '.implode(', ', $projectsWithoutTarget),
                'detail' => null,
                'tag' => 'Diatur pusat',
                'label' => 'Lihat kinerja',
                'url' => route('sales-pocketbook.index', ['tab' => 'report']),
            ];
        }
        foreach ($activityWithoutPlan as $row) {
            $hours = str_replace('.', ',', rtrim(rtrim(number_format(($lastWeekMinutes[$row['user_id']] ?? 0) / 60, 1, '.', ''), '0'), '.'));
            $decisionItems[] = [
                'tone' => 'amber',
                'title' => $row['name'].': '.$hours.' jam kegiatan, 0 dari 5 rencana terkirim',
                'detail' => 'Minggu lalu',
                'tag' => null,
                'label' => 'Lihat '.$row['first_name'],
                'url' => route('sales-pocketbook.index', ['tab' => 'today', 'project_id' => $row['project_id'], 'detail_sales_id' => $row['user_id']]),
            ];
        }
        if ($staleLeads->isNotEmpty()) {
            $topStale = $staleLeads->groupBy('sales_user_id')
                ->map->count()
                ->sortDesc()
                ->take(3);
            $names = $topStale->keys()->map(fn ($id): string => (string) ($salesNames[$id] ?? ''))->filter()->implode(', ');
            $decisionItems[] = [
                'tone' => 'amber',
                'title' => $staleLeads->count().' lead Tatap muka/Survey tanpa kabar',
                'detail' => $names,
                'tag' => null,
                'label' => 'Lihat lead',
                'url' => route('sales-pocketbook.index', ['tab' => 'report']),
            ];
        }
        if ($branchPlansSubmitted < $branchPlansTotal) {
            $decisionItems[] = [
                'tone' => 'amber',
                'title' => ($branchPlansTotal - $branchPlansSubmitted).' dari '.$branchPlansTotal.' sales belum kirim rencana hari ini',
                'detail' => collect($unsubmittedByProject)
                    ->map(fn (array $row): string => $row['name'].' '.$row['count'].'/'.$row['total'])
                    ->implode(' · '),
                'tag' => null,
                'label' => 'Lihat hari ini',
                'url' => route('sales-pocketbook.index', ['tab' => 'today']),
            ];
        }
        $decisionItems = array_slice($decisionItems, 0, 5);

        $funnel = [];
        foreach ($funnelStageKeys as $stage) {
            $rows = collect($projectFunnel)->map(fn (array $row): array => [
                'name' => $row['name'],
                'count' => (int) ($row['counts'][$stage] ?? 0),
                'ratio' => $stage === 'utj'
                    ? ($row['counts']['lead_baru'] > 0 ? round($row['counts']['utj'] / $row['counts']['lead_baru'] * 100) : 0)
                    : null,
            ])->values()->all();
            $funnel[] = [
                'key' => $stage,
                'label' => match ($stage) {
                    'lead_baru' => 'Lead baru',
                    'dihubungi' => 'Dihubungi',
                    'tatap_muka' => 'Tatap muka',
                    'survey' => 'Survey',
                    default => 'UTJ',
                },
                'total' => array_sum(array_column($rows, 'count')),
                'max' => max(1, ...array_column($rows, 'count')),
                'rows' => $rows,
            ];
        }

        $today = CarbonImmutable::today(config('app.timezone'));
        $supervisorBoxes = $this->supervisorBoxes($team, $salesIds, $coordinatorNames, $directLabel, $salesProjects);
        $branchPace = $this->pace($branchLeadCount, $branchTarget, $today);

        return [
            'branch' => [
                'name' => $actor->branch?->name,
                'lead_count' => $branchLeadCount,
                'target' => $branchTarget,
                'target_label' => $branchTarget > 0 ? 'dari target '.$branchTarget : 'target belum ditetapkan',
                'utj_count' => $branchUtj,
                'plans_submitted' => $branchPlansSubmitted,
                'plans_total' => $branchPlansTotal,
                'stale_count' => $staleLeads->count(),
                'pace' => $branchPace,
                'day_index' => $today->day,
                'days_in_month' => $today->daysInMonth,
                'month_name' => $today->locale('id')->translatedFormat('F'),
                'today_label' => $today->locale('id')->translatedFormat('j F Y'),
            ],
            'supervisors' => $supervisorBoxes,
            'has_direct_to_bm' => collect($supervisorBoxes)->contains(fn (array $box): bool => ($box['direct'] ?? false) && $box['name'] === SupervisorSalesMonitoringService::BM_DIRECT_LABEL),
            'projects' => $projectCards,
            'projects_without_sales' => $projectsWithoutSales,
            'decisions' => $decisionItems,
            'decision_count' => count($decisionItems),
            'funnel' => $funnel,
            'funnel_legend' => array_map(
                fn (int $index, array $row): array => [
                    'name' => $row['name'],
                    'class' => $index === 0 ? 'black' : ($index === 1 ? 'yellow' : 'gray'),
                ],
                array_keys($projectFunnel),
                array_values($projectFunnel),
            ),
            'path_note' => 'Jalur lapor: Sales → Koordinator → SPV → BM. Kalau koordinator kosong, sales lapor langsung ke SPV. Kalau SPV kosong, koordinator dan sales lapor langsung ke BM. Penunjukan dan target diatur pusat.',
        ];
    }

    private function resolvedProjectId(User $user): ?int
    {
        $primary = $user->assignedProjects->where('pivot.is_primary', true);
        $project = $primary->count() === 1 ? $primary->first() : ($user->assignedProjects->count() === 1 ? $user->assignedProjects->first() : null);

        return $project?->id !== null ? (int) $project->id : null;
    }

    /**
     * @return array{ratio: float, percent: int, tone: string, label: string}
     */
    private function pace(int $leadCount, int $target, CarbonImmutable $today): array
    {
        $expected = $today->day / $today->daysInMonth;
        if ($target <= 0) {
            return ['ratio' => 0.0, 'percent' => 0, 'tone' => 'neutral', 'label' => 'target belum ditetapkan'];
        }
        $ratio = $leadCount / $target;

        return [
            'ratio' => $ratio,
            'percent' => (int) round(min(1, $ratio) * 100),
            'tone' => $ratio >= $expected ? 'green' : ($ratio >= $expected * 0.6 ? 'amber' : 'red'),
            'label' => match (true) {
                $ratio >= $expected => 'sesuai laju bulan ini',
                $ratio >= $expected * 0.6 => 'sedikit di belakang laju',
                default => 'jauh di belakang laju',
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $team
     * @param  array<int, int>  $salesIds
     * @param  array<int, array<int, string>>  $coordinatorNames
     * @param  Collection<int, int|null>  $salesProjects
     * @return array<int, array{name: string, sales_count: int, coordinator_count: int, project_count: int, direct: bool}>
     */
    private function supervisorBoxes(array $team, array $salesIds, array $coordinatorNames, string $directLabel, Collection $salesProjects): array
    {
        $boxes = [];
        $covered = [];
        $projectCount = fn (Collection $ids): int => $ids
            ->map(fn (int $id): ?int => $salesProjects[$id] ?? null)
            ->filter()
            ->unique()
            ->count();
        foreach ($team['supervisors'] as $supervisor) {
            $coordinatorIds = $team['coordinator_ids_by_supervisor'][$supervisor->id] ?? collect();
            $coordinatorSales = collect($coordinatorIds)->flatMap(
                fn ($id): array => $team['sales_ids_by_coordinator'][$id] ?? []
            )->map(fn ($id): int => (int) $id);
            $directSales = collect($team['sales_ids_direct_by_supervisor'][$supervisor->id] ?? [])->map(fn ($id): int => (int) $id);
            $covered = array_merge($covered, $coordinatorSales->all(), $directSales->all());
            if ($coordinatorSales->merge($directSales)->isEmpty()) {
                continue;
            }
            $boxes[] = [
                'name' => $supervisor->name,
                'sales_count' => $coordinatorSales->merge($directSales)->unique()->count(),
                'coordinator_count' => collect($coordinatorIds)->count(),
                'project_count' => $projectCount($coordinatorSales->merge($directSales)->unique()),
                'direct' => false,
            ];
        }
        $uncovered = array_values(array_diff($salesIds, array_unique($covered)));
        if ($uncovered !== []) {
            $boxes[] = [
                'name' => 'Langsung ke BM',
                'sales_count' => count($uncovered),
                'coordinator_count' => 0,
                'project_count' => $projectCount(collect($uncovered)),
                'direct' => true,
            ];
        }

        return $boxes;
    }
}
