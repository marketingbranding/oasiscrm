<?php

namespace App\Http\Controllers\Crm;

use App\Enums\SalesLeadStatus;
use App\Exports\CoordinatorSalesLeadExport;
use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AppSettingResolver;
use App\Services\CoordinatorAgendaActionService;
use App\Services\CoordinatorAgendaReminderService;
use App\Services\CoordinatorLeadPushService;
use App\Services\CoordinatorLeadTeamService;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\FallbackCoordinatorService;
use App\Services\OptimisticLockService;
use App\Services\PromoOptionService;
use App\Services\SalesAgendaReceiptService;
use App\Services\SalesLeadTargetService;
use App\Services\SalesLeadTransferService;
use App\Services\TeamDayMonitoringPresenter;
use App\Services\TeamDayStatusCalendarService;
use App\Services\TeamPerformanceService;
use App\Services\WorkspaceAccessService;
use App\Support\FeatureFlag;
use App\Support\SalesLeadMasterData;
use App\Support\ThemeResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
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
        private readonly FallbackCoordinatorService $fallback,
    ) {}

    public function transfer(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['lead_ids' => ['required', 'array', 'min:1'], 'lead_ids.*' => ['integer'], 'target_user_id' => ['required', 'integer'], 'queue_id' => ['nullable', 'integer'], 'reason' => ['required', 'string'], 'notes' => ['nullable', 'string', 'max:5000']]);
        $count = count($this->transfers->transfer($request->user(), array_map('intval', $data['lead_ids']), User::query()->findOrFail($data['target_user_id']), $data['reason'], $data['notes'] ?? null, $data['queue_id'] ?? null));

        return $request->expectsJson()
            ? response()->json(['transferred' => $count])
            : redirect()->back()->with('success', $count.' lead dialihkan ke '.User::query()->find($data['target_user_id'])?->name.'.');
    }

    public function index(Request $request): View|Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', 'in:today,lead,agenda,report'],
            'view' => ['nullable', 'in:today,plans,updates,detail'],
            'q' => ['nullable', 'string', 'max:100'],
            'lead_chip' => ['nullable', 'in:attention,unowned,all'],
            'period' => ['nullable', 'in:today,week,last_week,month,custom'],
            'date_from' => ['nullable', 'required_if:period,custom', 'date'],
            'date_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:date_from'],
            'sales_id' => ['nullable', 'integer'],
            'detail_date' => ['nullable', 'date_format:Y-m-d'],
            'detail_sales_id' => ['nullable', 'integer', 'min:1'],
            'target_month' => ['nullable', 'date_format:Y-m'],
            'stale_days' => ['nullable', 'integer', 'between:1,14'],
            'focus' => ['nullable', 'in:attention,stale'],
            'monitor_date' => ['nullable', 'date_format:Y-m-d'],
            'monitor_status' => ['nullable', 'in:all,belum_kirim,kurang,tercapai'],
            'monitor_coordinator_id' => ['nullable', 'integer', 'min:1'],
            'calendar' => ['nullable', 'date_format:Y-m'],
            'picker' => ['nullable', 'boolean'],
        ]);
        $tab = $filters['tab'] ?? 'today';
        if ($tab === 'agenda') {
            $tab = 'report';
        }
        $detailSalesId = isset($filters['detail_sales_id']) ? (int) $filters['detail_sales_id'] : null;
        $legacyDetail = ($filters['view'] ?? null) === 'detail';
        if ($legacyDetail && isset($filters['sales_id'])) {
            $detailSalesId = (int) $filters['sales_id'];
        }
        unset($filters['tab']);
        $leadChip = $filters['lead_chip'] ?? 'all';
        if ($leadChip === 'attention') {
            $filters['focus'] = $filters['focus'] ?? 'attention';
        } elseif (($filters['focus'] ?? null) === 'attention') {
            unset($filters['focus']);
        }
        $data = $this->monitoring->resolve($request->user(), $filters);
        $timezone = config('app.timezone');
        $today = CarbonImmutable::today($timezone);
        $monitorDate = isset($filters['monitor_date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $filters['monitor_date'], $timezone)
            : $today;
        $detailDate = isset($filters['detail_date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $filters['detail_date'], $timezone)
            : $monitorDate;

        $targetMonthValue = $request->query('target_month', now($timezone)->format('Y-m'));
        $targetMonth = CarbonImmutable::createFromFormat('Y-m-d', $targetMonthValue.'-01', $timezone);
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
        $data['monitorDate'] = $monitorDate;
        $data['monitorDateValue'] = $monitorDate->toDateString();
        $data['detailDate'] = $detailDate;
        $data['todayJakarta'] = $today;
        $data['detailSalesId'] = $detailSalesId;
        $data['themeTintaEnabled'] = ThemeResolver::tintaEnabledFor($request->user());
        $teamGroups = $this->monitoring->teamGroupsFor($request->user(), $filters);
        $teamMonitoring = $tab === 'today' || $detailSalesId !== null
            ? app(TeamDayMonitoringPresenter::class)->present($request->user(), $teamGroups, $monitorDate, $filters)
            : null;
        $data['teamMonitoring'] = $teamMonitoring;
        $data['daySchedule'] = app(SalesAgendaReceiptService::class)->schedule($monitorDate);
        $data['calendar'] = app(TeamDayStatusCalendarService::class)->month(
            isset($filters['calendar']) ? CarbonImmutable::createFromFormat('Y-m-d', $filters['calendar'].'-01', $timezone) : $monitorDate,
            $data['salesUsers'],
            $monitorDate,
        );
        $data['calendarOpen'] = $request->boolean('picker');
        $data['todayWorkspace'] = $tab === 'today'
            ? $this->monitoring->todayWorkspace($request->user(), $monitorDate)
            : ['date' => $monitorDate, 'cards' => collect(), 'submitted_count' => 0, 'sales_count' => 0, 'completed_agenda_count' => 0, 'agenda_count' => 0, 'incomplete_agendas' => collect(), 'incomplete_count' => 0];
        $data['salesDetail'] = null;
        if ($detailSalesId !== null) {
            $data['salesDetail'] = $this->monitoring->salesDetail($request->user(), $detailSalesId, $detailDate);
            $data['salesDetail']['week'] = collect($data['salesDetail']['week'])->map(fn (array $day) => [
                ...$day,
                'label' => CarbonImmutable::parse($day['date'])->locale('id')->translatedFormat('D'),
            ])->all();
        }
        $data['lastReminded'] = app(CoordinatorAgendaReminderService::class)->lastReminded(
            $data['salesUsers']->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
        $data['attention'] = $this->attention($data, $teamMonitoring);

        $data['leadChip'] = $leadChip;
        $data['unownedCount'] = $data['unownedQueue']->count();
        $data['canViewAllBranches'] = $request->user()->canViewAllBranches();

        $data['performanceRows'] = [];
        $data['performanceWorkdays'] = 0;
        if ($tab === 'report') {
            $performance = app(TeamPerformanceService::class)->forSales(
                $data['salesUsers'],
                $data['period'],
                $request->user(),
            );
            $data['performanceRows'] = $performance['rows'];
            $data['performanceWorkdays'] = $performance['workdays'];
        }
        $data['activityAgendasBySales'] = $this->activityBlocks($data['salesUsers'], $monitorDate);
        $data['scheduleBySales'] = $data['salesUsers']->mapWithKeys(function (User $sales) use ($monitorDate): array {
            $schedule = app(SalesAgendaReceiptService::class)->schedule($monitorDate, $sales->branch_id !== null ? (int) $sales->branch_id : null);

            return [(string) $sales->id => $schedule];
        });

        if ($request->header('X-Spv-Panel') === '1' && $data['salesDetail'] !== null) {
            return response()->view('crm.sales-pocketbook.partials.coordinator-sales-panel', $data);
        }

        return view('crm.sales-pocketbook.coordinator-leads', $data);
    }

    private function attention(array $data, ?array $teamMonitoring): array
    {
        $rows = collect($teamMonitoring['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']);
        $belumKirim = $rows->filter(fn (array $row): bool => $row['status'] === 'Belum kirim')->values();
        $kurang = $rows->filter(fn (array $row): bool => str_starts_with($row['status'], 'Kurang '))->values();
        $missingResultSales = collect($data['todayWorkspace']['incomplete_agendas'] ?? [])->keys()->map(fn ($id) => (int) $id)->values();
        // Sumber sama dengan badge/chip: LeadAttentionService::contactStaleLeads()
        // sudah menyaring tahap Tatap muka/Survey.
        $staleLeads = collect($teamMonitoring['attention']['stale_leads'] ?? [])->values();

        return [
            'belum_kirim' => $belumKirim,
            'kurang' => $kurang,
            'missing_result_ids' => $missingResultSales,
            'missing_result_count' => $missingResultSales->count(),
            'unowned_count' => (int) ($data['unownedQueue']->count() ?? 0),
            'stale_leads' => $staleLeads,
            'stale_count' => $staleLeads->count(),
            'all_clear' => $belumKirim->isEmpty() && $missingResultSales->isEmpty() && (int) ($data['unownedQueue']->count() ?? 0) === 0 && $staleLeads->isEmpty(),
        ];
    }

    /**
     * @param  Collection<int, User>  $sales
     * @return array<string, array<int, array{start: string, end: string, title: string}>>
     */
    private function activityBlocks($sales, CarbonImmutable $date): array
    {
        $ids = $sales->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $ids)
            ->whereDate('scheduled_date', $date->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->get(['owner_user_id', 'title', 'start_time', 'end_time'])
            ->groupBy(fn (ContentItem $agenda): string => (string) $agenda->owner_user_id)
            ->map(fn ($items) => $items->map(fn (ContentItem $agenda): array => [
                'start' => substr((string) $agenda->start_time, 0, 5),
                'end' => substr((string) $agenda->end_time, 0, 5),
                'title' => $agenda->title,
            ])->values()->all())
            ->all();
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
            'period' => ['nullable', 'in:today,week,last_week,month,custom'],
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
            'reason' => ['required', 'in:plan,result'],
            'notes' => ['nullable', 'string', 'max:200'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'confirm_recent' => ['sometimes', 'boolean'],
        ]);
        $result = $reminders->send(
            $request->user(),
            array_map('intval', $data['sales_ids']),
            (bool) ($data['confirm_recent'] ?? false),
            $data['reason'],
            $data['notes'] ?? null,
            $data['date'] ?? null,
        );

        if ($result['needs_confirmation'] !== []) {
            return back()
                ->with('coordinator_reminder_confirmation', [
                    'sales_ids' => $result['needs_confirmation'],
                    'reason' => $data['reason'],
                    'notes' => $data['notes'] ?? null,
                    'date' => $data['date'] ?? null,
                ])
                ->with('coordinator_reminder_sent', $result['sent']);
        }

        return back()->with('success', $result['sent'].' sales menerima pengingat.');
    }

    public function changeRequest(Request $request, ContentItem $agenda): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->monitoring->canViewAgenda($user, $agenda), 403);
        abort_if((int) $agenda->created_by === (int) $user->id, 422, 'Kegiatan buatan sendiri tidak memerlukan permintaan ubah.');
        $data = $request->validate(['catatan' => ['required', 'string', 'min:10', 'max:200']]);
        $sender = $user->name.' ('.$this->fallback->positionLabel($user).')';

        UserNotification::create([
            'user_id' => $agenda->owner_user_id,
            'type' => 'coordinator_change_request',
            'title' => 'Minta ubah kegiatan',
            'message' => $sender.' meminta Anda mengubah "'.$agenda->title.'": '.$data['catatan'],
            'action_url' => route('sales-agendas.show', $agenda),
            'related_type' => 'content_item',
            'related_id' => $agenda->id,
            'actor_user_id' => $user->id,
            'data' => [
                'agenda_id' => $agenda->id,
                'catatan' => $data['catatan'],
                'coordinator_user_id' => $user->id,
                'actor_name' => $user->name,
                'actor_position' => $this->fallback->positionLabel($user),
            ],
        ]);

        return back()->with('success', 'Permintaan ubah terkirim ke Sales.');
    }

    public function moveAgenda(Request $request, ContentItem $agenda, CoordinatorAgendaActionService $actions, OptimisticLockService $lock): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($actions->canAct($user, $agenda), 403);
        $data = $request->validate([
            'tanggal_tujuan' => ['required', 'date_format:Y-m-d'],
            'expected_updated_at' => ['required', 'string'],
        ]);

        $result = $lock->execute($request, $agenda, $data['expected_updated_at'], fn (ContentItem $current): ContentItem => $actions->move($user, $current, $data['tanggal_tujuan']));

        if ($result instanceof RedirectResponse || $result instanceof JsonResponse) {
            return $result;
        }

        return back()->with('success', 'Kegiatan dipindahkan ke '.$data['tanggal_tujuan'].'.');
    }

    public function deleteAgenda(Request $request, ContentItem $agenda, CoordinatorAgendaActionService $actions, OptimisticLockService $lock): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($actions->canAct($user, $agenda), 403);
        $data = $request->validate([
            'alasan' => ['required', 'string', 'in:'.implode(',', CoordinatorAgendaActionService::CANCEL_REASONS)],
            'keterangan' => ['nullable', 'string', 'max:120'],
            'expected_updated_at' => ['required', 'string'],
        ]);

        $result = $lock->execute($request, $agenda, $data['expected_updated_at'], fn (ContentItem $current): array => $actions->remove($user, $current, $data['alasan'], $data['keterangan'] ?? null));

        if ($result instanceof RedirectResponse || $result instanceof JsonResponse) {
            return $result;
        }

        return back()->with('success', ($result['cancelled'] ?? false) ? 'Kegiatan dibatalkan.' : 'Kegiatan dihapus.');
    }
}
