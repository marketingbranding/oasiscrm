<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\LeadMaster;
use App\Models\User;
use App\Services\BranchManagerSalesPocketbookService;
use App\Services\CoordinatorActionContextService;
use App\Services\FallbackCoordinatorService;
use App\Services\SupervisorSalesMonitoringService;
use App\Services\TeamDayMonitoringPresenter;
use App\Services\TeamDayStatusCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class BranchManagerSalesPocketbookController extends Controller
{
    public function __construct(
        private readonly SupervisorSalesMonitoringService $monitoring,
        private readonly BranchManagerSalesPocketbookService $summary,
        private readonly FallbackCoordinatorService $fallback,
        private readonly CoordinatorActionContextService $actionContext,
    ) {}

    public function index(Request $request): View|Response
    {
        $user = $request->user();
        abort_unless($user->hasPrimaryRole('branch_manager'), 403);
        abort_unless($user->hasScopedPermission('sales_pocketbook'), 403);

        $filters = $request->validate([
            'tab' => ['nullable', 'in:summary,today,report'],
            'view' => ['nullable', 'in:harian,kinerja'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'period' => ['nullable', 'in:today,week,last_week,month,custom'],
            'date_from' => ['nullable', 'required_if:period,custom', 'date'],
            'date_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:date_from'],
            'monitor_date' => ['nullable', 'date_format:Y-m-d'],
            'detail_sales_id' => ['nullable', 'integer', 'min:1'],
            'detail_tab' => ['nullable', 'in:ringkasan,lead'],
            'lead_stage' => ['nullable', 'in:semua,tanpa_kabar,lead_baru,dihubungi,tatap_muka,survey,utj'],
            'lead_q' => ['nullable', 'string', 'max:100'],
            'picker' => ['nullable', 'boolean'],
        ]);

        $requestedTab = $filters['tab'] ?? match ($filters['view'] ?? null) {
            'kinerja' => 'report',
            'harian' => 'today',
            default => null,
        };
        $tab = in_array($requestedTab, ['summary', 'today', 'report'], true) ? $requestedTab : 'summary';
        $isPanelRequest = $request->header('X-Spv-Panel') === '1' && filled($filters['detail_sales_id'] ?? null);
        if ($isPanelRequest && $tab === 'summary') {
            $tab = 'today';
        }
        $scope = $this->monitoring->scope($user);
        $selectedBranchId = filled($filters['branch_id'] ?? null) ? (int) $filters['branch_id'] : null;
        abort_if($selectedBranchId !== null && ! in_array($selectedBranchId, $scope['branch_ids'], true), 403);
        $projects = LeadMaster::query()
            ->whereIn('id', $scope['project_ids'])
            ->where('is_active', true)
            ->orderBy('project_name')
            ->get(['id', 'project_name']);
        $selectedProjectId = filled($filters['project_id'] ?? null) ? (int) $filters['project_id'] : null;
        abort_if($selectedProjectId !== null && ! $projects->contains('id', $selectedProjectId), 403);

        $data = [
            'tab' => $tab,
            'projects' => $projects,
            'selectedProjectId' => $selectedProjectId,
            'branchName' => $user->branch?->name,
            'canExport' => $user->hasScopedPermission('sales_pocketbook', 'export'),
            'summary' => null,
        ];

        $dayFilters = [
            'view' => 'harian',
            'period' => 'today',
            'monitor_date' => $filters['monitor_date'] ?? null,
            'project_id' => $selectedProjectId,
        ];

        if ($tab === 'summary') {
            $resolved = $this->monitoring->resolve($user, $dayFilters);
            $data['summary'] = $this->summary->build(
                $user,
                $scope,
                $selectedProjectId,
                $this->dayBoard($user, $resolved, $dayFilters),
            );

            return view('crm.sales-pocketbook.branch-manager-pocketbook', $data);
        }

        $view = $tab === 'report' ? 'kinerja' : 'harian';
        $monitoringFilters = [
            'view' => $view,
            'period' => $filters['period'] ?? ($tab === 'report' ? 'week' : 'today'),
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
            'monitor_date' => $filters['monitor_date'] ?? null,
            'detail_sales_id' => $filters['detail_sales_id'] ?? null,
            'detail_tab' => $filters['detail_tab'] ?? null,
            'lead_stage' => $filters['lead_stage'] ?? null,
            'lead_q' => $filters['lead_q'] ?? null,
            'project_id' => $selectedProjectId,
        ];
        $data = array_merge($data, $this->monitoring->resolve($user, $monitoringFilters));

        $data['dayBoard'] = $this->dayBoard($user, $data, $monitoringFilters);
        $data['fallbackSalesIds'] = collect($data['salesUsers'])
            ->filter(fn (User $sales): bool => $this->fallback->canActFor($user, $sales))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
        $data['actionSalesUsers'] = collect($data['salesUsers'])->whereIn('id', $data['fallbackSalesIds'])->values();
        $data['monitorDateValue'] = $data['dayBoard']['date']->toDateString();
        $data = array_merge($data, $this->actionContext->for($data['actionSalesUsers'], $data['dayBoard']['date']));
        $data['calendar'] = app(TeamDayStatusCalendarService::class)->month(
            $data['dayBoard']['date'],
            $data['salesUsers'],
            $data['dayBoard']['date'],
        );
        $data['calendarOpen'] = $request->boolean('picker');

        if ($view === 'harian') {
            $data['salesProjectNames'] = collect($data['salesUsers'])->mapWithKeys(
                fn (User $user): array => [(int) $user->id => $user->resolved_project_name ?? 'Proyek belum ditentukan']
            );
            $data['salesCoordinatorLabels'] = collect($data['salesUsers'])->mapWithKeys(
                fn (User $user): array => [(int) $user->id => $data['coordinatorNamesBySalesId'][$user->id] ?? []]
            );
        }

        if ($isPanelRequest) {
            return response()->view('crm.sales-pocketbook.partials.supervisor-sales-panel', $data);
        }

        return view('crm.sales-pocketbook.branch-manager-pocketbook', $data);
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function dayBoard($user, array $resolved, array $filters): array
    {
        $visibleSalesIds = collect($resolved['salesUsers'])->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $teamGroups = collect($this->monitoring->teamGroupsFor($user, $filters))
            ->map(fn (array $group): array => [...$group, 'sales' => $group['sales']->whereIn('id', $visibleSalesIds)->values()])
            ->filter(fn (array $group): bool => $group['sales']->isNotEmpty())
            ->values()
            ->all();
        $filters['monitor_status'] = 'all';

        return app(TeamDayMonitoringPresenter::class)->present(
            $user,
            $teamGroups,
            isset($filters['monitor_date'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                : CarbonImmutable::today(config('app.timezone')),
            $filters,
        );
    }
}
