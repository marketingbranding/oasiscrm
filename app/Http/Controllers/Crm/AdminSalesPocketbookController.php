<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Services\AdminBranchSalesMonitoringService;
use App\Services\TeamDayMonitoringPresenter;
use App\Support\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminSalesPocketbookController extends Controller
{
    public function __construct(private readonly AdminBranchSalesMonitoringService $monitoring) {}

    public function index(Request $request): View|RedirectResponse
    {
        abort_unless($request->user()->isAdminCabang(), 403);
        abort_unless($request->user()->hasScopedPermission('sales_pocketbook'), 403);

        if ($request->query('tab') === 'report') {
            return redirect()->route('sales-fee-reports.index', array_filter([
                'period' => $request->query('period'),
                'date_from' => $request->query('date_from'),
                'date_to' => $request->query('date_to'),
            ], fn ($value) => filled($value)));
        }

        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['leads', 'agenda'])],
            'period' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'coordinator_id' => ['nullable', 'integer', 'min:1'],
            'sales_user_id' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:30'],
            'q' => ['nullable', 'string', 'max:100'],
            'agenda_category' => ['nullable', Rule::in(ContentItem::SALES_ACTIVITY_CATEGORIES)],
            'agenda_status' => ['nullable', Rule::in(ContentItem::STATUSES['agenda'])],
            'monitor_date' => ['nullable', 'date_format:Y-m-d'],
            'monitor_status' => ['nullable', 'in:all,belum_kirim,kurang,tercapai'],
            'monitor_coordinator_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $data = $this->monitoring->resolve($request->user(), $filters);
        $data['teamMonitoring'] = ThemeResolver::tintaEnabledFor($request->user())
            ? app(TeamDayMonitoringPresenter::class)->present(
                $request->user(),
                $this->monitoring->teamGroupsFor($request->user(), $filters),
                filled($filters['monitor_date'] ?? null)
                    ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                    : CarbonImmutable::today(config('app.timezone')),
                $filters,
            )
            : null;
        $data['canViewFeeReport'] = $request->user()->hasPermission('sales_pocketbook.export')
            && $request->user()->hasScopedPermission('sales_pocketbook', 'export');

        return view('crm.sales-pocketbook.admin-monitoring', $data);
    }
}
