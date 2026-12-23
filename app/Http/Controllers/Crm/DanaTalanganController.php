<?php

namespace App\Http\Controllers\Crm;

use App\Exports\DanaTalanganExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Crm\Traits\BulkOperations;
use App\Http\Controllers\Crm\Traits\Exportable;
use App\Http\Controllers\Crm\Traits\FilterableBranch;
use App\Http\Controllers\Crm\Traits\Importable;
use App\Http\Controllers\Crm\Traits\RedirectsShowToEdit;
use App\Http\Requests\Crm\StoreDanaTalanganRequest;
use App\Http\Requests\Crm\UpdateDanaTalanganRequest;
use App\Imports\DanaTalanganImport;
use App\Models\Branch;
use App\Models\ConsumerApplication;
use App\Models\DanaTalangan;
use App\Models\DanaTalanganBridgeSetting;
use App\Models\DanaTalanganReconciliationItem;
use App\Models\DanaTalanganSyncStatus;
use App\Models\Kavling;
use App\Models\LeadMaster;
use App\Models\User;
use App\Services\CollaborationNotificationService;
use App\Services\DanaTalanganBridgeModeService;
use App\Services\DanaTalanganBridgeService;
use App\Services\DanaTalanganOptionService;
use App\Services\DanaTalanganPaymentService;
use App\Services\DanaTalanganReportService;
use App\Services\DanaTalanganService;
use App\Services\OptimisticLockService;
use App\Services\OrganizationScopeService;
use App\Services\PresenceService;
use App\Services\SyncResponseService;
use App\Services\WorkspaceAccessService;
use App\Support\DanaTalanganMoney;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DanaTalanganController extends Controller
{
    use BulkOperations;
    use Exportable;
    use FilterableBranch;
    use Importable { importStore as private traitImportStore; }
    use RedirectsShowToEdit;

    protected string $showEditRoute = 'dana-talangan.edit';

    protected string $showEditParam = 'dana_talangan';

    protected string $exportClass = DanaTalanganExport::class;

    protected string $importView = 'crm.dana-talangan.import';

    protected string $importClass = DanaTalanganImport::class;

    protected string $importScopeModule = 'bridge_fund';

    protected array $importPreservedParams = ['branch_id', 'project_name', 'status'];

    protected string $importErrorRoute = 'dana-talangan.import';

    protected string $importSuccessRoute = 'dana-talangan.index';

    protected string $bulkModel = DanaTalangan::class;

    protected string $bulkLabel = 'data dana talangan';

    protected array $bulkStatusOptions = ['belum_ditentukan', 'sanggup', 'tidak_sanggup', 'lunas'];

    protected string $bulkDefaultStatus = 'sanggup';

    protected string $bulkRedirectRoute = 'dana-talangan.index';

    protected array $bulkRedirectParams = ['branch_id', 'project_name', 'marketing', 'status', 'search', 'filter_mode', 'date_from', 'date_to', 'month_from', 'month_to'];

    public function __construct(
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly OptimisticLockService $optimisticLock,
        private readonly CollaborationNotificationService $notifications,
        private readonly PresenceService $presence,
        private readonly SyncResponseService $syncResponses,
        private readonly OrganizationScopeService $organizationScope,
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->can('viewAny', DanaTalangan::class), 403);
        $allowedBranchIds = $this->organizationScope->branchIds($user, 'bridge_fund');
        $allowedProjectIds = $this->organizationScope->projectIds($user, 'bridge_fund');
        $selectedBranchId = $request->filled('branch_id') ? $request->integer('branch_id') : null;
        abort_if($selectedBranchId && ! in_array($selectedBranchId, $allowedBranchIds, true), 403);
        $selectedProject = $request->get('project_name');
        $selectedMarketing = trim((string) $request->get('marketing'));
        $selectedStatus = $request->get('status');
        [$filterMode, $dateFrom, $dateTo, $monthFrom, $monthTo, $rangeStart, $rangeEnd] = $this->resolveDateRange($request);

        $branches = Branch::where('is_active', true)->whereIn('id', $allowedBranchIds)->orderBy('name')->get();
        $projects = LeadMaster::where('is_active', true)->whereIn('branch_id', $allowedBranchIds)
            ->when($this->organizationScope->requiresProjectScope($user, 'bridge_fund'), fn ($query) => $query->whereIn('id', $allowedProjectIds))
            ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId))->orderBy('project_name')->get();
        $formProjects = LeadMaster::where('is_active', true)
            ->whereNotNull('branch_id')
            ->whereIn('branch_id', $allowedBranchIds)
            ->when($this->organizationScope->requiresProjectScope($user, 'bridge_fund', 'manage'), fn ($query) => $query->whereIn('id', $this->organizationScope->projectIds($user, 'bridge_fund', 'manage')))
            ->orderBy('project_name')
            ->get(['id', 'project_name', 'branch_id']);
        $syncedProjectNames = DanaTalangan::query()->visibleTo($user)
            ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId))
            ->whereNotNull('project_name')
            ->distinct()
            ->pluck('project_name');
        $projectOptions = $projects->pluck('project_name')->merge($syncedProjectNames)->filter()->unique()->sort()->values();
        $marketingOptions = DanaTalangan::query()->visibleTo($user)
            ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId))
            ->when($selectedProject, fn ($query) => $query->where('project_name', $selectedProject))
            ->whereNotNull('nama_marketing')
            ->where('nama_marketing', '<>', '')
            ->distinct()
            ->orderBy('nama_marketing')
            ->pluck('nama_marketing');
        $query = DanaTalangan::with(['branch', 'creator'])->visibleTo($user)
            ->withCount('comments')
            ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId));

        if ($rangeStart) {
            $query->whereDate('tanggal', '>=', $rangeStart);
        }
        if ($rangeEnd) {
            $query->whereDate('tanggal', '<=', $rangeEnd);
        }

        $query->when($selectedProject, fn ($q) => $q->where('project_name', $selectedProject));
        $query->when($selectedMarketing !== '', fn ($q) => $q->where('nama_marketing', $selectedMarketing));
        $this->applyStatusFilter($query, $selectedStatus);
        $search = trim((string) $request->get('search'));
        $query->when($search !== '', fn ($q) => $q->whereRaw('LOWER(nama_konsumen) LIKE ?', ['%'.mb_strtolower($search).'%']));

        $summaryQuery = DanaTalangan::query()->visibleTo($user)
            ->when($selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
            ->when($rangeStart, fn ($q) => $q->whereDate('tanggal', '>=', $rangeStart))
            ->when($rangeEnd, fn ($q) => $q->whereDate('tanggal', '<=', $rangeEnd))
            ->when($selectedProject, fn ($q) => $q->where('project_name', $selectedProject))
            ->when($selectedMarketing !== '', fn ($q) => $q->where('nama_marketing', $selectedMarketing))
            ->when($search !== '', fn ($q) => $q->whereRaw('LOWER(nama_konsumen) LIKE ?', ['%'.mb_strtolower($search).'%']));
        $this->applyStatusFilter($summaryQuery, $selectedStatus);
        $statusCounts = (clone $summaryQuery)
            ->selectRaw("COALESCE(NULLIF(status, ''), 'belum_ditentukan') as status, COUNT(*) as total")
            ->groupBy('status')
            ->pluck('total', 'status');
        $nominal = DanaTalanganMoney::sum((clone $summaryQuery)->pluck('nominal'));
        $upcomingCommitments = (clone $summaryQuery)->whereDate('tgl_komitmen', '>=', Carbon::today())->count();
        $overdueCommitments = (clone $summaryQuery)->whereDate('tgl_komitmen', '<', Carbon::today())->count();
        $summary = [
            'total' => (int) $statusCounts->sum(),
            'nominal' => $nominal,
            'sanggup' => (int) ($statusCounts['sanggup'] ?? 0),
            'tidak_sanggup' => (int) ($statusCounts['tidak_sanggup'] ?? 0),
            'lunas' => (int) ($statusCounts['lunas'] ?? 0),
            'belum_ditentukan' => (int) ($statusCounts['belum_ditentukan'] ?? 0),
            'upcoming_commitments' => $upcomingCommitments,
            'overdue_commitments' => $overdueCommitments,
        ];

        $trackingSummary = collect();
        if ($search !== '') {
            $trackingRecords = DanaTalangan::query()->visibleTo($user)
                ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId))
                ->whereRaw('LOWER(nama_konsumen) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orderBy('tanggal')
                ->get(['nama_konsumen', 'tanggal']);
            $trackingSummary = $trackingRecords
                ->groupBy(fn ($record) => mb_strtolower(preg_replace('/\s+/', ' ', trim($record->nama_konsumen))))
                ->map(function ($group) use ($rangeStart, $rangeEnd) {
                    $withinRange = $group->filter(function ($record) use ($rangeStart, $rangeEnd) {
                        $date = $record->tanggal->format('Y-m-d');

                        return (! $rangeStart || $date >= $rangeStart) && (! $rangeEnd || $date <= $rangeEnd);
                    })->count();

                    return [
                        'name' => $group->first()->nama_konsumen,
                        'total' => $group->count(),
                        'within_range' => $withinRange,
                    ];
                })->values();
        }

        $sortField = $request->get('sort', 'tanggal');
        $sortDir = $request->get('dir', 'desc');
        $allowedSorts = ['tanggal', 'nama_konsumen', 'kav', 'project_name', 'nominal', 'pekerjaan', 'status_perkawinan', 'umur', 'nama_marketing', 'tgl_komitmen', 'status'];
        if (! in_array($sortField, $allowedSorts)) {
            $sortField = 'tanggal';
        }
        if (! in_array($sortDir, ['asc', 'desc'])) {
            $sortDir = 'desc';
        }

        $perPage = $request->get('per_page', '15');
        if ($perPage === 'all') {
            $records = $query->orderBy($sortField, $sortDir)->get();
        } else {
            $records = $query->orderBy($sortField, $sortDir)->paginate((int) $perPage)->withQueryString();
        }

        foreach ($records as $record) {
            $record->setAttribute('payment_summary', app(DanaTalanganPaymentService::class)->summary($record));
        }

        $spreadsheetId = config('services.google_sheets.dana_talangan_spreadsheet_id');
        $syncStatus = DanaTalanganSyncStatus::where('spreadsheet_id', $spreadsheetId)->first();
        $bridgeSetting = DanaTalanganBridgeSetting::where('spreadsheet_id', $spreadsheetId)->first();
        $canReview = $user->can('manageAll', DanaTalangan::class);
        $canSync = $canReview && config('oasis.spreadsheet_sync_enabled') && config('services.google_sheets.dana_talangan_bridge_enabled') && $bridgeSetting?->mode?->pullEnabled();
        $canManage = $user->can('create', DanaTalangan::class);
        $canExport = $user->hasPermission('bridge_fund.export')
            && $user->hasScopedPermission('bridge_fund', 'export')
            && $allowedBranchIds !== [];
        $openReconciliationCount = $canReview ? DanaTalanganReconciliationItem::where('status', 'open')->count() : 0;

        $marketingSuggestionsByProject = $this->marketingSuggestionsByProject($formProjects);
        $branchCodes = $this->branchCodes($branches);
        $idTransaksiCounts = $this->idTransaksiCounts();

        return view('crm.dana-talangan.index', compact('records', 'branches', 'projects', 'formProjects', 'projectOptions', 'marketingOptions', 'marketingSuggestionsByProject', 'branchCodes', 'idTransaksiCounts', 'selectedBranchId', 'selectedProject', 'selectedMarketing', 'selectedStatus', 'sortField', 'sortDir', 'perPage', 'syncStatus', 'bridgeSetting', 'search', 'trackingSummary', 'filterMode', 'dateFrom', 'dateTo', 'monthFrom', 'monthTo', 'canSync', 'canManage', 'canExport', 'canReview', 'openReconciliationCount', 'summary'));
    }

    public function create()
    {
        $user = Auth::user();
        abort_unless($user->can('create', DanaTalangan::class), 403);
        $allowedBranchIds = $this->organizationScope->branchIds($user, 'bridge_fund', 'manage');
        $branches = Branch::where('is_active', true)->whereIn('id', $allowedBranchIds)->orderBy('name')->get();

        $projects = LeadMaster::where('is_active', true)
            ->whereIn('branch_id', $allowedBranchIds)
            ->when($this->organizationScope->requiresProjectScope($user, 'bridge_fund', 'manage'), fn ($query) => $query->whereIn('id', $this->organizationScope->projectIds($user, 'bridge_fund', 'manage')))
            ->orderBy('project_name')->get();

        $marketingSuggestionsByProject = $this->marketingSuggestionsByProject($projects);
        $branchCodes = $this->branchCodes($branches);
        $idTransaksiCounts = $this->idTransaksiCounts();

        return view('crm.dana-talangan.create', compact('branches', 'projects', 'marketingSuggestionsByProject', 'branchCodes', 'idTransaksiCounts'));
    }

    public function store(StoreDanaTalanganRequest $request, DanaTalanganService $service)
    {
        $user = Auth::user();
        abort_unless($user->can('create', DanaTalangan::class), 403);
        $data = $request->validated();
        $data['branch_id'] ??= $this->workspaceAccess->resolveRequestedBranch($user, null)?->id;
        [$project, $projectIssue] = $service->resolveProjectWithIssue($data['project_name'], (int) $data['branch_id']);
        if ($project === null) {
            return back()->withInput()->withErrors(['project_name' => $this->projectIssueMessage($projectIssue)]);
        }
        $data['project_id'] = $project->id;
        $data['project_name'] = $project->project_name;
        $this->applyConsumerSelection($data, $user);
        $branch = Branch::findOrFail($project->branch_id);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $branch->id, (int) $project->id), 403);
        abort_unless($this->workspaceAccess->canEditBranch($user, $branch), 403);
        $this->applyManualKav($data, (int) $project->id);
        if (blank($data['consumer_application_id'] ?? null)) {
            // WP-2.35: ID transaksi dibuat server; isian form tidak diterima.
            unset($data['id_transaksi']);
        }
        $this->applyStatusKawin($data);

        $data['pinjam_nama'] = $request->boolean('pinjam_nama');
        $data['konfirmasi_keuangan'] = $request->boolean('konfirmasi_keuangan');
        $service->create($data, $user);

        return redirect()->route('dana-talangan.index')
            ->with(config('services.google_sheets.dana_talangan_bridge_enabled') && app(DanaTalanganBridgeModeService::class)->isPushEnabled() ? 'success' : 'success', config('services.google_sheets.dana_talangan_bridge_enabled') && app(DanaTalanganBridgeModeService::class)->isPushEnabled() ? 'Data dana talangan berhasil ditambahkan.' : 'Data dana talangan berhasil ditambahkan.');
    }

    public function edit(DanaTalangan $danaTalangan)
    {
        $user = Auth::user();
        abort_unless($user->can('update', $danaTalangan), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $danaTalangan->branch_id, $danaTalangan->project_id ? (int) $danaTalangan->project_id : null), 403);
        abort_unless($this->workspaceAccess->canEditBranch($user, $danaTalangan->branch_id), 403);

        $allowedBranchIds = $this->organizationScope->branchIds($user, 'bridge_fund', 'manage');
        $branches = Branch::where('is_active', true)->whereIn('id', $allowedBranchIds)->orderBy('name')->get();
        $projects = LeadMaster::where('is_active', true)
            ->whereIn('branch_id', $allowedBranchIds)
            ->when($this->organizationScope->requiresProjectScope($user, 'bridge_fund', 'manage'), fn ($query) => $query->whereIn('id', $this->organizationScope->projectIds($user, 'bridge_fund', 'manage')))
            ->orderBy('project_name')->get();

        $record = $danaTalangan;

        $marketingSuggestionsByProject = $this->marketingSuggestionsByProject($projects);
        $branchCodes = $this->branchCodes($branches);
        $idTransaksiCounts = $this->idTransaksiCounts();

        return view('crm.dana-talangan.edit', compact('record', 'branches', 'projects', 'marketingSuggestionsByProject', 'branchCodes', 'idTransaksiCounts'));
    }

    public function update(UpdateDanaTalanganRequest $request, DanaTalangan $danaTalangan, DanaTalanganService $service)
    {
        $user = Auth::user();
        abort_unless($user->can('update', $danaTalangan), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $danaTalangan->branch_id, $danaTalangan->project_id ? (int) $danaTalangan->project_id : null), 403);
        $data = $request->validated();
        if (! $this->optimisticLock->matches($danaTalangan, $data['expected_updated_at'] ?? null)) {
            return $this->optimisticLock->conflict($request, $danaTalangan, $data['expected_updated_at'] ?? null);
        }
        unset($data['expected_updated_at']);
        $data['branch_id'] ??= $danaTalangan->branch_id;

        [$project, $projectIssue] = $service->resolveProjectWithIssue($data['project_name'], (int) $data['branch_id']);
        if ($project === null) {
            return back()->withInput()->withErrors(['project_name' => $this->projectIssueMessage($projectIssue)]);
        }
        $data['branch_id'] = $project->branch_id;
        $data['project_id'] = $project->id;
        $data['project_name'] = $project->project_name;
        $this->applyConsumerSelection($data, $user);
        $branch = Branch::findOrFail($project->branch_id);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $branch->id, (int) $project->id), 403);
        abort_unless($this->workspaceAccess->canEditBranch($user, $branch), 403);
        $this->applyManualKav($data, (int) $project->id);
        // WP-2.35: ID transaksi tidak pernah berubah lewat edit.
        $data['id_transaksi'] = $danaTalangan->id_transaksi;
        $this->applyStatusKawin($data);

        $data['pinjam_nama'] = $request->boolean('pinjam_nama');
        $data['konfirmasi_keuangan'] = $request->boolean('konfirmasi_keuangan');
        $data['updated_by'] = $user->id;
        if (array_key_exists('status', $data) && $data['status'] !== $danaTalangan->getOriginal('status')) {
            $data['status_auto_lunas'] = false;
            $data['status_before_auto_lunas'] = null;
        }

        $result = $this->optimisticLock->execute($request, $danaTalangan, $request->input('expected_updated_at'), function (DanaTalangan $current) use ($data) {
            $current->update($data);

            return $current->fresh();
        });
        if ($result instanceof Response) {
            return $result;
        }
        $danaTalangan = $result;
        $service->updated($danaTalangan, $user);
        $this->notifications->recordUpdated($danaTalangan, $user, route('dana-talangan.edit', $danaTalangan));
        $this->presence->clearEditing($user, $danaTalangan, $request->input('presence_session_key'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Data dana talangan berhasil diperbarui.',
                'reload_url' => route('dana-talangan.index'),
                'updated_at' => $this->optimisticLock->token($danaTalangan->fresh()),
            ]);
        }

        return redirect()->route('dana-talangan.index')
            ->with('success', 'Data dana talangan berhasil diperbarui.');
    }

    public function report(Request $request, DanaTalanganReportService $service): Response|JsonResponse
    {
        $user = Auth::user();
        abort_unless($user->hasPermission('bridge_fund.view'), 403);
        [$branchId, $projectId, $from, $to] = $this->reportFilters($request, $user);
        $report = $service->report($user, $branchId, $projectId, $from, $to);

        if ($request->expectsJson()) {
            return response()->json($report);
        }

        $branches = Branch::query()->whereIn('id', $this->organizationScope->branchIds($user, 'bridge_fund', 'view'))->orderBy('name')->get();
        $projects = LeadMaster::query()->whereIn('id', $this->organizationScope->projectIds($user, 'bridge_fund', 'view'))->where('is_active', true)->orderBy('project_name')->get();

        return response()->view('crm.dana-talangan.report', compact('report', 'branches', 'projects', 'branchId', 'projectId', 'from', 'to'));
    }

    public function exportReport(Request $request, DanaTalanganReportService $service): BinaryFileResponse
    {
        $user = Auth::user();
        abort_unless($user->hasPermission('bridge_fund.export'), 403);
        [$branchId, $projectId, $from, $to] = $this->reportFilters($request, $user);
        $report = $service->report($user, $branchId, $projectId, $from, $to);
        $filename = 'laporan-dana-talangan-'.now()->format('Ymd-His').'.xlsx';

        return DanaTalanganExport::summaryToBrowser($report, $filename);
    }

    /** @return array{0:?int,1:?int,2:Carbon,3:Carbon} */
    private function reportFilters(Request $request, User $user): array
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $projectId = isset($data['project_id']) ? (int) $data['project_id'] : null;
        $this->assertReportScope($user, $branchId, $projectId);

        return [$branchId, $projectId, Carbon::parse($data['from'] ?? now()->startOfMonth()->toDateString())->startOfDay(), Carbon::parse($data['to'] ?? now()->toDateString())->endOfDay()];
    }

    private function assertReportScope(User $user, ?int $branchId, ?int $projectId): void
    {
        if ($branchId !== null && ! in_array($branchId, $this->organizationScope->branchIds($user, 'bridge_fund', 'view'), true)) {
            abort(403);
        }
        if ($projectId !== null && ! in_array($projectId, $this->organizationScope->projectIds($user, 'bridge_fund', 'view'), true)) {
            abort(403);
        }
    }

    public function export(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->hasPermission('bridge_fund.export'), 403);
        $allowedBranchIds = $this->organizationScope->branchIds($user, 'bridge_fund', 'export');
        $selectedBranchId = $request->integer('branch_id') ?: null;
        abort_if($selectedBranchId && ! in_array($selectedBranchId, $allowedBranchIds, true), 403);
        $query = DanaTalangan::with(['branch', 'creator'])->visibleTo($user, 'export')
            ->when($selectedBranchId, fn ($query) => $query->where('branch_id', $selectedBranchId));

        $query->when($request->get('project_name'), fn ($q, $v) => $q->where('project_name', $v));
        $query->when(trim((string) $request->get('marketing')) !== '', fn ($q) => $q->where('nama_marketing', trim((string) $request->get('marketing'))));
        $this->applyStatusFilter($query, $request->get('status'));
        $query->when(trim((string) $request->get('search')) !== '', fn ($q) => $q->whereRaw(
            'LOWER(nama_konsumen) LIKE ?',
            ['%'.mb_strtolower(trim((string) $request->get('search'))).'%']
        ));
        [, , , , , $rangeStart, $rangeEnd] = $this->resolveDateRange($request);
        if ($rangeStart) {
            $query->whereDate('tanggal', '>=', $rangeStart);
        }
        if ($rangeEnd) {
            $query->whereDate('tanggal', '<=', $rangeEnd);
        }

        $records = $query->latest('tanggal')->get();

        $filename = 'dana-talangan-'.now()->format('Y-m-d').'.xlsx';

        return DanaTalanganExport::toBrowser($records, $filename);
    }

    public function detail(DanaTalangan $danaTalangan)
    {
        $user = Auth::user();
        abort_unless($user->can('view', $danaTalangan), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'view', (int) $danaTalangan->branch_id, $danaTalangan->project_id ? (int) $danaTalangan->project_id : null), 403);

        $danaTalangan->load(['creator', 'payments' => fn ($query) => $query->latest('paid_at')])->loadCount('comments');
        $danaTalangan->setAttribute('payment_summary', app(DanaTalanganPaymentService::class)->summary($danaTalangan));
        $danaTalangan->setAttribute('can_update', $user->can('update', $danaTalangan));

        return response()->json($danaTalangan);
    }

    public function destroy(DanaTalangan $danaTalangan, DanaTalanganService $service)
    {
        $user = Auth::user();
        abort_unless($user->can('delete', $danaTalangan), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $danaTalangan->branch_id, $danaTalangan->project_id ? (int) $danaTalangan->project_id : null), 403);
        abort_unless($this->workspaceAccess->canEditBranch($user, $danaTalangan->branch_id), 403);

        try {
            $service->delete($danaTalangan, $user);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', $exception instanceof \DomainException
                ? $exception->getMessage()
                : 'Data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti.');
        }

        return redirect()->route('dana-talangan.index', array_filter(request()->only($this->bulkRedirectParams)))
            ->with('success', 'Data dana talangan berhasil dihapus.');
    }

    public function sync(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->can('manageAll', DanaTalangan::class), 403);
        try {
            $result = app(DanaTalanganBridgeService::class)->pull($user);
        } catch (Throwable $exception) {
            report($exception);
            $result = ['ok' => false, 'message' => 'Layanan sinkronisasi global tidak dapat dijalankan.', 'summary' => []];
        }
        if (($result['status'] ?? null) === 'disabled') {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'status' => 'disabled', 'message' => 'Mode bridge Dana Talangan belum bidirectional.'], 422);
            }

            return back()->with('warning', 'Mode bridge Dana Talangan belum bidirectional.');
        }
        $status = DanaTalanganSyncStatus::with('initiator')->where('spreadsheet_id', config('services.google_sheets.dana_talangan_spreadsheet_id'))->first();
        $payload = $this->syncResponses->make('dana-talangan', ['type' => 'global', 'id' => null, 'name' => 'Global'], $status, $result);
        $payload['status_url'] = route('dana-talangan.sync-status');
        if (($result['code'] ?? null) !== 'sync_already_running') {
            $this->notifications->syncResult($user, 'Dana Talangan', 'Global', $result, route('dana-talangan.index'));
            if (! ($result['ok'] ?? false)) {
                $this->notifications->criticalGlobalSyncFailure($user, 'Dana Talangan', route('dana-talangan.index'));
            }
        }
        if (! $result['ok']) {
            if ($request->expectsJson()) {
                return response()->json($payload, ($result['code'] ?? null) === 'sync_already_running' ? 409 : 422);
            }

            return back()->with('error', $payload['message']);
        }

        $summary = $result['summary'];
        $warningCount = count($summary['warnings'] ?? []);
        $warningText = $warningCount > 0 ? " {$warningCount} peringatan perlu diperiksa." : '';

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return back()->with($warningCount > 0 || ($summary['unresolved'] ?? 0) > 0 ? 'warning' : 'success', 'Sync selesai: '.($summary['updated'] ?? 0).' diperbarui, '.($summary['unresolved'] ?? 0).' perlu ditinjau.'.$warningText);
    }

    public function syncStatus(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('manageAll', DanaTalangan::class), 403);
        $status = DanaTalanganSyncStatus::with('initiator')->where('spreadsheet_id', config('services.google_sheets.dana_talangan_spreadsheet_id'))->first();
        $payload = $this->syncResponses->make('dana-talangan', ['type' => 'global', 'id' => null, 'name' => 'Global'], $status);
        $payload['status_url'] = route('dana-talangan.sync-status');

        return response()->json($payload);
    }

    public function consumerOptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'project_id' => ['required', 'integer', 'exists:lead_master,id'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $user = Auth::user();
        $branchId = (int) $validated['branch_id'];
        $projectId = (int) $validated['project_id'];
        abort_unless(in_array($branchId, $this->organizationScope->branchIds($user, 'bridge_fund', 'view'), true), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'view', $branchId, $projectId), 403);

        $search = trim((string) ($validated['search'] ?? ''));
        $applications = ConsumerApplication::query()
            ->with(['customer:id,name', 'kavling:id,kavling_code,name'])
            ->where('branch_id', $branchId)
            ->where('project_id', $projectId)
            ->where(function ($query): void {
                $query->whereNull('deleted_at')->whereNotIn('transaction_status', ['MUNDUR', 'DITUTUP']);
            })
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->whereHas('customer', fn ($customer) => $customer->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('kavling', fn ($kavling) => $kavling->where('kavling_code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%'));
                });
            })
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (ConsumerApplication $application): array => [
                'id' => $application->id,
                'name' => $application->customer?->name ?? $application->nama_konsumen,
                'kavling_id' => $application->kavling_id,
                'kavling' => $application->kavling?->kavling_code ?? $application->id_kavling,
                'branch_id' => $application->branch_id,
                'project_id' => $application->project_id,
                'id_transaksi' => $application->id_transaksi,
            ])->values();

        return response()->json(['options' => $applications]);
    }

    public function kavlingOptions(Request $request, DanaTalanganService $service, DanaTalanganOptionService $optionService)
    {
        $validated = $request->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'project_name' => 'required|string|max:255',
        ]);
        $user = Auth::user();
        $branch = Branch::where('is_active', true)->findOrFail($validated['branch_id']);
        abort_unless(in_array((int) $branch->id, $this->organizationScope->branchIds($user, 'bridge_fund'), true), 403);
        abort_unless($this->workspaceAccess->canViewBranch($user, $branch), 403);
        [$project, $projectIssue] = $service->resolveProjectWithIssue($validated['project_name'], $branch->id);
        if ($project === null) {
            abort(422, $this->projectIssueMessage($projectIssue));
        }
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'view', (int) $branch->id, (int) $project->id), 403);

        return response()->json([
            'options' => $optionService->kavlings($branch, $validated['project_name']),
        ]);
    }

    public function importStore(Request $request)
    {
        abort_unless($request->user()->can('create', DanaTalangan::class), 403);

        return $this->traitImportStore($request);
    }

    public function bulkDestroy(Request $request, DanaTalanganService $service)
    {
        abort_unless($request->user()->hasPermission('bridge_fund.manage'), 403);
        $deleted = 0;
        $failed = 0;
        $conflicts = 0;
        foreach ($this->bulkRecords($request, 'delete') as $record) {
            try {
                $service->delete($record, $request->user());
                $deleted++;
            } catch (Throwable $exception) {
                report($exception);
                $exception->getCode() === 409 ? $conflicts++ : $failed++;
            }
        }

        if ($failed === 0 && $conflicts === 0) {
            return back()->with('success', "{$deleted} data berhasil dihapus.");
        }

        if ($deleted === 0 && $failed === 1 && $conflicts === 0) {
            return back()->with('error', 'Data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti.');
        }

        if ($deleted === 0 && $failed === 0 && $conflicts === 1) {
            return back()->with('error', 'Data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi.');
        }

        if ($conflicts > 0 && $failed === 0) {
            return back()->with('warning', "{$deleted} data dihapus. {$conflicts} data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi.");
        }

        $failedText = $failed > 0 ? " {$failed} data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti." : '';
        $conflictText = $conflicts > 0 ? " {$conflicts} data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi." : '';

        return back()->with('warning', "{$deleted} data dihapus.{$failedText}{$conflictText}");
    }

    public function bulkUpdate(Request $request, DanaTalanganService $service)
    {
        abort_unless($request->user()->hasPermission('bridge_fund.manage'), 403);
        $status = $request->validate(['new_status' => 'required|in:belum_ditentukan,sanggup,tidak_sanggup,lunas'])['new_status'];
        $updated = 0;
        foreach ($this->bulkRecords($request, 'update') as $record) {
            $record->update([
                'status' => $status,
                'updated_by' => $request->user()->id,
                'status_auto_lunas' => false,
                'status_before_auto_lunas' => null,
            ]);
            $service->updated($record, $request->user());
            $updated++;
        }

        return back()->with('success', "{$updated} data dana talangan berhasil diperbarui.");
    }

    public function retry(DanaTalangan $danaTalangan, DanaTalanganService $service)
    {
        $user = Auth::user();
        abort_unless($user->can('update', $danaTalangan), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $danaTalangan->branch_id, $danaTalangan->project_id ? (int) $danaTalangan->project_id : null), 403);
        abort_unless($this->workspaceAccess->canEditBranch($user, $danaTalangan->branch_id), 403);
        $result = $service->retry($danaTalangan, $user);

        return back()->with(($result['ok'] ?? false) ? 'success' : 'warning', ($result['ok'] ?? false) ? 'Pengiriman ulang berhasil.' : 'Pengiriman ulang belum berhasil; periksa rekonsiliasi.');
    }

    public function reconciliation(Request $request)
    {
        abort_unless($request->user()->can('manageAll', DanaTalangan::class), 403);
        $items = DanaTalanganReconciliationItem::query()->where('status', 'open')->latest()->paginate(30);

        return view('crm.dana-talangan.reconciliation', compact('items'));
    }

    public function approveReconciliation(DanaTalanganReconciliationItem $reconciliationItem, DanaTalanganBridgeService $bridge)
    {
        $user = Auth::user();
        abort_unless($user->can('manageAll', DanaTalangan::class), 403);
        try {
            $bridge->approveRemoteCreate($reconciliationItem, $user);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Baris remote tidak dapat disetujui karena berubah atau tidak valid.');
        }

        return back()->with('success', 'Baris remote berhasil disetujui dan masuk ke OASIS.');
    }

    /**
     * WP-2.35: nama marketing yang pernah dipakai pada proyek itu + sales aktif proyek.
     *
     * @return array<int, array<int, string>>
     */
    private function marketingSuggestionsByProject($projects): array
    {
        $map = [];
        foreach ($projects as $project) {
            $used = DanaTalangan::query()
                ->where('project_id', $project->id)
                ->whereNotNull('nama_marketing')
                ->where('nama_marketing', '<>', '')
                ->distinct()->pluck('nama_marketing');
            $sales = $project->assignedUsers()
                ->whereHas('role', fn ($query) => $query->where('slug', 'sales'))
                ->where('users.is_active', true)
                ->where('users.account_status', 'active')
                ->pluck('users.name');
            $names = $used->merge($sales)->map(fn ($name): string => trim((string) $name))->filter()->unique()->sort(fn ($a, $b): int => strnatcasecmp($a, $b))->values();
            $map[$project->id] = $names->all();
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function branchCodes($branches): array
    {
        return $branches->mapWithKeys(fn ($branch): array => [$branch->id => strtoupper(trim((string) $branch->code)) ?: 'CAB'.$branch->id])->all();
    }

    /**
     * @return array<string, int>
     */
    private function idTransaksiCounts(): array
    {
        $counts = [];
        DanaTalangan::withTrashed()
            ->whereNotNull('id_transaksi')
            ->where('id_transaksi', 'like', 'DT-%')
            ->get(['branch_id', 'id_transaksi'])
            ->each(function (DanaTalangan $record) use (&$counts): void {
                $parts = explode('-', (string) $record->id_transaksi);
                if (count($parts) < 4) {
                    return;
                }
                $key = $record->branch_id.'|'.$parts[count($parts) - 2];
                $counts[$key] = max($counts[$key] ?? 0, (int) end($parts));
            });

        return $counts;
    }

    /**
     * WP-2.33: kav yang diketik manual dibersihkan (trim, rapatkan spasi,
     * huruf besar) dan ditautkan ke baris kavlings proyek bila kodenya cocok;
     * tidak pernah membuat baris kavling baru.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyStatusKawin(array &$data): void
    {
        $status = trim((string) ($data['status_perkawinan'] ?? ''));
        $keterangan = trim((string) ($data['keterangan_status_kawin'] ?? ''));
        $canonical = ['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'];

        if (in_array($status, $canonical, true)) {
            $merged = $keterangan !== '' ? "{$status} ({$keterangan})" : $status;
        } elseif ($status !== '' && $keterangan !== '') {
            $merged = "{$status} ({$keterangan})";
        } else {
            $merged = $status !== '' ? $status : $keterangan;
        }

        $data['status_perkawinan'] = $merged === '' ? null : $merged;
        unset($data['keterangan_status_kawin']);
    }

    private function applyManualKav(array &$data, int $projectId): void
    {
        if (filled($data['consumer_application_id'] ?? null)) {
            return;
        }

        $kav = trim((string) preg_replace('/\s+/u', ' ', trim((string) ($data['kav'] ?? ''))));
        $data['kav'] = $kav === '' ? null : mb_strtoupper($kav);

        if ($data['kav'] === null) {
            $data['kavling_id'] = null;

            return;
        }

        $needle = $this->normalizeKav($data['kav']);
        $data['kavling_id'] = Kavling::query()
            ->where('project_id', $projectId)
            ->get(['id', 'kavling_code'])
            ->first(fn (Kavling $kavling): bool => $this->normalizeKav($kavling->kavling_code) === $needle)?->id;
    }

    private function applyConsumerSelection(array &$data, User $user): void
    {
        if (blank($data['consumer_application_id'] ?? null)) {
            return;
        }

        $application = ConsumerApplication::query()->with('kavling')->findOrFail((int) $data['consumer_application_id']);
        abort_unless((int) $application->branch_id === (int) ($data['branch_id'] ?? 0), 422, 'Konsumen tidak berada pada cabang terpilih.');
        abort_unless((int) $application->project_id === (int) ($data['project_id'] ?? 0), 422, 'Konsumen tidak berada pada proyek terpilih.');
        abort_unless(in_array((int) $application->branch_id, $this->organizationScope->branchIds($user, 'bridge_fund', 'manage'), true), 403);
        abort_unless($this->organizationScope->allowsProjectRecord($user, 'bridge_fund', 'manage', (int) $application->branch_id, (int) $application->project_id), 403);

        $data['kavling_id'] = $application->kavling_id;
        $data['kav'] = $application->kavling?->kavling_code ?? $application->id_kavling;
        $data['nama_konsumen'] = $application->customer?->name ?? $application->nama_konsumen;
        $data['id_transaksi'] = $application->id_transaksi;
    }

    private function bulkRecords(Request $request, string $ability)
    {
        $ids = array_filter(explode(',', $request->input('selected_ids', '')));
        if (empty($ids)) {
            return collect();
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $records = DanaTalangan::visibleTo(Auth::user(), 'manage')->whereIn('id', $ids)->get();
        abort_unless($records->count() === count($ids), 403);
        foreach ($records as $record) {
            abort_unless(Auth::user()->can($ability, $record), 403);
            abort_unless($this->workspaceAccess->canEditBranch(Auth::user(), (int) $record->branch_id), 403);
        }

        return $records;
    }

    private function applyStatusFilter(Builder $query, ?string $status): void
    {
        if (! $status) {
            return;
        }

        $query->where(function (Builder $statusQuery) use ($status): void {
            if ($status === 'belum_ditentukan') {
                $statusQuery->where('status', 'belum_ditentukan')
                    ->orWhereNull('status')
                    ->orWhere('status', '');

                return;
            }

            $statusQuery->where('status', $status);
        });
    }

    private function resolveDateRange(Request $request): array
    {
        $filterMode = $request->get('filter_mode', 'date');
        $filterMode = in_array($filterMode, ['date', 'month'], true) ? $filterMode : 'date';
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');
        $monthFrom = $request->get('month_from');
        $monthTo = $request->get('month_to');
        $start = null;
        $end = null;

        try {
            if ($filterMode === 'month') {
                $start = $monthFrom ? Carbon::createFromFormat('!Y-m', $monthFrom)->startOfMonth()->toDateString() : null;
                $end = $monthTo ? Carbon::createFromFormat('!Y-m', $monthTo)->endOfMonth()->toDateString() : null;
            } else {
                $start = $dateFrom ? Carbon::createFromFormat('!Y-m-d', $dateFrom)->toDateString() : null;
                $end = $dateTo ? Carbon::createFromFormat('!Y-m-d', $dateTo)->toDateString() : null;
            }
        } catch (Throwable) {
            $start = null;
            $end = null;
        }

        if ($start && $end && $start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [$filterMode, $dateFrom, $dateTo, $monthFrom, $monthTo, $start, $end];
    }

    private function normalizeKav(?string $value): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', trim((string) $value)));
    }

    private function projectIssueMessage(?string $issue): string
    {
        return $issue === 'project_ambiguous'
            ? 'Nama proyek cocok dengan lebih dari satu proyek pada cabang. Gunakan nama persis salah satu proyek.'
            : 'Proyek tidak terdaftar tepat pada cabang yang dipilih.';
    }
}
