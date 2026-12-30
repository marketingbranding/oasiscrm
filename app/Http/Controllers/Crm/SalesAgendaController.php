<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\CompleteSalesAgendaRequest;
use App\Http\Requests\Crm\DeleteSalesAgendaPlanRequest;
use App\Http\Requests\Crm\RescheduleSalesAgendaRequest;
use App\Http\Requests\Crm\StoreSalesAgendaRequest;
use App\Http\Requests\Crm\UpdateSalesAgendaPlanRequest;
use App\Http\Requests\Crm\UpdateSubmittedSalesAgendaRequest;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\CrmAuthorizationService;
use App\Services\FallbackCoordinatorService;
use App\Services\LeadAttentionService;
use App\Services\OptimisticLockService;
use App\Services\PromoOptionService;
use App\Services\SalesAgendaEvidenceAuthorizationService;
use App\Services\SalesAgendaEvidenceUploadService;
use App\Services\SalesAgendaProjectResolver;
use App\Services\SalesAgendaReceiptService;
use App\Services\SalesAgendaSubmissionAttentionService;
use App\Services\SalesAgendaWeekNavigationService;
use App\Services\SalesAttendanceService;
use App\Services\SalesDailyReminderService;
use App\Services\SalesLeadSearchService;
use App\Services\SalesPocketbookOnboardingService;
use App\Services\WorkspaceAccessService;
use App\Support\SalesAgendaEvidenceRules;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class SalesAgendaController extends Controller
{
    public function __construct(
        private readonly SalesAgendaProjectResolver $projectResolver,
        private readonly CoordinatorSalesMonitoringService $coordinatorMonitoring,
        private readonly CrmAuthorizationService $authorization,
        private readonly SalesAgendaEvidenceAuthorizationService $evidenceAuthorization,
        private readonly OptimisticLockService $optimisticLock,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly PromoOptionService $promoOptions,
        private readonly SalesDailyReminderService $dailyReminder,
        private readonly SalesAttendanceService $attendanceService,
        private readonly SalesPocketbookOnboardingService $onboarding,
        private readonly LeadAttentionService $leadAttention,
        private readonly SalesAgendaSubmissionAttentionService $submissionAttention,
        private readonly SalesAgendaReceiptService $receiptService,
        private readonly SalesAgendaWeekNavigationService $weekNavigation,
        private readonly SalesLeadSearchService $leadSearch,
        private readonly FallbackCoordinatorService $fallback,
    ) {}

    public function index(Request $request)
    {
        abort_unless($request->user()->isSales(), 403);
        $project = $this->projectResolver->resolve($request->user());
        if (! $request->boolean('tour') && $this->onboarding->shouldShow($request->user())) {
            return redirect()->route('sales-pocketbook.onboarding.show');
        }

        $showSalesTour = $request->boolean('tour');
        $tab = $showSalesTour && ! $request->boolean('tour')
            ? 'agenda'
            : ($request->query('tab') === 'leads' ? 'leads' : 'agenda');
        $leadFilterRules = [
            'lead_period' => ['nullable', Rule::in(['all', 'today', 'this_week', 'last_week', 'this_month', 'custom'])],
            'lead_stage' => ['nullable', Rule::in(['lead_baru', 'dihubungi', 'tatap_muka', 'survey', 'utj'])],
            'needs_attention' => ['nullable', 'boolean'],
            'lead_date_from' => ['nullable', 'date_format:Y-m-d', 'required_if:lead_period,custom'],
            'lead_date_to' => ['nullable', 'date_format:Y-m-d', 'required_if:lead_period,custom', 'after_or_equal:lead_date_from'],
        ];
        $leadFilterMessages = [
            'lead_date_from.date_format' => 'Tanggal mulai harus menggunakan format tanggal yang valid.',
            'lead_date_from.required_if' => 'Tanggal mulai wajib diisi untuk pilihan tanggal.',
            'lead_date_to.date_format' => 'Tanggal selesai harus menggunakan format tanggal yang valid.',
            'lead_date_to.required_if' => 'Tanggal selesai wajib diisi untuk pilihan tanggal.',
            'lead_date_to.after_or_equal' => 'Tanggal selesai harus sama dengan atau setelah tanggal mulai.',
        ];
        $leadFilterValidator = validator($request->only(array_keys($leadFilterRules)), $leadFilterRules, $leadFilterMessages);
        if ($leadFilterValidator->fails()) {
            $query = $request->query();
            $query['lead_period'] = 'all';
            unset($query['lead_date_from'], $query['lead_date_to']);

            return redirect()->route('sales-agendas.index', $query)
                ->withErrors($leadFilterValidator)
                ->with('lead_filter_errors', $leadFilterValidator->errors()->messages());
        }
        $request->validate([
            'work_date' => ['nullable', 'date_format:Y-m-d'],
            'plan_date' => ['nullable', 'date_format:Y-m-d'],
            'view' => ['nullable', Rule::in(['all'])],
            'lead_status' => ['nullable', Rule::in(['open', 'completed'])],
            'q' => ['nullable', 'string', 'max:100'],
            ...$leadFilterRules,
            'resume_receipt' => ['nullable', 'boolean'],
            'edit' => ['nullable', 'integer'],
        ], $leadFilterMessages);
        if (! $request->filled('work_date') && $request->filled('plan_date')) {
            $query = $request->query();
            $query['work_date'] = $query['plan_date'];
            unset($query['plan_date']);

            return redirect()->route('sales-agendas.index', $query);
        }

        $agendaView = $request->query('view') === 'all' ? 'all' : 'day';
        $selectedDate = $request->query('work_date', $request->query('plan_date', today()->toDateString()));
        $agendaDate = CarbonImmutable::createFromFormat('Y-m-d', $selectedDate, config('app.timezone'));
        $agendaWeek = $tab === 'agenda' && $agendaView === 'day'
            ? $this->weekNavigation->for($request->user(), $agendaDate)
            : null;
        $receiptSummary = $this->receiptService->summarize($request->user(), $agendaDate);
        $daySubmission = $this->receiptService->submission($request->user(), $agendaDate);
        $submittedRemainingMinutes = $this->receiptService->submittedRemainingMinutes($request->user(), $agendaDate);
        $editAgendaId = $request->integer('edit');
        $incompletePreviousAgendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $request->user()->id)
            ->whereDate('scheduled_date', $agendaDate->subDay()->toDateString())
            ->whereNotIn('status', ['done', 'cancelled', 'rescheduled'])
            ->orderBy('start_time')
            ->latest('id')
            ->limit(5)
            ->get();
        $yesterdayAgendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $request->user()->id)
            ->whereDate('scheduled_date', $agendaDate->subDay()->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->orderBy('start_time')
            ->latest('id')
            ->get(['id', 'sales_activity_category', 'title', 'start_time', 'end_time', 'duration_minutes', 'location']);
        $agendaBaseQuery = ContentItem::query()
            ->with(['branch', 'salesProject', 'evidence', 'revisions.actor:id,name'])
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $request->user()->id)
            ->whereIn('branch_id', $this->authorization->visibleBranchIds($request->user(), 'sales_pocketbook', 'view'))
            ->where(function (Builder $query) use ($request): void {
                $query
                    ->whereNull('sales_project_id')
                    ->orWhereIn('sales_project_id', $this->authorization->visibleProjectIds($request->user(), 'sales_pocketbook', 'view'));
            });
        $agendas = (clone $agendaBaseQuery)
            ->whereDate('scheduled_date', $agendaDate->toDateString())
            ->orderBy('start_time')
            ->latest('id')
            ->paginate(20, ['*'], 'agenda_page');
        $resumeReceipt = $request->boolean('resume_receipt')
            && $agendaView === 'day'
            && ! $daySubmission
            && $receiptSummary['requires_target']
            && $agendas->isNotEmpty();
        $draftAgendas = $agendaView === 'day' && ! $daySubmission
            ? ($agendas->total() < 20
                ? $agendas->getCollection()->filter(fn (ContentItem $agenda): bool => $agenda->status === 'planned')->values()
                : (clone $agendaBaseQuery)
                    ->whereDate('scheduled_date', $agendaDate->toDateString())
                    ->where('status', 'planned')
                    ->orderBy('start_time')
                    ->latest('id')
                    ->get())
            : collect();
        $allAgendas = $agendaView === 'all'
            ? (clone $agendaBaseQuery)
                ->orderByDesc('scheduled_date')
                ->orderBy('start_time')
                ->latest('id')
                ->paginate(20, ['*'], 'agenda_page')
                ->withQueryString()
            : null;
        $incompleteAgendaCount = (clone $agendaBaseQuery)
            ->whereNotIn('status', ['done', 'cancelled', 'rescheduled'])
            ->count();
        $submissionDates = $agendaView === 'all'
            ? SalesAgendaDaySubmission::query()
                ->where('owner_user_id', $request->user()->id)
                ->whereIn('scheduled_date', $allAgendas->getCollection()->pluck('scheduled_date')->map(fn ($date) => $date->toDateString())->unique())
                ->pluck('scheduled_date')
                ->mapWithKeys(fn ($date): array => [$date->toDateString() => true])
            : collect();
        $contextToday = CarbonImmutable::today(config('app.timezone'));
        $agendaGroups = collect([
            'yesterday' => ['label' => 'Kemarin', 'date' => $contextToday->subDay()],
            'today' => ['label' => 'Hari ini', 'date' => $contextToday],
            'planned' => ['label' => 'Rencana', 'date' => null],
        ])->mapWithKeys(function (array $context, string $key) use ($request, $contextToday): array {
            $query = ContentItem::query()
                ->with(['branch', 'salesProject', 'evidence'])
                ->where('item_type', 'agenda')
                ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
                ->where('owner_user_id', $request->user()->id);

            if ($context['date']) {
                $query->whereDate('scheduled_date', $context['date']->toDateString());
            } else {
                $query->whereDate('scheduled_date', '>', $contextToday->toDateString());
            }

            return [$key => [
                'label' => $context['label'],
                'items' => $query->orderBy('scheduled_date')->orderBy('start_time')->latest('id')->limit(20)->get(),
            ]];
        });
        $leadStatus = $request->query('lead_status', 'open');
        $leadPeriod = $request->query('lead_period', 'all');
        $leadStageFilter = $request->query('lead_stage');
        $needsAttentionFilter = $request->boolean('needs_attention');
        [$leadDateFrom, $leadDateTo] = $this->leadDateRange($leadPeriod, $request);
        $leadQuery = $this->leadAttention->decorate(SalesLead::query()
            ->visibleTo($request->user())
            ->activeForLeadViews()
            ->where('sales_user_id', $request->user()->id)
            ->when($leadDateFrom, fn (Builder $query) => $query->whereDate('lead_date', '>=', $leadDateFrom))
            ->when($leadDateTo, fn (Builder $query) => $query->whereDate('lead_date', '<=', $leadDateTo)));
        if (filled($leadStageFilter)) {
            $this->applyLeadStageFilter($leadQuery, $leadStageFilter);
        }
        $this->leadSearch->apply($leadQuery, $request->query('q'));
        $leadQuery->with(['branch:id,name', 'project:id,project_name', 'stageHistories:id,sales_lead_id,to_stage,changed_at']);
        $openLeadCount = (clone $leadQuery)->whereNull('completed_at')->count();
        $completedLeadCount = (clone $leadQuery)->whereNotNull('completed_at')->count();
        $needsAttentionQuery = $this->leadAttention->whereNeedsAttention(clone $leadQuery);
        $this->applyLeadStageFilter($needsAttentionQuery, ['tatap_muka', 'survey']);
        $needsAttentionLeadCount = $needsAttentionQuery->count();
        $leads = $leadQuery
            ->when($needsAttentionFilter, function (Builder $query): void {
                $this->leadAttention->whereNeedsAttention($query);
                $this->applyLeadStageFilter($query, ['tatap_muka', 'survey']);
            })
            ->when($leadStatus === 'completed', fn ($query) => $query->whereNotNull('completed_at'), fn ($query) => $query->whereNull('completed_at'))
            ->latest('lead_date')
            ->latest('id')
            ->paginate(20, ['*'], 'lead_page')
            ->withQueryString();
        $followUpLeads = $this->leadAttention->decorate(SalesLead::query()
            ->visibleTo($request->user())
            ->activeForLeadViews())
            ->where('sales_user_id', $request->user()->id)
            ->whereNull('completed_at')
            ->whereHas('latestFollowUpSiteVisit')
            ->with(['project:id,project_name', 'latestFollowUpSiteVisit'])
            ->latest('lead_date')
            ->latest('id')
            ->limit(10)
            ->get();
        $projects = $this->workspaceAccess->accessibleProjects($request->user())->where('is_active', true)->values();
        $defaultProjectId = old('project_id', $request->query('project_id', $project?->id));
        $leadDate = $this->normalizeLeadDate(old('lead_date', $request->query('lead_date', today()->toDateString())));
        $primaryProjectIds = $request->user()->isSales()
            ? $this->projectResolver->primaryProjectIds($request->user(), $leadDate)
            : [];
        $cascadeProjects = $projects->map(fn (LeadMaster $item) => [
            'id' => (string) $item->id,
            'branch_id' => (string) $item->branch_id,
        ])->values();
        $leadOptionsEndpoint = route('sales-leads.options', ['branch' => 'BRANCH_ID']);
        $promoProject = $defaultProjectId ? $projects->firstWhere('id', (int) $defaultProjectId) : null;
        $promos = $promoProject
            ? $this->promoOptions->namesForProject($promoProject, $leadDate)
            : collect([PromoOptionService::NO_PROMO]);
        $promoOptionsEndpoint = route('sales-leads.promo-options', ['project' => 'PROJECT_ID']);
        $dailyReminder = $this->dailyReminder->state($request->user()) + [
            'leadInputUrl' => route('sales-agendas.index', ['tab' => 'leads']).'#lead-saya',
            'dismissUrl' => route('sales-reminders.dismiss'),
            'agendaInputUrl' => route('sales-agendas.index', ['tab' => 'agenda']).'#agenda-input',
            'missingResultUrl' => route('sales-agendas.index', ['tab' => 'agenda']).'#agenda-list',
            'attendanceUrl' => route('sales-attendance.index'),
        ];
        $attendanceCard = $this->attendanceService->todayCardState($request->user());
        $canExport = $request->user()->hasPermission('sales_pocketbook.export_own');
        $submissionAttention = $this->submissionAttention->summaryFor($request->user(), CarbonImmutable::now(config('app.timezone')));

        $leadPeriodLabel = $this->leadPeriodLabel($leadPeriod, $leadDateFrom, $leadDateTo);
        $submittedWeekdayStreak = $this->submittedWeekdayStreak($request->user()->id);
        $weeklySummary = $agendaWeek ? [
            'submitted_days' => collect($agendaWeek['days'])->where('is_submitted', true)->count(),
            'activity_minutes' => (clone $agendaBaseQuery)
                ->whereBetween('scheduled_date', [$agendaWeek['start']->toDateString(), $agendaWeek['end']->toDateString()])
                ->whereNotIn('status', ['cancelled', 'rescheduled'])
                ->sum('duration_minutes'),
            'contacted_leads' => SalesLead::query()
                ->visibleTo($request->user())
                ->activeForLeadViews()
                ->where('sales_user_id', $request->user()->id)
                ->whereDate('contacted_at', '>=', $agendaWeek['start']->toDateString())
                ->whereDate('contacted_at', '<=', $agendaWeek['end']->toDateString())
                ->count(),
        ] : null;

        return view('crm.sales-pocketbook.sales-agenda', compact('project', 'agendas', 'allAgendas', 'agendaView', 'incompleteAgendaCount', 'agendaGroups', 'leads', 'followUpLeads', 'leadStatus', 'leadPeriod', 'leadDateFrom', 'leadDateTo', 'leadPeriodLabel', 'openLeadCount', 'completedLeadCount', 'needsAttentionLeadCount', 'leadStageFilter', 'needsAttentionFilter', 'tab', 'projects', 'primaryProjectIds', 'defaultProjectId', 'cascadeProjects', 'leadOptionsEndpoint', 'leadDate', 'promos', 'promoOptionsEndpoint', 'dailyReminder', 'attendanceCard', 'canExport', 'agendaDate', 'agendaWeek', 'receiptSummary', 'daySubmission', 'submittedRemainingMinutes', 'incompletePreviousAgendas', 'yesterdayAgendas', 'showSalesTour', 'resumeReceipt', 'submissionAttention', 'submissionDates', 'editAgendaId', 'draftAgendas', 'submittedWeekdayStreak', 'weeklySummary'));
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function leadDateRange(string $period, Request $request): array
    {
        $today = CarbonImmutable::today(config('app.timezone'));

        return match ($period) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'this_week' => [$today->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), $today->endOfWeek(CarbonImmutable::SUNDAY)->toDateString()],
            'last_week' => [$today->subWeek()->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), $today->subWeek()->endOfWeek(CarbonImmutable::SUNDAY)->toDateString()],
            'this_month' => [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()],
            'custom' => [$request->query('lead_date_from'), $request->query('lead_date_to')],
            default => [null, null],
        };
    }

    private function leadPeriodLabel(string $period, ?string $from, ?string $to): string
    {
        return match ($period) {
            'today' => 'Hari ini',
            'this_week' => 'Minggu ini',
            'last_week' => 'Minggu lalu',
            'this_month' => 'Bulan ini',
            'custom' => $from.' – '.$to,
            default => 'Semua',
        };
    }

    private function applyLeadStageFilter(Builder $query, string|array $stages): void
    {
        $utjStatuses = ['utj', 'slik_check', 'slik_rejected', 'akad'];
        $legacy = function (Builder $q, string $stage) use ($utjStatuses): void {
            match ($stage) {
                'utj' => $q->where(fn (Builder $inner) => $inner->whereNotNull('utj_at')->orWhereIn('current_status', $utjStatuses)),
                'survey' => $q->whereNotNull('surveyed_at')->whereNull('utj_at')->whereNotIn('current_status', $utjStatuses),
                'tatap_muka' => $q->whereNotNull('met_at')->whereNull('surveyed_at')->whereNull('utj_at')->whereNotIn('current_status', $utjStatuses),
                'dihubungi' => $q->whereNotNull('contacted_at')->whereNull('met_at')->whereNull('surveyed_at')->whereNull('utj_at')->whereNotIn('current_status', $utjStatuses),
                default => $q->whereNull('contacted_at')->whereNull('met_at')->whereNull('surveyed_at')->whereNull('utj_at')->whereNotIn('current_status', $utjStatuses),
            };
        };

        $query->where(function (Builder $q) use ($stages, $legacy): void {
            foreach ((array) $stages as $stage) {
                $q->orWhere(function (Builder $stageQuery) use ($stage, $legacy): void {
                    $stageQuery->where('lead_stage', $stage)
                        ->orWhere(function (Builder $inner) use ($stage, $legacy): void {
                            $inner->where(fn (Builder $nullStage) => $nullStage->whereNull('lead_stage')->orWhere('lead_stage', ''));
                            $legacy($inner, $stage);
                        });
                });
            }
        });
    }

    private function submittedWeekdayStreak(int $userId): int
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $dates = SalesAgendaDaySubmission::query()
            ->where('owner_user_id', $userId)
            ->whereDate('scheduled_date', '<=', $today->toDateString())
            ->whereDate('scheduled_date', '>=', $today->subDays(90)->toDateString())
            ->pluck('scheduled_date')
            ->map(fn ($date): string => CarbonImmutable::parse($date)->toDateString())
            ->flip();

        $cursor = $today;
        while ($cursor->isWeekend()) {
            $cursor = $cursor->subDay();
        }
        if (! $dates->has($cursor->toDateString())) {
            do {
                $cursor = $cursor->subDay();
            } while ($cursor->isWeekend());
        }

        $streak = 0;
        while ($dates->has($cursor->toDateString())) {
            $streak++;
            do {
                $cursor = $cursor->subDay();
            } while ($cursor->isWeekend());
        }

        return $streak;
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

    public function show(Request $request, ContentItem $agenda)
    {
        $this->authorize('view', $agenda);
        $agenda->load(['branch', 'salesProject', 'evidence', 'tasks.creator', 'revisions.actor:id,name']);
        $canMutateEvidence = $this->evidenceAuthorization->canMutate($request->user(), $agenda);
        $deletableEvidenceIds = $agenda->evidence
            ->filter(fn ($evidence): bool => $canMutateEvidence
                && ! $evidence->purged_at
                && filled($evidence->storage_path)
                && Storage::disk('agenda_evidence')->exists($evidence->storage_path))
            ->map(fn ($evidence): int => (int) $evidence->getKey())
            ->values()
            ->all();
        $nextAgenda = null;

        if ($agenda->scheduled_date !== null && $agenda->owner_user_id !== null) {
            $currentDate = $agenda->scheduled_date->toDateString();
            $currentTime = $agenda->start_time ?: '00:00:00';
            $nextAgenda = ContentItem::query()
                ->where('item_type', 'agenda')
                ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
                ->where('owner_user_id', $agenda->owner_user_id)
                ->whereNotIn('status', ['done', 'cancelled', 'rescheduled'])
                ->where(function (Builder $query) use ($agenda, $currentDate, $currentTime): void {
                    $query->whereDate('scheduled_date', '>', $currentDate)
                        ->orWhere(function (Builder $sameDate) use ($agenda, $currentDate, $currentTime): void {
                            $sameDate->whereDate('scheduled_date', $currentDate)
                                ->where(function (Builder $sameDay) use ($agenda, $currentTime): void {
                                    $sameDay->whereRaw("COALESCE(start_time, '00:00:00') > ?", [$currentTime])
                                        ->orWhere(function (Builder $sameTime) use ($agenda, $currentTime): void {
                                            $sameTime->whereRaw("COALESCE(start_time, '00:00:00') = ?", [$currentTime])
                                                ->where('id', '>', $agenda->id);
                                        });
                                });
                        });
                })
                ->orderBy('scheduled_date')
                ->orderByRaw("COALESCE(start_time, '00:00:00')")
                ->orderBy('id')
                ->first(['id', 'title', 'scheduled_date', 'start_time']);
        }

        return view('crm.sales-pocketbook.sales-agenda-detail', compact('agenda', 'canMutateEvidence', 'deletableEvidenceIds', 'nextAgenda'));
    }

    public function store(StoreSalesAgendaRequest $request, SalesAgendaEvidenceUploadService $uploads)
    {
        $data = $request->validated();
        $owner = $this->agendaOwner($request, $data);
        $project = $this->agendaProject($request, $owner, $data);
        abort_unless($project, 422, 'Proyek utama belum ditentukan. Hubungi admin untuk menetapkan proyek sebelum membuat agenda.');
        $duration = $this->durationMinutes($data['start_time'], $data['end_time']);
        $scheduledDate = CarbonImmutable::parse($data['scheduled_date']);
        $summary = $this->receiptService->summarize($owner, $scheduledDate);
        $outsideSchedule = $summary['submitted'];
        $operationUuid = $data['operation_uuid'] ?? null;
        $operationPayloadHash = $operationUuid === null
            ? null
            : $this->createOperationPayloadHash($request, $owner, $project, $data, $duration);
        if ($operationUuid !== null) {
            $existing = ContentItem::query()->where('operation_uuid', $operationUuid)->first();
            if ($existing) {
                $this->assertCreateRetryMatches($existing, $request, $operationPayloadHash);

                return $this->successRedirect(
                    $request,
                    'Agenda sales berhasil ditambahkan.',
                    $data['scheduled_date'],
                    $owner->id,
                    $request->boolean('receipt_context'),
                );
            }
        }

        if (! $outsideSchedule) {
            try {
                $this->receiptService->assertTimeSlotAvailable($owner, $scheduledDate, $data['start_time'], $data['end_time']);
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['end_time' => $exception->getMessage()]);
            }
        }

        $prepared = $uploads->prepare($request->file('photos', []), 'photos');
        $result = filled($data['activity_result'] ?? null) ? $data['activity_result'] : null;

        $createdAgenda = null;
        try {
            DB::transaction(function () use ($request, $owner, $project, $data, $result, $prepared, $uploads, $duration, $outsideSchedule, $operationUuid, $operationPayloadHash, &$createdAgenda) {
                $agenda = ContentItem::create([
                    'branch_id' => $project->branch_id,
                    'project_name' => $project->project_name,
                    'sales_project_id' => $project->id,
                    'item_type' => 'agenda',
                    'visibility' => 'personal',
                    'title' => $data['title'],
                    'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
                    'sales_activity_category' => $data['sales_activity_category'],
                    'location' => $data['location'] ?? null,
                    'scheduled_date' => $data['scheduled_date'],
                    'start_time' => $data['start_time'] ?? null,
                    'end_time' => $data['end_time'] ?? null,
                    'duration_minutes' => $duration,
                    'is_outside_schedule' => $outsideSchedule,
                    'status' => $result ? 'done' : 'planned',
                    'completed_at' => $result ? now() : null,
                    'activity_result' => $result,
                    'owner_user_id' => $owner->id,
                    'created_by' => $request->user()->id,
                    'operation_uuid' => $operationUuid,
                    'operation_payload_hash' => $operationPayloadHash,
                ]);
                $agenda->assignees()->sync([$owner->id]);
                if ($result) {
                    $agenda->logActivity('agenda_result_recorded', ['status' => 'done']);
                }
                $uploads->persist($agenda, $prepared, $request->user());
                $createdAgenda = $agenda;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $uploads->cleanup($prepared);

            if ($operationUuid === null || ! $this->isOperationUuidViolation($exception)) {
                throw $exception;
            }

            $existing = ContentItem::query()->where('operation_uuid', $operationUuid)->first();
            if (! $existing) {
                throw $exception;
            }

            $this->assertCreateRetryMatches($existing, $request, $operationPayloadHash);
        } catch (\Throwable $exception) {
            $uploads->cleanup($prepared);
            throw $exception;
        }

        if ($createdAgenda !== null && (int) $request->user()->id !== (int) $owner->id) {
            $timeRange = ($data['start_time'] ?? null) && ($data['end_time'] ?? null)
                ? str_replace(':', '.', substr((string) $data['start_time'], 0, 5)).'–'.str_replace(':', '.', substr((string) $data['end_time'], 0, 5))
                : 'fleksibel';
            UserNotification::create([
                'user_id' => $owner->id,
                'type' => 'coordinator_agenda_added',
                'title' => 'Kegiatan baru dari koordinator',
                'message' => $request->user()->name.' menambahkan kegiatan '.$data['title'].' '.$timeRange,
                'action_url' => route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => $data['scheduled_date']]),
                'related_type' => 'content_item',
                'related_id' => $createdAgenda->id,
                'actor_user_id' => $request->user()->id,
                'data' => ['agenda_id' => $createdAgenda->id, 'coordinator_user_id' => $request->user()->id],
            ]);
        }

        return $this->successRedirect(
            $request,
            'Agenda sales berhasil ditambahkan.',
            $data['scheduled_date'],
            $owner->id,
            $request->boolean('receipt_context'),
        );
    }

    private function createOperationPayloadHash(
        Request $request,
        User $owner,
        LeadMaster $project,
        array $data,
        int $duration,
    ): string {
        $photos = array_map(
            static fn ($file): string|false => hash_file('sha256', $file->getRealPath()),
            $request->file('photos', []),
        );
        $payload = [
            'actor_id' => (int) $request->user()->id,
            'owner_user_id' => (int) $owner->id,
            'branch_id' => (int) $project->branch_id,
            'sales_project_id' => (int) $project->id,
            'title' => $data['title'],
            'sales_activity_category' => $data['sales_activity_category'],
            'location' => $data['location'] ?? null,
            'scheduled_date' => $data['scheduled_date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_minutes' => $duration,
            'activity_result' => filled($data['activity_result'] ?? null) ? $data['activity_result'] : null,
            'photos' => $photos,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function assertCreateRetryMatches(
        ContentItem $existing,
        Request $request,
        string $operationPayloadHash,
    ): void {
        $matches = $existing->item_type === 'agenda'
            && $existing->agenda_type === ContentItem::SALES_AGENDA_TYPE
            && (int) $existing->created_by === (int) $request->user()->id
            && filled($existing->operation_payload_hash)
            && hash_equals($existing->operation_payload_hash, $operationPayloadHash);

        if (! $matches) {
            throw ValidationException::withMessages([
                'operation_uuid' => 'Identitas pengiriman ini sudah digunakan untuk data agenda yang berbeda. Muat ulang formulir lalu coba kembali.',
            ]);
        }
    }

    private function isOperationUuidViolation(UniqueConstraintViolationException $exception): bool
    {
        if ($exception->index === 'content_items_operation_uuid_unique') {
            return true;
        }

        $columns = array_map(
            static fn (string $column): string => Str::afterLast($column, '.'),
            $exception->columns,
        );

        return $columns === ['operation_uuid'];
    }

    public function submit(Request $request)
    {
        abort_unless($request->user()->isSales(), 403);
        $data = $request->validate([
            'scheduled_date' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            $this->receiptService->submit(
                $request->user(),
                CarbonImmutable::createFromFormat('Y-m-d', $data['scheduled_date'], config('app.timezone')),
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'scheduled_date' => $exception->getMessage(),
            ]);
        }

        return $this->successRedirect($request, 'Rencana terkirim ke koordinator.', $data['scheduled_date']);
    }

    public function update(CompleteSalesAgendaRequest $request, ContentItem $agenda)
    {
        $this->authorizeAgenda($request, $agenda);
        // WP-2.27 G7: koordinator/atasan tidak pernah mengisi hasil/foto agenda.
        // Pengecualian hanya grant edit khusus per subjek (BR-53).
        if (! $request->user()->isSales()
            && ! $this->coordinatorMonitoring->hasAgendaEditGrant($request->user(), $agenda)) {
            abort(403, 'Atasan tidak mengisi hasil kegiatan. Hasil dan bukti diisi Sales.');
        }
        $data = $request->validated();
        $result = $this->optimisticLock->execute($request, $agenda, $data['expected_updated_at'], function (ContentItem $current) use ($request, $data) {
            $this->authorizeAgenda($request, $current);
            abort_if(in_array($current->status, ['cancelled', 'rescheduled'], true), 422, 'Agenda ini tidak dapat diselesaikan.');
            SalesAgendaEvidenceRules::assertCompletionEvidence($current);
            $current->update([
                'activity_result' => $data['activity_result'],
                'status' => 'done',
                'completed_at' => $current->completed_at ?? now(),
                'updated_by' => $request->user()->id,
            ]);
            $current->logActivity('agenda_result_recorded', ['status' => 'done']);

            return $current;
        });

        return $result instanceof Response
            ? $result
            : $this->successRedirect($request, 'Hasil agenda berhasil disimpan.', $agenda->scheduled_date?->toDateString(), $agenda->owner_user_id);
    }

    public function updateSubmittedPlan(UpdateSubmittedSalesAgendaRequest $request, ContentItem $agenda): RedirectResponse|Response
    {
        $this->authorizeAgenda($request, $agenda);
        $data = $request->validated();

        try {
            $result = $this->optimisticLock->execute(
                $request,
                $agenda,
                $data['expected_updated_at'],
                fn (ContentItem $current): ContentItem => $this->receiptService->updateSubmitted($request->user(), $current, $data),
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['agenda' => $exception->getMessage()]);
        }

        if ($result instanceof Response) {
            return $result;
        }

        $message = $result->submitted_remaining_minutes > 0
            ? 'Agenda terkirim berhasil diperbarui. Rencana kurang '.$result->submitted_remaining_minutes.' menit.'
            : 'Agenda terkirim berhasil diperbarui.';

        return $this->successRedirect($request, $message, $agenda->scheduled_date?->toDateString(), $agenda->owner_user_id);
    }

    public function updatePlan(UpdateSalesAgendaPlanRequest $request, ContentItem $agenda): RedirectResponse|Response
    {
        $this->authorizeAgenda($request, $agenda);
        $data = $request->validated();

        try {
            $result = $this->optimisticLock->execute(
                $request,
                $agenda,
                $data['expected_updated_at'],
                fn (ContentItem $current): ContentItem => $this->receiptService->updateDraft($request->user(), $current, $data),
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['end_time' => $exception->getMessage()]);
        }

        return $result instanceof Response
            ? $result
            : $this->successRedirect($request, 'Rencana agenda berhasil diperbarui.', $agenda->scheduled_date?->toDateString(), $agenda->owner_user_id);
    }

    public function deletePlan(DeleteSalesAgendaPlanRequest $request, ContentItem $agenda): RedirectResponse|Response
    {
        // WP-2.27 G7: koordinator hanya menghapus kegiatan buatannya sendiri
        // lewat canManageAgenda; sales tetap lewat policy deleteSalesAgendaPlan.
        if ($request->user()->isSales()) {
            $this->authorize('deleteSalesAgendaPlan', $agenda);
        } else {
            $this->authorizeAgenda($request, $agenda);
        }
        $data = $request->validated();

        try {
            $result = $this->optimisticLock->execute(
                $request,
                $agenda,
                $data['expected_updated_at'],
                function (ContentItem $current) use ($request, $data): bool {
                    return $this->receiptService->deleteDraft($request->user(), $current, $data['reason'] ?? null);
                },
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['agenda' => $exception->getMessage()]);
        }

        return $result instanceof Response
            ? $result
            : $this->successRedirect(
                $request,
                $result ? 'Agenda berhasil dibatalkan.' : 'Rencana agenda berhasil dihapus.',
                $agenda->scheduled_date?->toDateString(),
                $agenda->owner_user_id,
            );
    }

    public function reschedule(RescheduleSalesAgendaRequest $request, ContentItem $agenda)
    {
        $this->authorizeAgenda($request, $agenda);
        $data = $request->validated();
        $scheduledDate = CarbonImmutable::parse($agenda->scheduled_date);
        abort_unless(CarbonImmutable::parse($data['scheduled_date'])->isSameDay($scheduledDate->addDay()), 422, 'Agenda hanya dapat ditunda ke hari berikutnya.');

        $result = $this->optimisticLock->execute($request, $agenda, $data['expected_updated_at'], fn (ContentItem $current) => $this->receiptService->deferToNextDayLocked($request->user(), $current));

        return $result instanceof Response
            ? $result
            : $this->successRedirect($request, 'Agenda berhasil ditunda ke hari berikutnya.', $agenda->scheduled_date?->toDateString(), $agenda->owner_user_id);
    }

    private function authorizeAgenda(Request $request, ContentItem $agenda): void
    {
        abort_unless($agenda->item_type === 'agenda' && $agenda->agenda_type === ContentItem::SALES_AGENDA_TYPE, 404);

        if ($request->user()->isSales()) {
            $this->authorize('updateSalesAgenda', $agenda);

            return;
        }

        abort_unless($this->fallback->isLeader($request->user())
            && $this->coordinatorMonitoring->canManageAgenda($request->user(), $agenda), 403);
    }

    private function agendaOwner(Request $request, array $data): User
    {
        if ($request->user()->isSales()) {
            return $request->user();
        }

        $owner = User::query()->findOrFail((int) $data['sales_user_id']);
        abort_unless($this->fallback->canActFor($request->user(), $owner), 403);

        return $owner;
    }

    private function agendaProject(Request $request, User $owner, array $data): ?LeadMaster
    {
        if (! $request->user()->isSales()) {
            $project = $this->projectResolver->resolveAssigned($owner, (int) $data['project_id'], $data['scheduled_date']);
            abort_unless($project && $this->workspaceAccess->canAccessProject($request->user(), $project), 403);

            return $project;
        }

        return $this->projectResolver->resolve($owner, $data['scheduled_date']);
    }

    private function successRedirect(Request $request, string $message, ?string $workDate = null, ?int $salesId = null, bool $resumeReceipt = false): RedirectResponse
    {
        if (! $request->user()->isSales()) {
            abort_unless($salesId && filled($workDate), 422);

            return redirect()->route('sales-pocketbook.index', [
                'tab' => 'today',
                'view' => 'detail',
                'sales_id' => $salesId,
                'detail_date' => $workDate,
            ])->with('success', $message);
        }

        $query = filled($workDate) ? ['work_date' => $workDate] : [];
        if ($resumeReceipt) {
            $query['resume_receipt'] = '1';
        }

        return redirect()->route('sales-agendas.index', $query)->with('success', $message);
    }

    private function durationMinutes(string $startTime, string $endTime): int
    {
        $start = CarbonImmutable::createFromFormat('H:i', $startTime);
        $end = CarbonImmutable::createFromFormat('H:i', $endTime);

        return $start->diffInMinutes($end);
    }
}
