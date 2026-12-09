<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Models\SalesLeadStageHistory;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesWeeklyMetricsService
{
    public const METRIC_COLUMNS = [
        'lead_new' => 'lead_date',
        'contacted' => 'contacted_at',
        'met' => 'met_at',
        'surveyed' => 'surveyed_at',
        'utj' => 'utj_at',
        'documents_completed' => 'documents_completed_at',
        'akad' => 'akad_at',
    ];

    public function __construct(
        private readonly OrganizationScopeService $organizationScope,
        private readonly LeadAttentionService $leadAttention,
    ) {}

    public function period(?string $week = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $timezone = config('app.timezone');
        if ($dateFrom && $dateTo) {
            $start = CarbonImmutable::parse($dateFrom, $timezone)->startOfDay();
            $end = CarbonImmutable::parse($dateTo, $timezone)->endOfDay();
        } else {
            $date = CarbonImmutable::parse($week ?: 'today', $timezone);
            $start = $date->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
            $end = $date->endOfWeek(CarbonImmutable::SUNDAY)->endOfDay();
        }

        return compact('start', 'end');
    }

    public function metrics(User $viewer, array $period, array $filters = [], ?array $canonicalScope = null): array
    {
        $leadQuery = $canonicalScope
            ? $this->canonicalLeadQuery($canonicalScope, $filters)
            : $this->leadQuery($viewer, $filters);
        $metrics = [];
        $v3LeadIds = $this->v3LeadIds($leadQuery, $period);
        foreach (self::METRIC_COLUMNS as $metric => $column) {
            $metrics[$metric] = $column === 'lead_date'
                ? (clone $leadQuery)->whereDate($column, '>=', $period['start']->toDateString())
                    ->whereDate($column, '<=', $period['end']->toDateString())->count()
                : (array_key_exists($metric, $v3LeadIds ?? [])
                    ? (clone $leadQuery)->whereKey($v3LeadIds[$metric])->count()
                    : (clone $leadQuery)->whereBetween($column, [$period['start'], $period['end']])->count());
        }

        $agendaQuery = $canonicalScope
            ? $this->canonicalAgendaQuery($canonicalScope, $filters)
            : $this->agendaQuery($viewer, $filters);
        $agendaQuery->where('status', '<>', 'cancelled');
        $metrics['agenda_completed'] = (clone $agendaQuery)
            ->where('status', 'done')
            ->whereBetween('completed_at', [$period['start'], $period['end']])
            ->count();
        $metrics['conversions'] = [
            'lead_contacted' => $this->conversion($metrics['contacted'], $metrics['lead_new']),
            'contacted_met' => $this->conversion($metrics['met'], $metrics['contacted']),
            'met_survey' => $this->conversion($metrics['surveyed'], $metrics['met']),
            'survey_utj' => $this->conversion($metrics['utj'], $metrics['surveyed']),
            'utj_documents' => $this->conversion($metrics['documents_completed'], $metrics['utj']),
            'documents_akad' => $this->conversion($metrics['akad'], $metrics['documents_completed']),
        ];

        $leadInput = (clone $leadQuery)->max(DB::raw('COALESCE(current_status_changed_at, lead_date)'));
        $agendaInput = (clone $agendaQuery)->max(DB::raw('COALESCE(completed_at, scheduled_date)'));
        $lastInput = collect([$leadInput, $agendaInput])->filter()->max();
        $metrics['last_input'] = $lastInput ? CarbonImmutable::parse($lastInput, config('app.timezone')) : null;

        return $metrics;
    }

    public function metricQuery(Builder $leadQuery, string $metric, array $period): Builder
    {
        if ($metric === 'lead_new') {
            return $leadQuery
                ->whereDate('lead_date', '>=', $period['start']->toDateString())
                ->whereDate('lead_date', '<=', $period['end']->toDateString());
        }

        $ids = $this->v3LeadIds($leadQuery, $period);
        if ($ids === null) {
            return $leadQuery->whereBetween(self::METRIC_COLUMNS[$metric], [$period['start'], $period['end']]);
        }

        return $leadQuery->whereKey($ids[$metric] ?? []);
    }

    /** @return array<string, list<int>>|null */
    private function v3LeadIds(Builder $leadQuery, array $period): ?array
    {
        $leads = (clone $leadQuery)->get(['id', 'branch_id']);
        if ($leads->isEmpty() || ! $leads->contains(fn (SalesLead $lead): bool => FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id))) {
            return null;
        }

        $v3Ids = $leads->filter(fn (SalesLead $lead): bool => FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id))->pluck('id');
        $stageMetrics = [
            'contacted' => 'dihubungi',
            'met' => 'tatap_muka',
            'surveyed' => 'survey',
            'utj' => 'utj',
        ];
        $legacyColumns = [
            'contacted' => 'contacted_at',
            'met' => 'met_at',
            'surveyed' => 'surveyed_at',
            'utj' => 'utj_at',
        ];
        $ids = [];
        foreach ($stageMetrics as $metric => $stage) {
            $ids[$metric] = SalesLeadStageHistory::query()
                ->whereIn('sales_lead_id', $v3Ids)
                ->where('to_stage', $stage)
                ->whereBetween('changed_at', [$period['start'], $period['end']])
                ->whereRaw('changed_at = (SELECT MIN(first_history.changed_at) FROM sales_lead_stage_histories AS first_history WHERE first_history.sales_lead_id = sales_lead_stage_histories.sales_lead_id AND first_history.to_stage = ?)', [$stage])
                ->pluck('sales_lead_id')->all();
            $ids[$metric] = array_merge($ids[$metric], (clone $leadQuery)
                ->whereNotIn('id', $ids[$metric])
                ->whereBetween($legacyColumns[$metric], [$period['start'], $period['end']])
                ->whereNotExists(fn ($query) => $query->from('sales_lead_stage_histories')
                    ->whereColumn('sales_lead_stage_histories.sales_lead_id', 'sales_leads.id')
                    ->where('sales_lead_stage_histories.to_stage', $stage))
                ->pluck('id')->all());
        }
        foreach (['documents_completed', 'akad'] as $metric) {
            $ids[$metric] = (clone $leadQuery)
                ->whereNotIn('id', $v3Ids)
                ->whereBetween(self::METRIC_COLUMNS[$metric], [$period['start'], $period['end']])
                ->pluck('id')->all();
        }

        return $ids;
    }

    public function monitoringRows(User $viewer, array $period, Collection $salesUsers, Collection $projects, array $filters = []): Collection
    {
        $projectsById = $projects->keyBy('id');
        $rows = collect();

        foreach ($salesUsers as $sales) {
            if (! empty($filters['sales_user_id']) && (int) $sales->id !== (int) $filters['sales_user_id']) {
                continue;
            }

            foreach ($sales->assignedProjects as $project) {
                if (! $projectsById->has($project->id)
                    || (! empty($filters['branch_id']) && (int) $project->branch_id !== (int) $filters['branch_id'])
                    || (! empty($filters['project_id']) && (int) $project->id !== (int) $filters['project_id'])) {
                    continue;
                }

                $scope = ['branch_id' => $project->branch_id, 'project_id' => $project->id, 'sales_user_id' => $sales->id];
                $rows->push(array_merge([
                    'sales' => $sales,
                    'branch' => $project->branch,
                    'project' => $project,
                    'scope' => $scope,
                ], $this->metrics($viewer, $period, $scope)));
            }
        }

        return $rows;
    }

    public function reminders(User $sales, array $filters = []): array
    {
        $today = CarbonImmutable::now(config('app.timezone'));
        $agendas = $this->agendaQuery($sales, $filters);
        $leads = $this->leadQuery($sales, $filters);

        $duplicateGroups = (clone $leads)->whereNotNull('normalized_phone')
            ->select('normalized_phone')->groupBy('normalized_phone')->havingRaw('COUNT(*) > 1')->get()->count();

        return [
            'no_agenda_today' => ! (clone $agendas)->whereDate('scheduled_date', $today->toDateString())
                ->whereNotIn('status', ['cancelled', 'rescheduled'])->exists(),
            'done_without_result' => (clone $agendas)->where('status', 'done')
                ->where(fn (Builder $query) => $query->whereNull('activity_result')->orWhere('activity_result', ''))->count(),
            'never_contacted' => (clone $leads)->whereNull('contacted_at')->count(),
            'stale_progress' => $this->leadAttention->whereNeedsAttention((clone $leads)->whereNull('akad_at'), $today)->count(),
            'duplicate_phone_groups' => $duplicateGroups,
        ];
    }

    public function leadQuery(User $viewer, array $filters = [], bool $includeGugur = false): Builder
    {
        return $this->leadAttention->decorate(SalesLead::query()->visibleTo($viewer)->when(! $includeGugur, fn (Builder $query) => $query->activeForLeadViews()))
            ->when(! empty($filters['branch_id']), fn (Builder $query) => $query->where('branch_id', $filters['branch_id']))
            ->when(! empty($filters['project_id']), fn (Builder $query) => $query->where('project_id', $filters['project_id']))
            ->when(! empty($filters['sales_user_id']), fn (Builder $query) => $query->where('sales_user_id', $filters['sales_user_id']));
    }

    public function canonicalLeadQuery(array $scope, array $filters = [], bool $includeGugur = false): Builder
    {
        return $this->leadAttention->decorate(SalesLead::query()->when(! $includeGugur, fn (Builder $query) => $query->activeForLeadViews()))
            ->whereIn('sales_user_id', $scope['owner_ids'])
            ->whereIn('branch_id', $scope['branch_ids'])
            ->whereIn('project_id', $scope['project_ids'])
            ->when(! empty($filters['branch_id']), fn (Builder $query) => $query->where('branch_id', $filters['branch_id']))
            ->when(! empty($filters['project_id']), fn (Builder $query) => $query->where('project_id', $filters['project_id']))
            ->when(! empty($filters['sales_user_id']), fn (Builder $query) => $query->where('sales_user_id', $filters['sales_user_id']));
    }

    public function canonicalAgendaQuery(array $scope, array $filters = []): Builder
    {
        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $scope['owner_ids'])
            ->whereIn('branch_id', $scope['branch_ids'])
            ->whereIn('sales_project_id', $scope['project_ids'])
            ->when(! empty($filters['branch_id']), fn (Builder $query) => $query->where('branch_id', $filters['branch_id']))
            ->when(! empty($filters['project_id']), fn (Builder $query) => $query->where('sales_project_id', $filters['project_id']))
            ->when(! empty($filters['sales_user_id']), fn (Builder $query) => $query->where('owner_user_id', $filters['sales_user_id']));
    }

    public function agendaQuery(User $viewer, array $filters = []): Builder
    {
        $projectIds = $this->organizationScope->projectIds($viewer, 'sales_pocketbook');
        $projectNames = LeadMaster::query()->whereIn('id', $projectIds)->pluck('project_name')->all();

        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('branch_id', $this->organizationScope->branchIds($viewer, 'sales_pocketbook'))
            ->where(fn (Builder $query) => $query->whereIn('sales_project_id', $projectIds)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('sales_project_id')->whereIn('project_name', $projectNames)))
            ->whereIn('owner_user_id', $this->organizationScope->visibleUserIds($viewer, 'sales_pocketbook', 'view', 'sales_leads'))
            ->when(! empty($filters['branch_id']), fn (Builder $query) => $query->where('branch_id', $filters['branch_id']))
            ->when(! empty($filters['project_id']), fn (Builder $query) => $query->where('sales_project_id', $filters['project_id']))
            ->when(! empty($filters['sales_user_id']), fn (Builder $query) => $query->where('owner_user_id', $filters['sales_user_id']));
    }

    private function conversion(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round($numerator / $denominator * 100, 1);
    }
}
