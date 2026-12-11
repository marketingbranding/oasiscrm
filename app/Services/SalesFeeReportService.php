<?php

namespace App\Services;

use App\Enums\SalesLeadStatus;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SalesFeeReportService
{
    public function __construct(
        private readonly OrganizationScopeService $scope,
        private readonly WorkspaceAccessService $workspace,
    ) {}

    public function summary(User $actor, array $filters): array
    {
        $access = $this->access($actor, $filters);
        $this->authorizeFilters($filters, $access);
        $assignments = $this->assignmentQuery($access, $filters)->get();
        $salesIds = $assignments->pluck('user_id')->unique()->all();
        $projectIds = $assignments->pluck('project_id')->unique()->all();
        $agendas = $this->agendaAggregate($access['branchId'], $salesIds, $projectIds, $filters)->keyBy(fn ($row) => $row->owner_user_id.'-'.$row->sales_project_id);
        $leads = $this->leadAggregate($access['branchId'], $salesIds, $projectIds, $filters)->keyBy(fn ($row) => $row->sales_user_id.'-'.$row->project_id);
        $salesUsersById = User::query()->whereIn('id', $salesIds)->get()->keyBy('id');
        $projectsById = LeadMaster::query()->whereIn('id', $projectIds)->get()->keyBy('id');
        $coordinatorsById = User::query()->whereIn('id', $assignments->pluck('coordinator_id')->filter()->unique())->get()->keyBy('id');

        $rows = $assignments->map(function ($row) use ($agendas, $leads, $salesUsersById, $projectsById, $coordinatorsById) {
            $key = $row->user_id.'-'.$row->project_id;

            return (object) [
                'user_id' => $row->user_id,
                'sales_name' => $salesUsersById->get($row->user_id)?->name,
                'project_id' => $row->project_id,
                'project_name' => $projectsById->get($row->project_id)?->project_name,
                'coordinator_id' => $row->coordinator_id,
                'coordinator_name' => $coordinatorsById->get($row->coordinator_id)?->name,
                'agenda_total' => (int) ($agendas->get($key)->agenda_total ?? 0),
                'agenda_done' => (int) ($agendas->get($key)->agenda_done ?? 0),
                'lead_total' => (int) ($leads->get($key)->lead_total ?? 0),
            ];
        });

        return [
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'projectId' => $filters['project_id'] ?? null,
            'coordinatorId' => $filters['coordinator_id'] ?? null,
            'salesUserId' => $filters['sales_user_id'] ?? null,
            'branchId' => $access['branchId'],
            'branch' => Branch::query()->findOrFail($access['branchId']),
            'branches' => Branch::query()->whereIn('id', $access['branchIds'])->orderBy('name')->get(),
            'rows' => $rows,
            'projects' => LeadMaster::query()->whereIn('id', $access['projectIds'])->orderBy('project_name')->get(),
            'coordinators' => User::query()->whereIn('id', $access['coordinatorIds'])->orderBy('name')->get(),
            'salesUsers' => User::query()->whereIn('id', $access['salesIds'])->orderBy('name')->get(),
        ];
    }

    public function detail(User $actor, User $salesUser, LeadMaster $project, array $filters): array
    {
        $access = $this->access($actor, $filters);
        $this->authorizeFilters($filters, $access);
        abort_unless(in_array((int) $salesUser->id, $access['salesIds'], true) && in_array((int) $project->id, $access['projectIds'], true), 403);
        $assignment = $this->assignmentQuery($access, [])->where('project_user.user_id', $salesUser->id)->where('project_user.project_id', $project->id)->first();
        abort_unless($assignment, 403);
        $dateToExclusive = $this->dateToExclusive($filters);

        $agendas = ContentItem::query()
            ->where('branch_id', $access['branchId'])
            ->where('item_type', 'agenda')->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $salesUser->id)->where('sales_project_id', $project->id)
            ->where('scheduled_date', '>=', $filters['date_from'])
            ->where('scheduled_date', '<', $dateToExclusive)
            ->orderBy('scheduled_date')->orderBy('id')->get();
        $leads = SalesLead::query()->activeForLeadViews()->with('project')
            ->where('branch_id', $access['branchId'])
            ->where('sales_user_id', $salesUser->id)->where('project_id', $project->id)
            ->where('lead_date', '>=', $filters['date_from'])
            ->where('lead_date', '<', $dateToExclusive)
            ->orderBy('lead_date')->orderBy('id')->get();
        $stageV3Enabled = FeatureFlag::enabledForBranch('lead_stages_v3', $access['branchId']);
        $lifecycleLeads = SalesLead::query()->activeForLeadViews()
            ->with([
                'stageHistories' => fn ($query) => $query
                    ->whereIn('to_stage', ['tatap_muka', 'survey', 'utj'])
                    ->orderBy('changed_at')
                    ->orderBy('id'),
                'statusHistories' => fn ($query) => $query
                    ->whereIn('status', [SalesLeadStatus::FaceToFace->value, SalesLeadStatus::SiteVisit->value, SalesLeadStatus::Utj->value])
                    ->orderBy('changed_at')
                    ->orderBy('id'),
            ])
            ->where('branch_id', $access['branchId'])
            ->where('sales_user_id', $salesUser->id)
            ->where('project_id', $project->id)
            ->get();
        $lifecycle = collect([
            'face_to_face' => ['stage' => 'tatap_muka', 'legacy_status' => SalesLeadStatus::FaceToFace->value, 'legacy_column' => 'met_at'],
            'site_visit' => ['stage' => 'survey', 'legacy_status' => SalesLeadStatus::SiteVisit->value, 'legacy_column' => 'surveyed_at'],
            'utj' => ['stage' => 'utj', 'legacy_status' => SalesLeadStatus::Utj->value, 'legacy_column' => 'utj_at'],
        ])->mapWithKeys(function (array $definition, string $metric) use ($lifecycleLeads, $filters): array {
            $from = CarbonImmutable::parse($filters['date_from'])->startOfDay();
            $to = CarbonImmutable::parse($filters['date_to'])->endOfDay();
            $total = $lifecycleLeads->filter(function (SalesLead $lead) use ($definition, $from, $to): bool {
                $stageTimestamp = $lead->stageHistories
                    ->where('to_stage', $definition['stage'])
                    ->filter(fn ($history): bool => $history->changed_at?->betweenIncluded($from, $to) ?? false)
                    ->sortBy(fn ($history) => $history->changed_at)
                    ->first()?->changed_at;
                $legacyTimestamp = $lead->statusHistories
                    ->where('status', $definition['legacy_status'])
                    ->filter(fn ($history): bool => $history->changed_at?->betweenIncluded($from, $to) ?? false)
                    ->sortBy(fn ($history) => $history->changed_at)
                    ->first()?->changed_at;
                $legacyColumnTimestamp = $lead->{$definition['legacy_column']};

                return ($stageTimestamp !== null && $stageTimestamp->betweenIncluded($from, $to))
                    || $legacyTimestamp !== null
                    || ($legacyColumnTimestamp !== null && $legacyColumnTimestamp->betweenIncluded($from, $to));
            })->count();

            return [$metric => $total];
        });

        $agendas = $agendas->reject(fn (ContentItem $agenda): bool => $agenda->status === 'cancelled')->values();

        return [
            'stageV3Enabled' => FeatureFlag::enabledForBranch('lead_stages_v3', $access['branchId']),
            'sales' => $salesUser,
            'coordinator' => $assignment->coordinator_id ? User::query()->find($assignment->coordinator_id) : null,
            'branch' => Branch::query()->findOrFail($access['branchId']),
            'project' => $project,
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'metrics' => [
                'total_agenda' => $agendas->count(),
                'agenda_done' => $agendas->where('status', 'done')->count(),
                'total_lead' => $leads->count(),
                'face_to_face' => (int) ($lifecycle[SalesLeadStatus::FaceToFace->value] ?? 0),
                'site_visit' => (int) ($lifecycle[SalesLeadStatus::SiteVisit->value] ?? 0),
                'utj' => (int) ($lifecycle[SalesLeadStatus::Utj->value] ?? 0),
            ],
            'agendaStatusLabels' => [
                'planned' => 'Direncanakan',
                'confirmed' => 'Dikonfirmasi',
                'done' => 'Selesai',
                'cancelled' => 'Dibatalkan',
                'rescheduled' => 'Dijadwalkan Ulang',
            ],
            'agendas' => $agendas,
            'leads' => $leads,
        ];
    }

    private function access(User $actor, array $filters): array
    {
        abort_unless($actor->isAdminCabang() || $actor->isSuperadmin(), 403);
        $branchIds = array_values(array_intersect(
            $this->scope->branchIds($actor, 'sales_pocketbook', 'export'),
            $this->workspace->accessibleBranchIds($actor),
        ));
        $defaultBranchId = Branch::query()
            ->whereIn('id', $branchIds)
            ->whereHas('primaryUsers', fn ($query) => $query->where('is_active', true)->whereHas('role', fn ($role) => $role->where('slug', 'sales')->where('is_active', true)))
            ->orderBy('name')
            ->value('id');
        $branchId = $actor->isSuperadmin()
            ? (int) ($filters['branch_id'] ?? $defaultBranchId ?? $branchIds[0] ?? 0)
            : (int) ($actor->branch_id ?: 0);
        abort_if(! $actor->isSuperadmin() && isset($filters['branch_id']) && (int) $filters['branch_id'] !== $branchId, 403);
        abort_unless(in_array($branchId, $branchIds, true), 403);
        $projectIds = LeadMaster::query()->where('branch_id', $branchId)->where('is_active', true)
            ->whereIn('id', array_intersect(
                $this->scope->projectIds($actor, 'sales_pocketbook', 'export'),
                $this->workspace->accessibleProjectIds($actor),
            ))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $visibleUserIds = $this->scope->visibleUserIds($actor, 'sales_pocketbook', 'export', 'sales_leads');
        $salesIds = User::query()->where('branch_id', $branchId)->where('is_active', true)->whereIn('id', $visibleUserIds)
            ->whereHas('role', fn ($query) => $query->where('slug', 'sales')->where('is_active', true))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $coordinatorIds = User::query()->where('branch_id', $branchId)->where('is_active', true)
            ->whereHas('role', fn ($query) => $query->where('slug', 'sales_coordinator')->where('is_active', true))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return compact('branchId', 'branchIds', 'projectIds', 'salesIds', 'coordinatorIds');
    }

    private function authorizeFilters(array $filters, array $access): void
    {
        foreach (['project_id' => 'projectIds', 'sales_user_id' => 'salesIds', 'coordinator_id' => 'coordinatorIds'] as $filter => $scope) {
            abort_if(isset($filters[$filter]) && ! in_array((int) $filters[$filter], $access[$scope], true), 403);
        }
    }

    private function assignmentQuery(array $access, array $filters): Builder
    {
        $today = today()->toDateString();
        $coordinators = DB::table('sales_coordinator_sales')
            ->join('users as coordinators', 'coordinators.id', '=', 'sales_coordinator_sales.coordinator_user_id')
            ->join('roles as coordinator_roles', 'coordinator_roles.id', '=', 'coordinators.role_id')
            ->where('sales_coordinator_sales.is_active', true)->where('coordinators.is_active', true)
            ->whereIn('coordinators.id', $access['coordinatorIds'])
            ->where('coordinator_roles.slug', 'sales_coordinator')->where('coordinator_roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $today))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $today))
            ->select('sales_user_id', DB::raw('MIN(coordinators.id) as coordinator_id'), DB::raw('MIN(coordinators.name) as coordinator_name'))
            ->groupBy('sales_user_id');

        return DB::table('project_user')->join('users', 'users.id', '=', 'project_user.user_id')
            ->join('lead_master', 'lead_master.id', '=', 'project_user.project_id')
            ->leftJoinSub($coordinators, 'current_coordinators', fn ($join) => $join->on('current_coordinators.sales_user_id', '=', 'users.id'))
            ->whereIn('users.id', $access['salesIds'])->whereIn('lead_master.id', $access['projectIds'])
            ->where('project_user.is_active', true)->where('users.is_active', true)->where('lead_master.is_active', true)
            ->where(fn ($query) => $query->whereNull('assignment_start_date')->orWhereDate('assignment_start_date', '<=', $today))
            ->where(fn ($query) => $query->whereNull('assignment_end_date')->orWhereDate('assignment_end_date', '>=', $today))
            ->when($filters['project_id'] ?? null, fn ($query, $id) => $query->where('lead_master.id', $id))
            ->when($filters['sales_user_id'] ?? null, fn ($query, $id) => $query->where('users.id', $id))
            ->when($filters['coordinator_id'] ?? null, fn ($query, $id) => $query->where('current_coordinators.coordinator_id', $id))
            ->select('users.id as user_id', 'users.name as sales_name', 'lead_master.id as project_id', 'lead_master.project_name', 'current_coordinators.coordinator_id', 'current_coordinators.coordinator_name')
            ->distinct()->orderBy('users.name')->orderBy('lead_master.project_name');
    }

    private function agendaAggregate(int $branchId, array $salesIds, array $projectIds, array $filters)
    {
        $dateToExclusive = $this->dateToExclusive($filters);

        return ContentItem::query()->where('branch_id', $branchId)
            ->where('item_type', 'agenda')->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)->whereIn('sales_project_id', $projectIds)
            ->where('scheduled_date', '>=', $filters['date_from'])
            ->where('scheduled_date', '<', $dateToExclusive)
            ->where('status', '<>', 'cancelled')
            ->select('owner_user_id', 'sales_project_id', DB::raw('COUNT(*) as agenda_total'), DB::raw("SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) as agenda_done"))
            ->groupBy('owner_user_id', 'sales_project_id')->get();
    }

    private function leadAggregate(int $branchId, array $salesIds, array $projectIds, array $filters)
    {
        $dateToExclusive = $this->dateToExclusive($filters);

        return SalesLead::query()->activeForLeadViews()->where('branch_id', $branchId)
            ->whereIn('sales_user_id', $salesIds)->whereIn('project_id', $projectIds)
            ->where('lead_date', '>=', $filters['date_from'])
            ->where('lead_date', '<', $dateToExclusive)
            ->select('sales_user_id', 'project_id', DB::raw('COUNT(*) as lead_total'))
            ->groupBy('sales_user_id', 'project_id')->get();
    }

    private function dateToExclusive(array $filters): string
    {
        return CarbonImmutable::parse($filters['date_to'])->addDay()->toDateString();
    }
}
