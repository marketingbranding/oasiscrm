<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SupervisorSalesMonitoringService
{
    private const DIRECT_COORDINATOR_FILTER = 'direct';

    public const DIRECT_COORDINATOR_LABEL = 'Langsung di bawah SPV';

    public const BM_DIRECT_LABEL = 'Langsung ke BM';

    public function __construct(
        private readonly OrganizationScopeService $organizationScope,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesTeamScopeService $salesTeamScope,
        private readonly SalesMonitoringProjectionService $projection,
        private readonly LeadAttentionService $leadAttention,
    ) {}

    public function isSupervisor(User $user): bool
    {
        return $user->hasPrimaryRole(['supervisor', 'manager', 'branch_manager']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{coordinator_id?: int|null, title: string, sales: Collection<int, User>}>
     */
    public function teamGroupsFor(User $actor, array $filters = []): array
    {
        $scope = $this->scope($actor);
        $team = $this->team($actor, $scope, includeHistorical: true);

        $groups = $team['coordinators']->map(function (User $coordinator) use ($team): array {
            $sales = collect($team['sales_ids_by_coordinator'][$coordinator->id] ?? [])
                ->map(fn (int $salesId) => $team['sales']->firstWhere('id', $salesId))
                ->filter()
                ->values();

            return ['coordinator_id' => $coordinator->id, 'title' => 'Tim '.$coordinator->name, 'sales' => $sales];
        })->filter(fn (array $group): bool => $group['sales']->isNotEmpty())->values();
        $groupedSalesIds = $groups->flatMap(fn (array $group): Collection => $group['sales']->pluck('id'));
        $directSalesIds = $team['direct_sales_ids'];
        $directSales = $team['sales']->whereIn('id', $directSalesIds)->reject(fn (User $sales): bool => $groupedSalesIds->contains($sales->id))->values();
        if ($directSales->isNotEmpty()) {
            $groups->push(['coordinator_id' => null, 'title' => 'Sales langsung di bawah SPV', 'sales' => $directSales]);
        }
        $unassigned = $team['sales']->reject(fn (User $sales): bool => $groupedSalesIds->contains($sales->id) || in_array($sales->id, $directSalesIds, true))->values();
        if ($unassigned->isNotEmpty()) {
            $groups->push(['coordinator_id' => null, 'title' => 'Sales lain', 'sales' => $unassigned]);
        }

        return $groups->all();
    }

    public function resolve(User $actor, array $filters, bool $paginate = true): array
    {
        $period = $this->period($filters);
        $scope = $this->scope($actor);
        $selectedBranchId = filled($filters['branch_id'] ?? null) ? (int) $filters['branch_id'] : null;
        if ($selectedBranchId !== null) {
            abort_unless(in_array($selectedBranchId, $scope['branch_ids'], true), 403);
            $scope['branch_ids'] = [$selectedBranchId];
            $scope['project_ids'] = LeadMaster::query()
                ->whereIn('id', $scope['project_ids'])
                ->where('branch_id', $selectedBranchId)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }
        $projectId = filled($filters['project_id'] ?? null) ? (int) $filters['project_id'] : null;
        if ($projectId !== null) {
            abort_unless(in_array($projectId, $scope['project_ids'], true), 403);
            $scope['project_ids'] = [$projectId];
        }
        $team = $this->team($actor, $scope, includeHistorical: true);
        $coordinatorFilter = filled($filters['coordinator_id'] ?? null) ? (string) $filters['coordinator_id'] : null;
        $coordinatorId = $coordinatorFilter !== self::DIRECT_COORDINATOR_FILTER && filled($coordinatorFilter) ? (int) $coordinatorFilter : null;
        $directFilter = $coordinatorFilter === self::DIRECT_COORDINATOR_FILTER;
        $salesId = filled($filters['sales_id'] ?? null) ? (int) $filters['sales_id'] : null;
        $detailSalesId = filled($filters['detail_sales_id'] ?? null) ? (int) $filters['detail_sales_id'] : null;
        $detailId = $detailSalesId ?? $salesId;

        abort_if($coordinatorFilter !== null && ! $directFilter && ! $team['coordinators']->contains('id', $coordinatorId), 403);
        abort_if($salesId && ! isset($team['coordinator_names_by_sales_id'][$salesId]) && ! in_array($salesId, $team['direct_sales_ids'], true), 403);
        abort_if($detailSalesId && ! isset($team['coordinator_names_by_sales_id'][$detailSalesId]) && ! in_array($detailSalesId, $team['direct_sales_ids'], true), 404);
        abort_if($coordinatorFilter !== null && $salesId && ! $this->salesBelongsToFilter($team, $coordinatorId, $directFilter, $salesId), 403);

        $sales = $team['sales'];
        if ($coordinatorId) {
            $sales = $sales->whereIn('id', $team['sales_ids_by_coordinator'][$coordinatorId] ?? [])->values();
        } elseif ($directFilter) {
            $sales = $sales->whereIn('id', $team['direct_sales_ids'])->values();
        }
        if ($salesId) {
            $sales = $sales->where('id', $salesId)->values();
        }
        $salesIds = $sales->pluck('id')->map(fn ($id) => (int) $id)->all();

        $agendaAggregate = $this->agendaBase($salesIds, $period, $scope)
            ->selectRaw("owner_user_id, COUNT(*) AS total, SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done, SUM(CASE WHEN COALESCE(activity_result, '') = '' AND status NOT IN ('cancelled', 'rescheduled') THEN 1 ELSE 0 END) AS missing")
            ->groupBy('owner_user_id')->get()->keyBy('owner_user_id');
        $leadAggregate = $this->leadAttention->decorate($this->leadBase($salesIds, $period, $scope))
            ->select('sales_leads.sales_user_id')
            ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN sync_status = 'pending_create' THEN 1 ELSE 0 END) AS pending_create, SUM(CASE WHEN sync_status = 'pending_update' THEN 1 ELSE 0 END) AS pending_update, SUM(CASE WHEN sync_status = 'sync_failed' THEN 1 ELSE 0 END) AS sync_failed, MAX({$this->leadAttention->latestActivityExpression()}) AS latest_activity_at")
            ->groupBy('sales_user_id')->get()->keyBy('sales_user_id');

        $salesRows = $sales->map(function (User $user) use ($agendaAggregate, $leadAggregate, $team) {
            $agenda = $agendaAggregate->get($user->id);
            $lead = $leadAggregate->get($user->id);

            return (object) [
                'id' => $user->id,
                'name' => $user->name,
                'coordinator_names' => $team['coordinator_names_by_sales_id'][$user->id] ?? (in_array($user->id, $team['direct_sales_ids'], true) ? [self::DIRECT_COORDINATOR_LABEL] : []),
                'branch_name' => $user->branch?->name,
                'project_name' => $user->resolved_project_name,
                'agenda_count' => (int) ($agenda?->total ?? 0),
                'agenda_done' => (int) ($agenda?->done ?? 0),
                'missing_result' => (int) ($agenda?->missing ?? 0),
                'lead_count' => (int) ($lead?->total ?? 0),
                'pending_create' => (int) ($lead?->pending_create ?? 0),
                'pending_update' => (int) ($lead?->pending_update ?? 0),
                'sync_failed' => (int) ($lead?->sync_failed ?? 0),
                'latest_agenda' => null,
                'latest_lead' => $lead?->latest_activity_at,
            ];
        });

        $latestAgendas = $this->agendaBase($salesIds, $period, $scope)->select('owner_user_id', DB::raw('MAX(scheduled_date) AS latest'))->groupBy('owner_user_id')->pluck('latest', 'owner_user_id');
        $salesRows->each(fn ($row) => $row->latest_agenda = $latestAgendas[$row->id] ?? null);

        $coordinators = $team['coordinators'];
        if ($coordinatorId) {
            $coordinators = $coordinators->where('id', $coordinatorId)->values();
        }
        $coordinatorRows = $coordinators->map(function (User $coordinator) use ($salesRows, $team) {
            $rows = $salesRows->whereIn('id', $team['sales_ids_by_coordinator'][$coordinator->id] ?? []);

            return (object) [
                'id' => $coordinator->id,
                'name' => $coordinator->name,
                'sales_count' => $rows->count(),
                'lead_count' => $rows->sum('lead_count'),
                'pending_create' => $rows->sum('pending_create'),
                'pending_update' => $rows->sum('pending_update'),
                'sync_failed' => $rows->sum('sync_failed'),
                'latest_lead' => $rows->max(fn ($row) => $row->latest_lead),
            ];
        });
        $directCoordinatorRow = function () use ($salesRows, $team): object {
            $rows = $salesRows->whereIn('id', $team['direct_sales_ids']);

            return (object) [
                'id' => self::DIRECT_COORDINATOR_FILTER,
                'name' => self::DIRECT_COORDINATOR_LABEL,
                'sales_count' => $rows->count(),
                'lead_count' => $rows->sum('lead_count'),
                'pending_create' => $rows->sum('pending_create'),
                'pending_update' => $rows->sum('pending_update'),
                'sync_failed' => $rows->sum('sync_failed'),
                'latest_lead' => $rows->max(fn ($row) => $row->latest_lead),
            ];
        };
        if ($directFilter) {
            $coordinatorRows = $team['direct_sales_ids'] === [] ? collect() : collect([$directCoordinatorRow()]);
        } elseif (! $coordinatorId && $team['direct_sales_ids'] !== []) {
            $coordinatorRows->prepend($directCoordinatorRow());
        }

        $detailIds = $detailId ? [$detailId] : $salesIds;
        $agendas = ($detailId || ! $paginate)
            ? $this->agendaBase($detailIds, $period, $scope)->with(['owner:id,name', 'branch:id,name', 'salesProject:id,project_name', 'evidence'])->orderByDesc('scheduled_date')->orderByDesc('id')
            : null;
        $leads = ($detailId || ! $paginate)
            ? $this->leadAttention->decorate($this->leadBase($detailIds, $period, $scope))->with([
                'sales:id,name',
                'branch:id,name',
                'project:id,project_name',
                'leadSource:id,name',
                'latestStatusHistory:id,sales_lead_id,status,changed_at',
            ])->orderByDesc('lead_date')->orderByDesc('id')
            : null;

        $agendaCollection = $agendas ? ($paginate ? $agendas->paginate(15, ['*'], 'agenda_page')->withQueryString() : $agendas->get()) : ($paginate ? null : collect());
        $leadCollection = $leads ? ($paginate ? $leads->paginate(15, ['*'], 'lead_page')->withQueryString() : $leads->get()) : ($paginate ? null : collect());
        if ($agendaCollection instanceof LengthAwarePaginator) {
            $agendaCollection->setCollection($this->projection->projectCollection($actor, 'agenda', $agendaCollection->getCollection(), 'owner_user_id'));
        } elseif ($agendaCollection instanceof Collection) {
            $agendaCollection = $this->projection->projectCollection($actor, 'agenda', $agendaCollection, 'owner_user_id');
        }
        if ($leadCollection instanceof LengthAwarePaginator) {
            $leadCollection->setCollection($this->projection->projectCollection($actor, 'lead', $leadCollection->getCollection(), 'sales_user_id'));
        } elseif ($leadCollection instanceof Collection) {
            $leadCollection = $this->projection->projectCollection($actor, 'lead', $leadCollection, 'sales_user_id');
        }

        $selectedSalesWeek = [];
        $selectedSalesStageCounts = ['lead_baru' => 0, 'dihubungi' => 0, 'tatap_muka' => 0, 'survey' => 0, 'utj' => 0];
        $selectedSalesStaleCount = 0;
        if ($detailId) {
            $selectedUser = $team['sales']->firstWhere('id', $detailId);
            $monitorDate = isset($filters['monitor_date'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                : CarbonImmutable::today(config('app.timezone'));
            $weekStart = $monitorDate->subDays(6)->startOfDay();
            $receiptService = app(SalesAgendaReceiptService::class);
            $weekAgendas = ContentItem::query()
                ->where('item_type', 'agenda')
                ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
                ->where('owner_user_id', $detailId)
                ->whereDate('scheduled_date', '>=', $weekStart->toDateString())
                ->whereDate('scheduled_date', '<=', $monitorDate->toDateString())
                ->whereNotIn('status', ['cancelled', 'rescheduled'])
                ->get(['scheduled_date', 'start_time', 'end_time', 'branch_id', 'is_outside_schedule']);
            $weekSubmissions = SalesAgendaDaySubmission::query()
                ->where('owner_user_id', $detailId)
                ->whereDate('scheduled_date', '>=', $weekStart->toDateString())
                ->whereDate('scheduled_date', '<=', $monitorDate->toDateString())
                ->get(['scheduled_date', 'target_minutes'])
                ->keyBy(fn (SalesAgendaDaySubmission $submission): string => $submission->scheduled_date->toDateString());
            for ($offset = 6; $offset >= 0; $offset--) {
                $day = $monitorDate->subDays($offset);
                $schedule = $receiptService->schedule($day, $selectedUser?->branch_id !== null ? (int) $selectedUser->branch_id : null);
                $dayAgendas = $weekAgendas->filter(fn (ContentItem $agenda): bool => $agenda->scheduled_date->toDateString() === $day->toDateString());
                $minutes = (int) $dayAgendas->sum(fn (ContentItem $agenda): int => $receiptService->effectiveMinutes($day, $agenda->start_time, $agenda->end_time, $selectedUser?->branch_id !== null ? (int) $selectedUser->branch_id : null));
                $submission = $weekSubmissions->get($day->toDateString());
                $selectedSalesWeek[] = [
                    'date' => $day->toDateString(),
                    'label' => $day->locale('id')->translatedFormat('D'),
                    'minutes' => $minutes,
                    'target_minutes' => $submission ? (int) $submission->target_minutes : (int) $schedule['target_minutes'],
                    'submitted' => $submission !== null,
                    'requires_target' => (bool) $schedule['requires_target'],
                ];
            }
            $stageFields = ['lead_stage', 'gugur_at', 'utj_at', 'surveyed_at', 'met_at', 'contacted_at', 'current_status'];
            SalesLead::query()
                ->where('sales_user_id', $detailId)
                ->whereIn('branch_id', $scope['branch_ids'])
                ->whereIn('project_id', $scope['project_ids'])
                ->activeForLeadViews()
                ->get($stageFields)
                ->each(function (SalesLead $lead) use (&$selectedSalesStageCounts): void {
                    $stage = $lead->resolveStageV3();
                    if (isset($selectedSalesStageCounts[$stage])) {
                        $selectedSalesStageCounts[$stage]++;
                    }
                });
            $selectedSalesStaleCount = $this->leadAttention
                ->attentionQueryFor(SalesLead::query()->where('sales_user_id', $detailId)->whereIn('branch_id', $scope['branch_ids'])->whereIn('project_id', $scope['project_ids'])->activeForLeadViews())
                ->get($stageFields)
                ->filter(fn (SalesLead $lead): bool => in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true))
                ->count();
        }

        $performanceRows = [];
        $performanceWorkdays = 0;
        if (($filters['view'] ?? 'harian') === 'kinerja') {
            $performance = app(TeamPerformanceService::class)->forSales(
                $sales,
                $period,
                $actor,
                $team['coordinator_names_by_sales_id'],
                self::DIRECT_COORDINATOR_LABEL,
                $team['direct_sales_ids'],
            );
            $performanceRows = $performance['rows'];
            $performanceWorkdays = $performance['workdays'];
        }

        $detailTab = in_array($filters['detail_tab'] ?? 'ringkasan', ['ringkasan', 'lead'], true) ? ($filters['detail_tab'] ?? 'ringkasan') : 'ringkasan';
        $leadStageFilter = $filters['lead_stage'] ?? 'semua';
        $leadQ = filled($filters['lead_q'] ?? null) ? trim((string) $filters['lead_q']) : null;
        $detailLeads = null;
        $selectedSalesWeekMovement = ['dihubungi' => 0, 'tatap_muka' => 0, 'survey' => 0, 'utj' => 0];
        if ($detailId) {
            $monitorDateForDetail = isset($filters['monitor_date'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                : CarbonImmutable::today(config('app.timezone'));
            $detailMovementPeriod = (($filters['view'] ?? 'harian') === 'kinerja') ? $period : [
                'from' => $monitorDateForDetail->startOfWeek(),
                'to' => $monitorDateForDetail->endOfWeek(),
            ];
            $selectedSalesWeekMovement = app(SalesFeeReportService::class)->stageMovementCounts(
                [$detailId],
                $detailMovementPeriod['from']->startOfDay(),
                $detailMovementPeriod['to']->endOfDay(),
            )[$detailId] ?? $selectedSalesWeekMovement;
            if ($detailTab === 'lead') {
                $allDetailLeads = $this->leadAttention->decorate(SalesLead::query()->where('sales_user_id', $detailId)->whereIn('branch_id', $scope['branch_ids'])->whereIn('project_id', $scope['project_ids'])->activeForLeadViews())
                    ->with(['project:id,project_name'])
                    ->get();
                $filteredDetailLeads = $allDetailLeads
                    ->when($leadQ !== null && $leadQ !== '', function ($leads) use ($leadQ) {
                        $digits = preg_replace('/\D+/', '', $leadQ);

                        return $leads->filter(fn (SalesLead $lead): bool => mb_stripos($lead->customer_name, $leadQ) !== false || ($digits !== '' && str_contains(preg_replace('/\D+/', '', (string) $lead->phone), $digits)));
                    })
                    ->when($leadStageFilter === 'tanpa_kabar', fn ($leads) => $leads->filter(fn (SalesLead $lead): bool => $lead->needs_attention && in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true)))
                    ->when(in_array($leadStageFilter, ['lead_baru', 'dihubungi', 'tatap_muka', 'survey', 'utj'], true), fn ($leads) => $leads->filter(fn (SalesLead $lead): bool => $lead->resolveStageV3() === $leadStageFilter))
                    ->sortByDesc(fn (SalesLead $lead) => $lead->latest_activity_at?->timestamp ?? $lead->lead_date->timestamp)
                    ->values();
                $leadPage = max(1, (int) request()->query('lead_page', 1));
                $detailLeads = new LengthAwarePaginator(
                    $filteredDetailLeads->slice(($leadPage - 1) * 20, 20)->values(),
                    $filteredDetailLeads->count(),
                    20,
                    $leadPage,
                    ['path' => request()->url(), 'query' => request()->except('lead_page')],
                );
            }
        }

        return [
            'performanceRows' => $performanceRows,
            'performanceWorkdays' => $performanceWorkdays,
            'detailTab' => $detailTab,
            'leadStageFilter' => $leadStageFilter,
            'leadQ' => $leadQ,
            'detailLeads' => $detailLeads,
            'selectedSalesWeekMovement' => $selectedSalesWeekMovement,
            'selectedSalesWeek' => $selectedSalesWeek,
            'selectedSalesStageCounts' => $selectedSalesStageCounts,
            'selectedSalesStaleCount' => $selectedSalesStaleCount,
            'period' => $period,
            'filters' => ['period' => $period['key'], 'date_from' => $period['from']->toDateString(), 'date_to' => $period['to']->toDateString(), 'branch_id' => $selectedBranchId, 'project_id' => $projectId, 'coordinator_id' => $coordinatorFilter, 'sales_id' => $salesId, 'detail_sales_id' => $detailSalesId, 'view' => $filters['view'] ?? 'harian', 'monitor_date' => $filters['monitor_date'] ?? null],
            'coordinators' => $team['coordinators'],
            'salesUsers' => $coordinatorId ? $team['sales']->whereIn('id', $team['sales_ids_by_coordinator'][$coordinatorId] ?? [])->values() : ($directFilter ? $team['sales']->whereIn('id', $team['direct_sales_ids'])->values() : $team['sales']),
            'kpi' => [
                'coordinator_count' => $directFilter ? 0 : $coordinatorRows->count(),
                'sales_count' => $salesRows->count(),
                'agenda_count' => $salesRows->sum('agenda_count'),
                'agenda_done' => $salesRows->sum('agenda_done'),
                'lead_count' => $salesRows->sum('lead_count'),
                'pending_create' => $salesRows->sum('pending_create'),
                'pending_update' => $salesRows->sum('pending_update'),
                'sync_failed' => $salesRows->sum('sync_failed'),
            ],
            'attention' => [
                'without_agenda' => $salesRows->where('agenda_count', 0)->values(),
                'pending' => $salesRows->filter(fn ($row) => $row->pending_create + $row->pending_update + $row->sync_failed > 0)->values(),
                'missing_result' => $salesRows->where('missing_result', '>', 0)->values(),
            ],
            'coordinatorRows' => $coordinatorRows,
            'salesRows' => $salesRows,
            'coordinatorNamesBySalesId' => $team['coordinator_names_by_sales_id'],
            'directCoordinatorLabel' => self::DIRECT_COORDINATOR_LABEL,
            'agendas' => $agendaCollection,
            'leads' => $leadCollection,
        ];
    }

    public function exportData(User $actor, array $filters): array
    {
        return $this->resolve($actor, $filters, false);
    }

    private function salesBelongsToFilter(array $team, ?int $coordinatorId, bool $directFilter, int $salesId): bool
    {
        if ($directFilter) {
            return in_array($salesId, $team['direct_sales_ids'], true);
        }

        return in_array($salesId, $team['sales_ids_by_coordinator'][$coordinatorId] ?? [], true);
    }

    private function period(array $filters): array
    {
        $timezone = config('app.timezone');
        $today = now($timezone)->toImmutable();
        $key = in_array($filters['period'] ?? 'today', ['today', 'week', 'last_week', 'month', 'custom'], true) ? ($filters['period'] ?? 'today') : 'today';
        [$from, $to] = match ($key) {
            'week' => [$today->startOfWeek(), $today->endOfWeek()],
            'last_week' => [$today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()],
            'month' => [$today->startOfMonth(), $today->endOfMonth()],
            'custom' => [CarbonImmutable::parse($filters['date_from'] ?? $today, $timezone)->startOfDay(), CarbonImmutable::parse($filters['date_to'] ?? $today, $timezone)->endOfDay()],
            default => [$today->startOfDay(), $today->endOfDay()],
        };
        abort_if($from->gt($to), 422);

        return compact('key', 'from', 'to');
    }

    /**
     * Cabang dan proyek aktif yang boleh dilihat aktor, tanpa memperluas scope.
     *
     * @return array{branch_ids: array<int, int>, project_ids: array<int, int>}
     */
    public function scope(User $actor): array
    {
        $branchIds = array_values(array_intersect(
            $this->organizationScope->branchIds($actor, 'sales_pocketbook', 'view'),
            $this->workspaceAccess->accessibleBranchIds($actor),
        ));
        $organizationProjectIds = $this->organizationScope->projectIds($actor, 'sales_pocketbook', 'view');
        $workspaceProjectIds = LeadMaster::query()
            ->whereIn('branch_id', $branchIds)
            ->whereIn('id', array_intersect($organizationProjectIds, $this->workspaceAccess->accessibleProjectIds($actor)))
            ->where('is_active', true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [
            'branch_ids' => $branchIds,
            'project_ids' => $workspaceProjectIds,
        ];
    }

    /**
     * Tim dalam scope aktor: atasan, koordinator, sales, dan peta penugasan.
     *
     * @param  array{branch_ids: array<int, int>, project_ids: array<int, int>}  $scope
     * @return array<string, mixed>
     */
    public function team(User $actor, array $scope, bool $includeHistorical = false): array
    {
        $canonical = $actor->hasPrimaryRole('branch_manager')
            ? $this->branchWideCanonical($scope)
            : $this->salesTeamScope->forWorkspace($actor, $scope['branch_ids'], $scope['project_ids'], includeHistorical: $includeHistorical);
        $coordinators = $canonical['coordinators']->sortBy('name')->values();
        $salesIdsByCoordinator = $canonical['sales_ids_by_coordinator']->map(
            fn ($ids) => $ids->map(fn ($id): int => (int) $id)->unique()->values()->all()
        )->all();
        $directSalesIds = $canonical['sales_ids_direct_by_supervisor']->flatten()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $coordinatorNames = $coordinators->keyBy('id');
        $coordinatorNamesBySalesId = collect($salesIdsByCoordinator)
            ->flatMap(fn ($salesIds, $coordinatorId) => collect($salesIds)->map(fn ($salesId) => [
                'sales_id' => $salesId,
                'name' => $coordinatorNames->get((int) $coordinatorId)?->name,
            ]))
            ->groupBy('sales_id')
            ->map(fn ($rows) => $rows->pluck('name')->filter()->unique()->sort()->values()->all())
            ->all();
        foreach ($directSalesIds as $directSalesId) {
            $coordinatorNamesBySalesId[$directSalesId] ??= [self::DIRECT_COORDINATOR_LABEL];
        }
        $sales = User::query()->whereIn('id', $canonical['sales']->pluck('id'))
            ->with([
                'role:id,slug',
                'branch:id,name',
                'assignedProjects' => fn ($query) => $query->whereIn('lead_master.id', $scope['project_ids'])
                    ->where('lead_master.is_active', true)
                    ->where('project_user.is_active', true)
                    ->where(fn ($query) => $query->whereNull('project_user.assignment_start_date')->orWhereDate('project_user.assignment_start_date', '<=', today()->toDateString()))
                    ->where(fn ($query) => $query->whereNull('project_user.assignment_end_date')->orWhereDate('project_user.assignment_end_date', '>=', today()->toDateString()))
                    ->orderByDesc('project_user.is_primary')
                    ->orderBy('lead_master.project_name'),
            ])->orderBy('name')->get(['id', 'name', 'branch_id', 'phone', 'is_active', 'account_status', 'supervisor_user_id', 'role_id']);
        $directSalesIds = array_values(array_intersect($directSalesIds, $sales->pluck('id')->map(fn ($id): int => (int) $id)->all()));
        if ($actor->hasPrimaryRole('branch_manager')) {
            $supervisorIds = $canonical['supervisors']->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $directSalesIds = [];
            foreach ($sales as $user) {
                if (blank($coordinatorNamesBySalesId[$user->id] ?? null)) {
                    $coordinatorNamesBySalesId[$user->id] = in_array((int) $user->supervisor_user_id, $supervisorIds, true)
                        ? [self::DIRECT_COORDINATOR_LABEL]
                        : [self::BM_DIRECT_LABEL];
                }
                $labels = $coordinatorNamesBySalesId[$user->id];
                if ($labels === [self::DIRECT_COORDINATOR_LABEL] || $labels === [self::BM_DIRECT_LABEL]) {
                    $directSalesIds[] = (int) $user->id;
                }
            }
        }
        $sales->each(function (User $user) {
            $primary = $user->assignedProjects->where('pivot.is_primary', true);
            $project = $primary->count() === 1 ? $primary->first() : ($user->assignedProjects->count() === 1 ? $user->assignedProjects->first() : null);
            $user->setAttribute('resolved_project_name', $project?->project_name);
        });

        return [
            'coordinators' => $coordinators,
            'supervisors' => $canonical['supervisors'],
            'coordinator_ids_by_supervisor' => $canonical['coordinator_ids_by_supervisor'],
            'sales' => $sales,
            'coordinator_names_by_sales_id' => $coordinatorNamesBySalesId,
            'direct_sales_ids' => $directSalesIds,
            'sales_ids_by_coordinator' => $salesIdsByCoordinator,
            'sales_ids_direct_by_supervisor' => $canonical['sales_ids_direct_by_supervisor'],
        ];
    }

    /**
     * Branch Manager melihat semua sales aktif di cabangnya, tanpa bergantung
     * pada rantai atasan. Hierarki hanya dipakai untuk mengelompokkan tampilan.
     *
     * @param  array{branch_ids: array<int, int>, project_ids: array<int, int>}  $scope
     * @return array<string, mixed>
     */
    private function branchWideCanonical(array $scope): array
    {
        $sales = User::query()
            ->whereIn('branch_id', $scope['branch_ids'])
            ->where('is_active', true)
            ->where('account_status', AccountStatus::Active)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'sales'))
            ->with('role:id,slug')
            ->get(['id', 'name', 'branch_id', 'supervisor_user_id', 'is_active', 'account_status', 'role_id']);
        $salesIds = $sales->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $mappings = $salesIds === [] ? collect() : SalesCoordinatorSales::query()
            ->where('is_active', true)
            ->whereIn('sales_user_id', $salesIds)
            ->where(fn (Builder $query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', today()->toDateString()))
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', today()->toDateString()))
            ->get(['coordinator_user_id', 'sales_user_id']);

        $coordinators = User::query()
            ->whereIn('id', $mappings->pluck('coordinator_user_id')->unique())
            ->where('is_active', true)
            ->where('account_status', AccountStatus::Active)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'sales_coordinator'))
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id', 'supervisor_user_id']);
        $mappings = $mappings->whereIn('coordinator_user_id', $coordinators->pluck('id'));

        $supervisors = User::query()
            ->whereIn('id', $coordinators->pluck('supervisor_user_id')->merge($sales->pluck('supervisor_user_id'))->filter()->unique())
            ->where('is_active', true)
            ->where('account_status', AccountStatus::Active)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'supervisor'))
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id']);

        $salesIdsByCoordinator = $mappings->groupBy('coordinator_user_id')->map(
            fn (Collection $rows): Collection => $rows->pluck('sales_user_id')->map(fn ($id): int => (int) $id)->unique()->values()
        );
        $coordinatedSalesIds = $salesIdsByCoordinator->flatten()->all();
        $salesIdsDirectBySupervisor = $sales
            ->reject(fn (User $user): bool => in_array((int) $user->id, $coordinatedSalesIds, true))
            ->filter(fn (User $user): bool => $supervisors->contains('id', (int) $user->supervisor_user_id))
            ->groupBy(fn (User $user): int => (int) $user->supervisor_user_id)
            ->map(fn (Collection $rows): Collection => $rows->pluck('id')->map(fn ($id): int => (int) $id)->values());

        return [
            'supervisors' => $supervisors,
            'coordinators' => $coordinators,
            'sales' => $sales,
            'sales_ids_by_coordinator' => $salesIdsByCoordinator,
            'coordinator_ids_by_supervisor' => $coordinators
                ->filter(fn (User $coordinator): bool => $supervisors->contains('id', (int) $coordinator->supervisor_user_id))
                ->groupBy(fn (User $coordinator): int => (int) $coordinator->supervisor_user_id)
                ->map(fn (Collection $rows): Collection => $rows->pluck('id')->map(fn ($id): int => (int) $id)->values()),
            'sales_ids_direct_by_supervisor' => $salesIdsDirectBySupervisor,
        ];
    }

    private function agendaBase(array $salesIds, array $period, array $scope): Builder
    {
        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->whereIn('branch_id', $scope['branch_ids'])
            ->where(function (Builder $query) use ($scope) {
                $query->whereIn('sales_project_id', $scope['project_ids'])
                    ->orWhereNull('sales_project_id');
            })
            ->whereDate('scheduled_date', '>=', $period['from']->toDateString())
            ->whereDate('scheduled_date', '<=', $period['to']->toDateString());
    }

    private function leadBase(array $salesIds, array $period, array $scope): Builder
    {
        return SalesLead::query()->activeForLeadViews()
            ->whereIn('sales_user_id', $salesIds)
            ->whereIn('branch_id', $scope['branch_ids'])
            ->whereIn('project_id', $scope['project_ids'])
            ->whereDate('lead_date', '>=', $period['from']->toDateString())
            ->whereDate('lead_date', '<=', $period['to']->toDateString());
    }
}
