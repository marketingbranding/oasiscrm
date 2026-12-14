<?php

namespace App\Services;

use App\Enums\SalesLeadStatus;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Models\SalesLeadStageHistory;
use App\Models\SalesLeadStatusHistory;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CoordinatorSalesMonitoringService
{
    public function __construct(
        private readonly CoordinatorLeadTeamService $coordinatorTeam,
        private readonly SalesTeamScopeService $salesTeamScope,
        private readonly OrganizationScopeService $organizationScope,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesAgendaReceiptService $receiptService,
        private readonly SalesMonitoringProjectionService $projection,
        private readonly SalesLeadSearchService $leadSearch,
        private readonly LeadAttentionService $leadAttention,
        private readonly FallbackCoordinatorService $fallback,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{coordinator_id?: int|null, title: string, sales: Collection<int, User>}>
     */
    public function teamGroupsFor(User $actor, array $filters = []): array
    {
        abort_unless($this->coordinatorTeam->isCoordinator($actor), 403);

        $scope = $this->scope($actor, 'sales_daily_plans');
        $sales = $this->salesUsers($actor, $scope, 'sales_daily_plans');
        $team = $this->salesTeamScope->for($actor);
        $salesById = $sales->keyBy('id');
        $groups = collect($team['coordinators'])->map(function (User $coordinator) use ($team, $salesById): array {
            $salesIds = $team['sales_ids_by_coordinator']->get($coordinator->id, collect());

            return [
                'coordinator_id' => $coordinator->id,
                'title' => 'Tim '.$coordinator->name,
                'sales' => $salesIds->map(fn (int $salesId) => $salesById->get($salesId))->filter()->values(),
            ];
        })->filter(fn (array $group): bool => $group['sales']->isNotEmpty())->values();
        $groupedIds = $groups->flatMap(fn (array $group) => $group['sales']->pluck('id'));
        $unassigned = $sales->reject(fn (User $salesUser): bool => $groupedIds->contains($salesUser->id))->values();

        if ($unassigned->isNotEmpty()) {
            $groups->push(['coordinator_id' => null, 'title' => 'Sales lain', 'sales' => $unassigned]);
        }

        return $groups->all();
    }

    public function canViewAgenda(User $actor, ContentItem $agenda): bool
    {
        if ($agenda->item_type !== 'agenda'
            || $agenda->agenda_type !== ContentItem::SALES_AGENDA_TYPE
            || ! in_array((int) $agenda->branch_id, $this->scope($actor)['branch_ids'], true)
            || ! in_array((int) $agenda->sales_project_id, $this->scope($actor)['project_ids'], true)) {
            return false;
        }

        $owner = $agenda->owner;
        if ($owner === null) {
            return false;
        }

        return in_array((int) $agenda->owner_user_id, $this->organizationScope->specialGrantUserIds($actor, 'sales_daily_plans'), true)
            || $this->fallback->canActFor($actor, $owner);
    }

    public function canManageAgenda(User $actor, ContentItem $agenda): bool
    {
        // WP-2.27 G7: keanggotaan tim saja tidak lagi memberi hak ubah. Koordinator
        // hanya mengubah kegiatan buatannya sendiri sebelum ada hasil/bukti;
        // kegiatan buatan Sales diperbaiki lewat "Minta ubah". Pengecualian:
        // grant edit khusus per subjek (BR-53) yang diberikan admin tetap berlaku.
        $hasEditGrant = $this->hasAgendaEditGrant($actor, $agenda);
        $isOwnAgenda = (int) $agenda->created_by === (int) $actor->id
            && blank($agenda->activity_result)
            && ! $agenda->evidence()->whereNull('purged_at')->exists();

        if (! ($isOwnAgenda || $hasEditGrant) || ! $this->canViewAgenda($actor, $agenda)) {
            return false;
        }

        // Aksi koordinator klasik tetap membutuhkan izin tim; SPV/BM memakai
        // fallback per Sales tanpa izin itu.
        return ! $actor->hasPrimaryRole('sales_coordinator')
            || $actor->hasPermission('sales_pocketbook.manage_team');
    }

    public function hasAgendaEditGrant(User $actor, ContentItem $agenda): bool
    {
        return in_array((int) $agenda->owner_user_id, $this->organizationScope->specialGrantUserIds($actor, 'sales_daily_plans', 'edit'), true);
    }

    public function weeklyIncompleteAgendas(User $actor, ?CarbonImmutable $referenceDate = null)
    {
        abort_unless($this->coordinatorTeam->isCoordinator($actor), 403);

        $today = ($referenceDate ?? CarbonImmutable::today(config('app.timezone')))->startOfDay();
        $scope = $this->scope($actor, 'sales_daily_plans');
        $salesUsers = $this->salesUsers($actor, $scope);
        $salesIds = $salesUsers->pluck('id')->map(fn ($id) => (int) $id)->all();

        $agendas = $this->agendaBase($salesIds, $scope, [
            'from' => $today->startOfWeek(),
            'to' => $today->subDay(),
        ])
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->where(function (Builder $query): void {
                $query->whereNull('activity_result')
                    ->orWhere('activity_result', '')
                    ->orWhereDoesntHave('evidence', fn (Builder $evidence) => $evidence->whereNull('purged_at'));
            })
            ->with(['owner:id,name', 'branch:id,name', 'salesProject:id,project_name', 'evidence'])
            ->orderBy('scheduled_date')
            ->orderBy('start_time')
            ->get();

        return $agendas->groupBy('owner_user_id')->map(function ($items) use ($actor) {
            $items->each(function (ContentItem $agenda): void {
                $agenda->setAttribute('missing_result', blank($agenda->activity_result));
                $agenda->setAttribute('missing_evidence', $agenda->evidence->whereNull('purged_at')->isEmpty());
            });

            return $this->projection->projectCollection($actor, 'agenda', $items, 'owner_user_id');
        })->sortKeys();
    }

    public function todayWorkspace(User $actor, ?CarbonImmutable $referenceDate = null, ?int $requestedSalesId = null): array
    {
        abort_unless($this->coordinatorTeam->isCoordinator($actor), 403);

        $date = ($referenceDate ?? CarbonImmutable::today(config('app.timezone')))->startOfDay();
        $scope = $this->scope($actor, 'sales_daily_plans');
        $salesUsers = $this->salesUsers($actor, $scope, 'sales_daily_plans');
        if ($requestedSalesId !== null) {
            abort_unless($salesUsers->contains('id', $requestedSalesId), 403);
            $salesUsers = $salesUsers->where('id', $requestedSalesId)->values();
        }
        $salesIds = $salesUsers->pluck('id')->map(fn ($id) => (int) $id)->all();
        $agendaItems = $this->agendaBase($salesIds, $scope, ['from' => $date, 'to' => $date])
            ->with(['evidence', 'rescheduledFrom:id,scheduled_date', 'revisions.actor:id,name'])
            ->orderBy('start_time')
            ->get()
            ->groupBy('owner_user_id')
            ->map(fn ($items) => $this->projection->projectCollection($actor, 'agenda', $items, 'owner_user_id'));
        $incompleteBySales = $this->weeklyIncompleteAgendas($actor, $date);
        $cards = $salesUsers->map(function (User $sales) use ($date, $incompleteBySales, $agendaItems): array {
            $summary = $this->receiptService->summarize($sales, $date);
            $backlogCount = $incompleteBySales->get($sales->id, collect())->count();
            $priority = ! $summary['submitted'] ? 0 : ($backlogCount > 0 ? 1 : ($summary['agenda_count'] > 0 && $summary['completed_count'] === $summary['agenda_count'] ? 3 : 2));

            return [
                'sales' => $sales,
                'summary' => $summary,
                'backlog_count' => $backlogCount,
                'priority' => $priority,
                'agenda_items' => $agendaItems->get($sales->id, collect()),
            ];
        })->sortBy(fn (array $card): array => [$card['priority'], $card['sales']->name])->values();

        return [
            'date' => $date,
            'cards' => $cards,
            'submitted_count' => $cards->where('summary.submitted', true)->count(),
            'sales_count' => $cards->count(),
            'completed_agenda_count' => $cards->sum(fn (array $card): int => $card['summary']['completed_count']),
            'agenda_count' => $cards->sum(fn (array $card): int => $card['summary']['agenda_count']),
            'incomplete_agendas' => $incompleteBySales,
            'incomplete_count' => $incompleteBySales->sum(fn ($items): int => $items->count()),
        ];
    }

    public function salesDetail(User $actor, int $salesId, ?CarbonImmutable $selectedDate = null): array
    {
        abort_unless($this->coordinatorTeam->isCoordinator($actor), 403);

        $scope = $this->scope($actor);
        $sales = $this->salesUsers($actor, $scope, 'sales_daily_plans')->firstWhere('id', $salesId);
        abort_unless($sales, 403);

        $date = ($selectedDate ?? CarbonImmutable::today(config('app.timezone')))->startOfDay();
        $receiptSummary = $this->receiptService->summarize($sales, $date);
        $weekStart = $date->startOfWeek();
        $weekEnd = $date->endOfWeek();
        $agendas = $this->agendaBase([$salesId], $scope, ['from' => $weekStart, 'to' => $weekEnd])
            ->with(['evidence', 'branch:id,name', 'salesProject:id,project_name', 'revisions.actor:id,name'])
            ->orderBy('scheduled_date')->orderBy('start_time')->get();
        $projectedAgendas = $this->projection->projectCollection($actor, 'agenda', $agendas, 'owner_user_id');
        $days = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $projectedAgendas): array {
            $day = $weekStart->addDays($offset);
            $items = $projectedAgendas->filter(fn (mixed $agenda): bool => CarbonImmutable::parse((string) data_get($agenda, 'scheduled_date', data_get($agenda, 'date')))->isSameDay($day));
            $incomplete = $items->contains(function (mixed $agenda): bool {
                if ($agenda instanceof ContentItem) {
                    return ! in_array($agenda->status, ['cancelled', 'rescheduled'], true)
                        && (blank($agenda->activity_result) || $agenda->evidence->whereNull('purged_at')->isEmpty());
                }

                return ! (bool) data_get($agenda, 'submitted', false);
            });

            return [
                'date' => $day,
                'items' => $items->values(),
                'state' => $items->isEmpty() ? ($day->isWeekend() ? 'weekend_empty' : 'weekday_empty') : ($incomplete ? 'incomplete' : 'complete'),
            ];
        });

        $selectedAgendas = $projectedAgendas->filter(fn (mixed $agenda): bool => CarbonImmutable::parse((string) data_get($agenda, 'scheduled_date', data_get($agenda, 'date')))->isSameDay($date))->values();
        $backlog = $agendas->filter(fn (ContentItem $agenda): bool => $agenda->scheduled_date?->lt($date)
            && ! in_array($agenda->status, ['cancelled', 'rescheduled'], true)
            && (blank($agenda->activity_result) || $agenda->evidence->whereNull('purged_at')->isEmpty()))->values();

        return [
            'sales' => $sales,
            'selected_date' => $date,
            'receipt_summary' => $receiptSummary,
            'week' => $days,
            'agendas' => $selectedAgendas,
            'backlog' => $this->projection->projectCollection($actor, 'agenda', $backlog, 'owner_user_id'),
        ];
    }

    public function resolve(User $actor, array $filters, bool $paginate = true): array
    {
        abort_unless($this->coordinatorTeam->isCoordinator($actor), 403);

        $period = $this->period($filters);
        $scope = $this->scope($actor, 'sales_leads');
        $filterSalesUsers = $this->salesUsers($actor, $scope, 'sales_leads');
        $salesId = filled($filters['sales_id'] ?? null) ? (int) $filters['sales_id'] : null;

        abort_if($salesId && ! $filterSalesUsers->contains('id', $salesId), 403);

        $salesUsers = $salesId
            ? $filterSalesUsers->where('id', $salesId)->values()
            : $filterSalesUsers;
        $salesIds = $salesUsers->pluck('id')->map(fn ($id) => (int) $id)->all();
        $leadNew = $this->leadBase($salesIds, $scope)
            ->whereDate('lead_date', '>=', $period['from']->toDateString())
            ->whereDate('lead_date', '<=', $period['to']->toDateString())
            ->selectRaw('sales_user_id, COUNT(*) AS total')->groupBy('sales_user_id')->pluck('total', 'sales_user_id');
        $statusCounts = $this->statusCounts($salesIds, $scope, $period);
        $salesRows = $salesUsers->map(function (User $sales) use ($leadNew, $statusCounts) {
            $counts = $statusCounts->get($sales->id, collect())->keyBy('status');

            return (object) [
                'id' => $sales->id,
                'name' => $sales->name,
                'branch_name' => $sales->branch?->name,
                'project_name' => $sales->resolved_project_name,
                'lead_new' => (int) ($leadNew[$sales->id] ?? 0),
                'face_to_face' => (int) ($counts[SalesLeadStatus::FaceToFace->value]?->total ?? 0),
                'site_visit' => (int) ($counts[SalesLeadStatus::SiteVisit->value]?->total ?? 0),
                'utj' => (int) ($counts[SalesLeadStatus::Utj->value]?->total ?? 0),
            ];
        });
        $agendas = $this->agendaBase($salesIds, $scope, $period)
            ->with(['owner:id,name', 'branch:id,name', 'salesProject:id,project_name', 'evidence', 'revisions.actor:id,name'])
            ->orderByDesc('scheduled_date')->orderByDesc('id');
        $leadWith = [
            'branch:id,name',
            'project:id,project_name',
            'sales:id,name',
            'leadSource:id,name',
            'latestStatusHistory:id,sales_lead_id,status,changed_at',
        ];
        // WP-2.27.1 A: daftar Lead tim tidak memakai periode tab Hari ini/Laporan.
        // Badge, chip, dan kartu "Tatap muka/Survey tanpa kabar" memakai satu
        // sumber yang sama: LeadAttentionService::contactStaleLeads().
        $leadChip = in_array($filters['lead_chip'] ?? null, ['attention', 'unowned', 'all'], true)
            ? $filters['lead_chip']
            : 'all';
        $leadListing = fn (): Builder => $this->leadSearch
            ->apply($this->leadBase($salesIds, $scope), $filters['q'] ?? null)
            ->with($leadWith)
            ->latest('lead_date')->latest('id');
        $attentionLeads = $this->leadAttention->contactStaleLeads(clone $this->leadBase($salesIds, $scope));
        $allLeadCount = (clone $this->leadBase($salesIds, $scope))->count();
        if ($leadChip === 'unowned') {
            $leadsCollection = new LengthAwarePaginator([], 0, 20, 1, ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'lead_page']);
        } elseif ($leadChip === 'attention') {
            $attentionListing = collect($this->projection->projectCollection(
                $actor,
                'lead',
                $this->leadAttention->contactStaleLeads(
                    $this->leadSearch->apply($this->leadBase($salesIds, $scope), $filters['q'] ?? null)
                        ->with($leadWith)
                        ->latest('lead_date')->latest('id'),
                ),
                'sales_user_id',
            ));
            $page = Paginator::resolveCurrentPage('lead_page');
            $leadsCollection = new LengthAwarePaginator(
                $attentionListing->forPage($page, 20)->values(),
                $attentionListing->count(),
                20,
                $page,
                ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'lead_page'],
            );
            $leadsCollection->withQueryString();
        } else {
            $leadsCollection = $leadListing()->paginate(20, ['*'], 'lead_page')->withQueryString();
            $leadsCollection->setCollection($this->projection->projectCollection($actor, 'lead', $leadsCollection->getCollection(), 'sales_user_id'));
        }
        $staleDays = $this->leadAttention->staleDays();
        $actionableLeads = $this->leadAttention->attentionQueryFor($this->leadBase($salesIds, $scope))
            ->with([
                'branch:id,name',
                'project:id,project_name',
                'sales:id,name',
            ])
            ->latest('lead_date')->get();
        $failedSyncLeads = $this->leadAttention->decorate($this->leadBase($salesIds, $scope))
            ->where('sync_status', 'sync_failed')
            ->with([
                'branch:id,name',
                'project:id,project_name',
                'sales:id,name',
            ])
            ->latest('lead_date')->get();
        $actionableLeads = $this->projection->projectCollection($actor, 'lead', $actionableLeads, 'sales_user_id');
        $failedSyncLeads = $this->projection->projectCollection($actor, 'lead', $failedSyncLeads, 'sales_user_id');
        $agendasCollection = $paginate
            ? $agendas->paginate(15, ['*'], 'agenda_page')->withQueryString()
            : $agendas->get();
        $agendasCollection = $paginate
            ? tap($agendasCollection, fn ($collection) => $collection->setCollection($this->projection->projectCollection($actor, 'agenda', $collection->getCollection(), 'owner_user_id')))
            : $this->projection->projectCollection($actor, 'agenda', $agendasCollection, 'owner_user_id');

        $result = [
            'period' => $period,
            'filters' => [
                'focus' => $filters['focus'] ?? null,
                'q' => $filters['q'] ?? null,
                'period' => $period['key'],
                'date_from' => $period['from']->toDateString(),
                'date_to' => $period['to']->toDateString(),
                'sales_id' => $salesId,
            ],
            'salesUsers' => $filterSalesUsers,
            'actionableLeads' => $actionableLeads,
            'attentionCount' => $attentionLeads->count(),
            'allLeadCount' => $allLeadCount,
            'leadChip' => $leadChip,
            'failedSyncLeads' => $failedSyncLeads,
            'staleDays' => $staleDays,
            'selectedSalesUsers' => $salesUsers,
            'kpi' => [
                'lead_new' => $salesRows->sum('lead_new'),
                'face_to_face' => $salesRows->sum('face_to_face'),
                'site_visit' => $salesRows->sum('site_visit'),
                'utj' => $salesRows->sum('utj'),
            ],
            'salesRows' => $salesRows,
            'leads' => $leadsCollection,
            'agendas' => $agendasCollection,
        ];
        if (! $paginate) {
            $result['exportData'] = $this->projection->projectCollection(
                $actor,
                'lead',
                $leadChip === 'unowned' ? collect() : $leadListing()->reorder('lead_date')->orderBy('id')->get(),
                'sales_user_id',
            );
        }

        return $result;
    }

    private function period(array $filters): array
    {
        $timezone = config('app.timezone');
        $today = now($timezone)->toImmutable();
        $key = in_array($filters['period'] ?? 'week', ['today', 'week', 'last_week', 'month', 'custom'], true)
            ? ($filters['period'] ?? 'week')
            : 'week';
        [$from, $to] = match ($key) {
            'today' => [$today->startOfDay(), $today->endOfDay()],
            'last_week' => [$today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()],
            'month' => [$today->startOfMonth(), $today->endOfMonth()],
            'custom' => [
                CarbonImmutable::parse($filters['date_from'] ?? $today, $timezone)->startOfDay(),
                CarbonImmutable::parse($filters['date_to'] ?? $today, $timezone)->endOfDay(),
            ],
            default => [$today->startOfWeek(), $today->endOfWeek()],
        };
        abort_if($from->gt($to), 422);

        return compact('key', 'from', 'to');
    }

    private function scope(User $actor, string $grantModule = 'sales_leads'): array
    {
        $branchIds = array_values(array_intersect(
            $this->organizationScope->branchIds($actor, 'sales_pocketbook', 'view', $grantModule),
            $this->workspaceAccess->accessibleBranchIds($actor),
        ));
        $salesIds = collect($this->salesTeamScope->for($actor)['sales']->pluck('id')->all());
        $salesIds = $salesIds->merge($this->organizationScope->specialGrantUserIds($actor, $grantModule))->unique()->values();
        $today = today()->toDateString();

        $grantedUserIds = $this->organizationScope->specialGrantUserIds($actor, $grantModule);
        $grantedBranchIds = User::query()->whereIn('id', $grantedUserIds)->pluck('branch_id')->map(fn ($id): int => (int) $id)->all();
        $workspaceProjectIds = $this->workspaceAccess->accessibleProjectIds($actor);
        $grantedProjectIds = $grantedUserIds === [] ? [] : DB::table('project_user')
            ->whereIn('user_id', $grantedUserIds)->where('is_active', true)->whereIn('project_id', $workspaceProjectIds)
            ->pluck('project_id')->map(fn ($id): int => (int) $id)->all();

        return [
            'branch_ids' => array_values(array_unique([...$branchIds, ...$grantedBranchIds])),
            'project_ids' => LeadMaster::query()
                ->whereIn('branch_id', array_values(array_unique([...$branchIds, ...$grantedBranchIds])))
                ->whereIn('id', [...$workspaceProjectIds, ...$grantedProjectIds])
                ->where('is_active', true)
                ->whereHas('assignedUsers', fn ($query) => $query
                    ->whereIn('users.id', $salesIds)
                    ->where('project_user.is_active', true)
                    ->where(fn ($query) => $query->whereNull('project_user.assignment_start_date')->orWhereDate('project_user.assignment_start_date', '<=', $today))
                    ->where(fn ($query) => $query->whereNull('project_user.assignment_end_date')->orWhereDate('project_user.assignment_end_date', '>=', $today)))
                ->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    private function salesUsers(User $actor, array $scope, string $grantModule = 'sales_leads')
    {
        $today = today()->toDateString();
        $assignment = fn ($query) => $query
            ->whereIn('lead_master.id', $scope['project_ids'])
            ->where('lead_master.is_active', true)
            ->where('project_user.is_active', true)
            ->where(fn ($query) => $query->whereNull('project_user.assignment_start_date')->orWhereDate('project_user.assignment_start_date', '<=', $today))
            ->where(fn ($query) => $query->whereNull('project_user.assignment_end_date')->orWhereDate('project_user.assignment_end_date', '>=', $today));
        $teamSalesIds = $this->salesTeamScope->displayedFor($actor, $scope['branch_ids'], $scope['project_ids'])['sales']->pluck('id')
            ->merge($this->organizationScope->specialGrantUserIds($actor, $grantModule))
            ->unique();

        $sales = User::query()
            ->whereIn('users.id', $teamSalesIds)
            ->with([
                'branch:id,name',
                'assignedProjects' => fn ($query) => $assignment($query)->with('branch:id,name')->orderByDesc('project_user.is_primary')->orderBy('lead_master.project_name'),
            ])->orderBy('name')->get(['users.id', 'users.name', 'users.branch_id']);

        $sales->each(function (User $user) {
            $primary = $user->assignedProjects->where('pivot.is_primary', true);
            $project = $primary->count() === 1 ? $primary->first() : ($user->assignedProjects->count() === 1 ? $user->assignedProjects->first() : null);
            $user->setAttribute('resolved_project_name', $project?->project_name);
        });

        return $sales;
    }

    private function leadBase(array $salesIds, array $scope): Builder
    {
        return SalesLead::query()->activeForLeadViews()
            ->whereIn('sales_user_id', $salesIds)
            ->whereIn('branch_id', $scope['branch_ids'])
            ->whereIn('project_id', $scope['project_ids']);
    }

    private function statusCounts(array $salesIds, array $scope, array $period)
    {
        $v3Branches = collect($scope['branch_ids'])
            ->filter(fn (int $branchId): bool => FeatureFlag::enabledForBranch('lead_stages_v3', $branchId))
            ->all();
        $firstEvents = SalesLeadStatusHistory::query()
            ->selectRaw('sales_lead_id, status, MIN(changed_at) AS first_changed_at')
            ->whereIn('status', [
                SalesLeadStatus::FaceToFace->value,
                SalesLeadStatus::SiteVisit->value,
                SalesLeadStatus::Utj->value,
            ])
            ->groupBy('sales_lead_id', 'status');
        $legacy = $this->leadBase($salesIds, $scope)
            ->when($v3Branches, fn (Builder $query) => $query->whereNotIn('branch_id', $v3Branches))
            ->joinSub($firstEvents, 'first_events', fn ($join) => $join->on('first_events.sales_lead_id', '=', 'sales_leads.id'))
            ->whereDate('first_events.first_changed_at', '>=', $period['from']->toDateString())
            ->whereDate('first_events.first_changed_at', '<=', $period['to']->toDateString())
            ->selectRaw('sales_leads.sales_user_id, first_events.status, COUNT(DISTINCT sales_leads.id) AS total')
            ->groupBy('sales_leads.sales_user_id', 'first_events.status')->get();
        if (! $v3Branches) {
            return $legacy->groupBy('sales_user_id');
        }

        $canonicalLeads = SalesLead::query()
            ->whereIn('sales_user_id', $salesIds)
            ->whereIn('branch_id', $v3Branches)
            ->whereIn('project_id', $scope['project_ids'])
            ->get(['id', 'sales_user_id'])
            ->keyBy('id');
        $canonical = SalesLeadStageHistory::query()
            ->whereIn('sales_lead_id', $canonicalLeads->keys())
            ->whereIn('to_stage', ['tatap_muka', 'survey', 'utj'])
            ->orderBy('changed_at')->orderBy('id')->get()
            ->groupBy(fn (SalesLeadStageHistory $history): string => $history->sales_lead_id.'|'.$history->to_stage)
            ->map(fn ($histories) => $histories->first())
            ->filter(fn (SalesLeadStageHistory $history): bool => $history->changed_at->betweenIncluded($period['from'], $period['to']))
            ->groupBy(fn (SalesLeadStageHistory $history): int => (int) $canonicalLeads->get($history->sales_lead_id)->sales_user_id)
            ->map(function ($histories) {
                return $histories->groupBy('to_stage')->map(function ($rows, string $stage) {
                    return (object) ['status' => ['tatap_muka' => SalesLeadStatus::FaceToFace->value, 'survey' => SalesLeadStatus::SiteVisit->value, 'utj' => SalesLeadStatus::Utj->value][$stage], 'total' => $rows->count()];
                })->values();
            });

        return $legacy->groupBy('sales_user_id')->union($canonical)->map(function ($rows, $userId) use ($canonical) {
            return collect($rows)->concat($canonical->get((int) $userId, collect()));
        });
    }

    private function agendaBase(array $salesIds, array $scope, array $period): Builder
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
}
