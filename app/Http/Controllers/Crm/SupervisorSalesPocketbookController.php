<?php

namespace App\Http\Controllers\Crm;

use App\Exports\SupervisorSalesAgendaExport;
use App\Exports\SupervisorSalesLeadExport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CoordinatorActionContextService;
use App\Services\FallbackCoordinatorService;
use App\Services\SupervisorSalesMonitoringService;
use App\Services\TeamDayMonitoringPresenter;
use App\Services\TeamDayStatusCalendarService;
use App\Support\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SupervisorSalesPocketbookController extends Controller
{
    public function __construct(
        private readonly SupervisorSalesMonitoringService $monitoring,
        private readonly FallbackCoordinatorService $fallback,
        private readonly CoordinatorActionContextService $actionContext,
    ) {}

    public function index(Request $request): View|Response
    {
        $this->authorizeSupervisor($request);
        $filters = $this->validatedFilters($request);
        $filters['view'] = $filters['view'] ?? 'harian';
        if ($filters['view'] === 'kinerja' && empty($filters['period'] ?? null)) {
            $filters['period'] = 'week';
        }
        $data = $this->monitoring->resolve($request->user(), $filters);
        $data['canExport'] = $request->user()->hasPermission('sales_pocketbook.export_team');
        $presenterFilters = $filters;
        $presenterFilters['monitor_status'] = 'all';
        if (filled($filters['coordinator_id'] ?? null) && is_numeric($filters['coordinator_id']) && empty($filters['monitor_coordinator_id'] ?? null)) {
            $presenterFilters['monitor_coordinator_id'] = (int) $filters['coordinator_id'];
        }
        $teamGroups = $this->monitoring->teamGroupsFor($request->user(), $filters);
        if (($filters['coordinator_id'] ?? null) === 'direct') {
            $teamGroups = array_values(array_filter($teamGroups, fn (array $group): bool => ($group['coordinator_id'] ?? null) === null && ($group['title'] ?? '') === 'Sales langsung di bawah SPV'));
        }
        $dayBoard = app(TeamDayMonitoringPresenter::class)->present(
            $request->user(),
            $teamGroups,
            isset($filters['monitor_date'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                : CarbonImmutable::today(config('app.timezone')),
            $presenterFilters,
        );
        $dayBoard['followup_count'] = $dayBoard['attention']['stale_leads']
            ->filter(fn ($lead): bool => in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true))
            ->count();
        $data['dayBoard'] = $dayBoard;
        $data['fallbackSalesIds'] = $data['salesUsers']
            ->filter(fn (User $sales): bool => $this->fallback->canActFor($request->user(), $sales))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
        $data['actionSalesUsers'] = $data['salesUsers']->whereIn('id', $data['fallbackSalesIds'])->values();
        $data['monitorDateValue'] = $dayBoard['date']->toDateString();
        $data = array_merge($data, $this->actionContext->for($data['actionSalesUsers'], $dayBoard['date']));
        $data['teamMonitoring'] = ThemeResolver::tintaEnabledFor($request->user()) ? $dayBoard : null;
        $data['calendar'] = app(TeamDayStatusCalendarService::class)->month(
            isset($filters['calendar'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $filters['calendar'].'-01', config('app.timezone'))
                : $dayBoard['date'],
            $data['salesUsers'],
            $dayBoard['date'],
        );
        $data['calendarOpen'] = $request->boolean('picker');

        if ($request->header('X-Spv-Panel') === '1') {
            return response()->view('crm.sales-pocketbook.partials.supervisor-sales-panel', $data);
        }

        return view('crm.sales-pocketbook.supervisor-monitoring', $data);
    }

    public function agendaExport(Request $request): BinaryFileResponse
    {
        $this->authorizeSupervisor($request);
        abort_unless($request->user()->hasScopedPermission('sales_pocketbook', 'export'), 403);
        $data = $this->monitoring->exportData($request->user(), $this->validatedFilters($request));

        return SupervisorSalesAgendaExport::toBrowser($data['agendas'], $data['coordinatorNamesBySalesId'], $this->filename('agenda', $data));
    }

    public function leadExport(Request $request): BinaryFileResponse
    {
        $this->authorizeSupervisor($request);
        abort_unless($request->user()->hasScopedPermission('sales_pocketbook', 'export'), 403);
        $data = $this->monitoring->exportData($request->user(), $this->validatedFilters($request));

        return SupervisorSalesLeadExport::toBrowser($data['leads'], $data['coordinatorNamesBySalesId'], $this->filename('lead', $data));
    }

    private function authorizeSupervisor(Request $request): void
    {
        abort_unless($this->monitoring->isSupervisor($request->user()), 403);
        abort_unless($request->user()->hasScopedPermission('sales_pocketbook'), 403);
    }

    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'view' => ['nullable', 'in:harian,kinerja'],
            'detail_tab' => ['nullable', 'in:ringkasan,lead'],
            'lead_stage' => ['nullable', 'in:semua,tanpa_kabar,lead_baru,dihubungi,tatap_muka,survey,utj'],
            'lead_q' => ['nullable', 'string', 'max:100'],
            'period' => ['nullable', 'in:today,week,last_week,month,custom'],
            'date_from' => ['nullable', 'required_if:period,custom', 'date'],
            'date_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'coordinator_id' => ['nullable', 'string', 'regex:/^(direct|[1-9][0-9]*)$/'],
            'sales_id' => ['nullable', 'integer', 'min:1'],
            'detail_sales_id' => ['nullable', 'integer', 'min:1'],
            'monitor_date' => ['nullable', 'date_format:Y-m-d'],
            'monitor_status' => ['nullable', 'in:all,belum_kirim,kurang,tercapai'],
            'monitor_coordinator_id' => ['nullable', 'integer', 'min:1'],
            'calendar' => ['nullable', 'date_format:Y-m'],
            'picker' => ['nullable', 'boolean'],
        ]);
    }

    private function filename(string $type, array $data): string
    {
        return "buku-saku-spv-{$type}-{$data['filters']['date_from']}-{$data['filters']['date_to']}.xlsx";
    }
}
