<?php

namespace App\Http\Controllers\Crm;

use App\Enums\SalesLeadStatus;
use App\Exports\CoordinatorSalesLeadExport;
use App\Http\Controllers\Controller;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\CoordinatorAgendaReminderService;
use App\Services\CoordinatorLeadPushService;
use App\Services\CoordinatorLeadTeamService;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\PromoOptionService;
use App\Services\SalesLeadTargetService;
use App\Services\SalesLeadTransferService;
use App\Services\TeamDayMonitoringPresenter;
use App\Services\WorkspaceAccessService;
use App\Support\FeatureFlag;
use App\Support\SalesLeadMasterData;
use App\Support\ThemeResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CoordinatorSalesLeadWorkspaceController extends Controller
{
    public function __construct(
        private readonly CoordinatorLeadTeamService $teams,
        private readonly CoordinatorSalesLeadExport $export,
        private readonly CoordinatorSalesMonitoringService $monitoring,
        private readonly PromoOptionService $promoOptions,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesLeadTargetService $leadTargets,
        private readonly SalesLeadTransferService $transfers,
    ) {}

    public function transfer(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['lead_ids' => ['required', 'array', 'min:1'], 'lead_ids.*' => ['integer'], 'target_user_id' => ['required', 'integer'], 'queue_id' => ['nullable', 'integer'], 'reason' => ['required', 'string'], 'notes' => ['nullable', 'string', 'max:5000']]);
        $count = count($this->transfers->transfer($request->user(), array_map('intval', $data['lead_ids']), User::query()->findOrFail($data['target_user_id']), $data['reason'], $data['notes'] ?? null, $data['queue_id'] ?? null));

        return $request->expectsJson()
            ? response()->json(['transferred' => $count])
            : redirect()->back()->with('success', $count.' Lead berhasil dialihkan.');
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'tab' => ['nullable', 'in:today,lead,agenda,report'],
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', 'in:today,plans,updates,detail'],
            'plan_day' => ['nullable', 'in:tomorrow,saturday,sunday'],
            'period' => ['nullable', 'in:today,week,month,custom'],
            'date_from' => ['nullable', 'required_if:period,custom', 'date'],
            'date_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:date_from'],
            'sales_id' => ['nullable', 'integer'],
            'detail_date' => ['nullable', 'date_format:Y-m-d'],
            'target_month' => ['nullable', 'date_format:Y-m'],
            'stale_days' => ['nullable', 'integer', 'between:1,14'],
            'focus' => ['nullable', 'in:attention,stale'],
            'monitor_date' => ['nullable', 'date_format:Y-m-d'],
            'monitor_status' => ['nullable', 'in:all,belum_kirim,kurang,tercapai'],
            'monitor_coordinator_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $tab = $filters['tab'] ?? 'today';
        $todayView = $filters['view'] ?? 'today';
        $planDayKey = $filters['plan_day'] ?? 'tomorrow';
        unset($filters['tab']);

        $data = $this->monitoring->resolve($request->user(), $filters);
        $targetMonthValue = $request->query('target_month', now(config('app.timezone'))->format('Y-m'));
        $targetMonth = CarbonImmutable::createFromFormat('Y-m-d', $targetMonthValue.'-01', config('app.timezone'));
        $data['targetMonth'] = $targetMonth;
        $data['targetSummaries'] = $tab === 'report'
            ? $data['salesUsers']->mapWithKeys(fn (User $sales) => [$sales->id => $this->leadTargets->summary($sales, $targetMonth)])
            : collect();
        $data['projectsBySales'] = $data['salesUsers']->mapWithKeys(fn ($sales) => [
            (string) $sales->id => $sales->assignedProjects->map(fn ($project) => [
                'id' => (string) $project->id,
                'name' => $project->project_name,
                'branch_id' => (string) $project->branch_id,
                'branch_name' => $project->branch?->name,
            ])->values(),
        ]);
        $data['sources'] = SalesLeadMasterData::SOURCES;
        $data['channels'] = SalesLeadMasterData::CHANNELS;
        $data['activities'] = SalesLeadMasterData::ACTIVITIES;
        $initialProject = LeadMaster::find($request->old('project_id'));
        $data['leadDate'] = $this->normalizeLeadDate($request->old('lead_date', today()));
        $data['promos'] = $initialProject
            ? $this->promoOptions->availableForBranchAndDate((int) $initialProject->branch_id, $data['leadDate'])
            : collect([PromoOptionService::NO_PROMO]);
        $data['promoOptionsEndpoint'] = route('coordinator-leads.promo-options', ['project' => 'PROJECT_ID']);
        $data['statuses'] = SalesLeadStatus::MANUAL;
        $data['stageV3EnabledBranches'] = collect($data['projectsBySales'])->flatten(1)->pluck('branch_id')->filter()->unique()->filter(fn ($branchId) => FeatureFlag::enabledForBranch('lead_stages_v3', (int) $branchId))->values()->all();
        $data['canCreate'] = $request->user()->can('create', SalesLead::class);
        $data['canManageAgenda'] = $request->user()->hasPermission('sales_pocketbook.manage_team');
        $data['canTransferTeam'] = $this->teams->isCoordinator($request->user())
            && $request->user()->hasPermission('sales_pocketbook.manage_team');
        $data['canManageQueue'] = $data['canTransferTeam'] || $request->user()->isSuperadmin();
        $data['transferReasons'] = app(AppSettingResolver::class)->value('sales_lead.transfer_reasons') ?? [];
        $data['transferTargets'] = $data['canTransferTeam']
            ? $this->teams->currentSales($request->user())
            : collect();
        $data['queueTransferTargets'] = $request->user()->isSuperadmin()
            ? User::query()->whereHas('role', fn ($query) => $query->where('slug', 'sales'))->where('account_status', 'active')->where('is_active', true)->get()
            : $data['transferTargets'];
        $data['unownedQueue'] = $data['canManageQueue']
            ? SalesLeadUnownedQueue::query()->with(['lead.sales', 'lead.project', 'coordinator'])->where('status', 'open')->when(! $request->user()->isSuperadmin(), fn ($query) => $query->where('queue_coordinator_user_id', $request->user()->id))->latest()->get()
            : collect();
        $data['canExport'] = $request->user()->hasPermission('sales_pocketbook.export_team');
        $data['canSync'] = config('oasis.spreadsheet_sync_enabled')
            && config('services.google_sheets.sales_lead_sync_enabled')
            && $request->user()->hasPermission('sales_pocketbook.sync');
        $data['tab'] = $tab;
        $data['todayView'] = $todayView;
        $data['planDayKey'] = $planDayKey;
        $data['themeTintaEnabled'] = ThemeResolver::tintaEnabledFor($request->user());
        $data['teamMonitoring'] = $data['themeTintaEnabled'] && $tab === 'today' && $todayView === 'today'
            ? app(TeamDayMonitoringPresenter::class)->present(
                $request->user(),
                $this->monitoring->teamGroupsFor($request->user(), $filters),
                isset($filters['monitor_date'])
                    ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], config('app.timezone'))
                    : CarbonImmutable::today(config('app.timezone')),
                $filters,
            )
            : null;
        $data['todayWorkspace'] = $tab === 'today'
            ? $this->monitoring->todayWorkspace(
                $request->user(),
                null,
                isset($filters['sales_id']) ? (int) $filters['sales_id'] : null,
            )
            : ['date' => CarbonImmutable::today(config('app.timezone')), 'cards' => collect(), 'submitted_count' => 0, 'sales_count' => 0, 'completed_agenda_count' => 0, 'agenda_count' => 0, 'incomplete_agendas' => collect(), 'incomplete_count' => 0];
        if ($tab === 'today' && $todayView === 'detail') {
            abort_unless(isset($filters['sales_id']), 422, 'Sales harus dipilih.');
            $data['salesDetail'] = $this->monitoring->salesDetail(
                $request->user(),
                (int) $filters['sales_id'],
                isset($filters['detail_date']) ? CarbonImmutable::createFromFormat('Y-m-d', $filters['detail_date'], config('app.timezone')) : null,
            );
        }
        $today = CarbonImmutable::today(config('app.timezone'));
        $saturdayOffset = (6 - $today->dayOfWeekIso + 7) % 7 ?: 7;
        $sundayOffset = (7 - $today->dayOfWeekIso + 7) % 7 ?: 7;
        $planDate = match ($planDayKey) {
            'saturday' => $today->addDays($saturdayOffset),
            'sunday' => $today->addDays($sundayOffset),
            default => $today->addDay(),
        };
        $data['upcomingPlans'] = collect();
        if ($tab === 'today' && $todayView === 'plans') {
            $planWorkspace = $this->monitoring->todayWorkspace($request->user(), $planDate);
            $data['upcomingPlans'] = [[
                'date' => $planDate,
                'items' => $planWorkspace['cards'],
            ]];
        }

        return view('crm.sales-pocketbook.coordinator-leads', $data);
    }

    private function normalizeLeadDate(mixed $value): string
    {
        if (! is_string($value)) {
            return today()->toDateString();
        }

        try {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\ValueError) {
            return today()->toDateString();
        }

        return $date !== false && $date->format('Y-m-d') === $value
            ? $value
            : today()->toDateString();
    }

    public function promoOptions(Request $request, LeadMaster $project): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->teams->isCoordinator($user), 403);
        abort_unless($project->is_active && $this->workspaceAccess->canAccessProject($user, $project), 403);
        abort_unless($this->teams->currentSalesQuery($user)->whereHas('assignedProjects', fn ($query) => $query->whereKey($project->id))->exists(), 403);

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'lead_id' => ['nullable', 'integer'],
        ]);
        $lead = isset($data['lead_id']) ? SalesLead::findOrFail($data['lead_id']) : null;
        if ($lead) {
            abort_unless((int) $lead->project_id === (int) $project->id && (int) $lead->branch_id === (int) $project->branch_id, 403);
            $this->authorize('update', $lead);
        }

        return response()->json([
            'options' => $this->promoOptions->availableForBranchAndDate(
                (int) $project->branch_id,
                $data['date'],
                $lead?->id_promo,
            ),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($this->teams->isCoordinator($user), 403);
        abort_unless($user->hasPermission('sales_pocketbook.export_team'), 403);

        $filters = $request->validate([
            'period' => ['nullable', 'in:today,week,month,custom'],
            'date_from' => ['nullable', 'required_if:period,custom', 'date'],
            'date_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:date_from'],
            'sales_id' => ['nullable', 'integer'],
            'focus' => ['nullable', 'in:attention,stale'],
        ]);
        $data = $this->monitoring->resolve($user, $filters, false);

        return $this->export->toBrowser($data['exportData'], 'lead-tim-sales-'.now()->format('Ymd-His').'.xlsx');
    }

    public function push(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->teams->isCoordinator($user), 403);
        abort_unless($user->hasPermission('sales_pocketbook.sync'), 403);

        if (! config('services.google_sheets.sales_lead_sync_enabled')) {
            return back()->with('error', 'Sinkronisasi Google Sheets Lead Sales sedang dinonaktifkan.')->setStatusCode(503);
        }

        $result = app(CoordinatorLeadPushService::class)->push($user);
        $message = "{$result['synced']} lead tersinkron";

        return back()->with($result['failed'] > 0 ? 'warning' : 'success', $result['failed'] > 0
            ? $message.", {$result['failed']} gagal."
            : $message.'.');
    }

    public function remind(Request $request, CoordinatorAgendaReminderService $reminders): RedirectResponse
    {
        $data = $request->validate([
            'sales_ids' => ['required', 'array', 'min:1', 'max:100'],
            'sales_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'confirm_recent' => ['sometimes', 'boolean'],
        ]);
        $result = $reminders->send(
            $request->user(),
            array_map('intval', $data['sales_ids']),
            (bool) ($data['confirm_recent'] ?? false),
        );

        if ($result['needs_confirmation'] !== []) {
            return redirect()->route('sales-pocketbook.index', ['tab' => 'today', 'view' => 'updates'])
                ->with('coordinator_reminder_confirmation', [
                    'sales_ids' => $result['needs_confirmation'],
                ])
                ->with('coordinator_reminder_sent', $result['sent']);
        }

        return redirect()->route('sales-pocketbook.index', ['tab' => 'today', 'view' => 'updates'])
            ->with('success', $result['sent'].' Sales menerima pengingat.');
    }
}
