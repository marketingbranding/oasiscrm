<?php

namespace App\Http\Controllers\Crm;

use App\Exports\ExpenseReportExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\CancelExpenseRequest;
use App\Http\Requests\Crm\StoreExpenseRequest;
use App\Http\Requests\Crm\UpdateExpenseRequest;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\LeadMaster;
use App\Models\User;
use App\Services\ExpenseFilterService;
use App\Services\OptimisticLockService;
use App\Services\OrganizationScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly OptimisticLockService $optimisticLock,
        private readonly ExpenseFilterService $expenseFilters,
        private readonly OrganizationScopeService $organizationScope,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Expense::class);
        $filters = $this->expenseFilters->normalize($request->query());
        $filters = $this->scopeFilters($request, $filters);
        $expenses = $this->expenseFilters->query($filters)
            ->with(['branch:id,name', 'project:id,project_name', 'category:id,name', 'creator:id,name'])
            ->withCount('comments')
            ->paginate($filters['per_page'])->withQueryString();
        $summary = $this->expenseFilters->summary($filters);
        $branches = Branch::where('is_active', true)->whereIn('id', $filters['scope_branch_ids'])->forDropdown()->get(['id', 'name', 'code', 'is_active']);
        $projects = LeadMaster::query()
            ->where('is_active', true)
            ->whereNotNull('branch_id')
            ->whereIn('branch_id', $filters['scope_branch_ids'])
            ->when(isset($filters['scope_project_ids']), fn ($query) => $query->whereIn('id', $filters['scope_project_ids']))
            ->with('branch:id,name')
            ->orderBy('project_name')
            ->get(['id', 'branch_id', 'project_name']);
        $categories = ExpenseCategory::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'is_active']);
        $creatorFilters = $filters;
        $creatorFilters['created_by'] = null;
        $creators = User::query()
            ->whereIn('id', $this->expenseFilters->query($creatorFilters, false)->select('created_by')->distinct())
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);
        $emptyScopeMessage = $this->organizationScope->requiresProjectScope($request->user(), 'expenses')
            && $this->organizationScope->projectIds($request->user(), 'expenses') === []
            ? 'Belum ada proyek yang ditugaskan ke Anda. Hubungi pusat untuk penugasan proyek.'
            : null;

        return view('crm.expenses.index', compact(
            'expenses', 'filters', 'summary', 'branches', 'projects', 'categories', 'creators', 'emptyScopeMessage',
        ) + ['paymentMethods' => Expense::PAYMENT_METHODS]);
    }

    public function export(Request $request)
    {
        $this->authorize('export', Expense::class);
        $filters = $this->expenseFilters->normalize($request->query());
        $filters = $this->scopeFilters($request, $filters, 'export');
        $expenses = $this->expenseFilters->query($filters)
            ->with(['branch:id,name', 'project:id,project_name', 'category:id,name', 'creator:id,name', 'updatedBy:id,name'])
            ->get();
        if ($expenses->isEmpty()) {
            return back()->with('warning', 'Tidak ada data pengeluaran pada filter dan periode yang dipilih.');
        }

        $summary = $this->expenseFilters->summary($filters);
        $recaps = $this->expenseFilters->recapQuery($filters)->get();
        $branchName = $filters['branch_id']
            ? Branch::find($filters['branch_id'])?->name
            : 'semua-cabang';
        $periodPart = $filters['period_type'] === 'month'
            ? $filters['period_month']
            : $filters['period_start']->toDateString().'_'.$filters['period_end']->toDateString();
        $filename = sprintf(
            'pengeluaran_%s_%s.xlsx',
            $periodPart,
            str($branchName)->slug()->value() ?: 'cabang',
        );

        return ExpenseReportExport::toBrowser(
            $expenses,
            $recaps,
            $summary,
            $this->expenseFilters->periodLabel($filters),
            $filename,
        );
    }

    public function create()
    {
        $this->authorize('create', Expense::class);
        $defaultBranch = request()->user()->hasPermission('expenses.view_all')
            ? Branch::where('is_active', true)->whereRaw('UPPER(code) = ?', ['PST'])->first()
            : null;

        return view('crm.expenses.create', $this->formData(null, old('branch_id', $defaultBranch?->id)));
    }

    public function store(StoreExpenseRequest $request): RedirectResponse
    {
        $this->authorize('create', Expense::class);
        $data = Arr::except($request->validated(), 'submit_action');
        abort_unless($this->organizationScope->allowsProjectRecord(
            $request->user(),
            'expenses',
            'manage',
            (int) $data['branch_id'],
            isset($data['project_id']) ? (int) $data['project_id'] : null,
        ), 403);
        $data += [
            'status' => Expense::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ];
        $expense = Expense::create($data);

        if ($request->input('submit_action') === 'add_another') {
            return redirect()->route('expenses.create')->withInput(Arr::only($data, [
                'expense_date', 'branch_id', 'project_id', 'expense_category_id', 'payment_method',
            ]))->with('success', 'Pengeluaran berhasil disimpan. Silakan tambahkan pengeluaran berikutnya.');
        }

        return redirect()->route('expenses.show', $expense)->with('success', 'Pengeluaran berhasil disimpan.');
    }

    public function show(Expense $expense)
    {
        $this->authorize('view', $expense);
        $expense->load(['branch', 'project', 'category', 'creator', 'updatedBy', 'cancelledBy', 'activities.causer']);
        $expense->loadCount('comments');

        return view('crm.expenses.show', compact('expense'));
    }

    public function edit(Expense $expense)
    {
        $this->authorize('update', $expense);
        abort_if($expense->status === Expense::STATUS_CANCELLED, 422, 'Pengeluaran yang sudah dibatalkan tidak dapat diubah.');
        $expense->load(['branch', 'project', 'category']);

        return view('crm.expenses.edit', $this->formData($expense, old('branch_id', $expense->branch_id)));
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): Response
    {
        $this->authorize('update', $expense);
        $data = Arr::except($request->validated(), 'expected_updated_at');
        abort_unless($request->user()->hasPermission('expenses.manage_all')
            || $this->organizationScope->allowsProjectRecord(
                $request->user(),
                'expenses',
                'manage',
                (int) $data['branch_id'],
                isset($data['project_id']) ? (int) $data['project_id'] : null,
            ), 403);
        $result = $this->optimisticLock->execute($request, $expense, $request->input('expected_updated_at'), function (Expense $current) use ($data, $request) {
            $this->authorize('update', $current);
            abort_if($current->status === Expense::STATUS_CANCELLED, 422, 'Pengeluaran yang sudah dibatalkan tidak dapat diubah.');
            $current->update($data + [
                'updated_by' => $request->user()->id,
                'lock_version' => $current->lock_version + 1,
            ]);

            return $current;
        });
        if ($result instanceof Response) {
            return $result;
        }

        return redirect()->route('expenses.show', $result)->with('success', 'Pengeluaran berhasil diperbarui.');
    }

    public function cancel(CancelExpenseRequest $request, Expense $expense): Response
    {
        $this->authorize('cancel', $expense);
        $result = $this->optimisticLock->execute($request, $expense, $request->input('expected_updated_at'), function (Expense $current) use ($request) {
            $this->authorize('cancel', $current);
            abort_if($current->status === Expense::STATUS_CANCELLED, 422, 'Pengeluaran ini sudah dibatalkan.');
            $current->update([
                'status' => Expense::STATUS_CANCELLED,
                'cancellation_reason' => $request->validated('cancellation_reason'),
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
                'lock_version' => $current->lock_version + 1,
            ]);
            $current->logActivity('cancelled', ['reason' => $request->validated('cancellation_reason')]);

            return $current;
        });
        if ($result instanceof Response) {
            return $result;
        }

        return redirect()->route('expenses.show', $result)->with('success', 'Pengeluaran berhasil dibatalkan.');
    }

    public function projects(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Expense::class);
        $validator = Validator::make($request->query(), [
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('is_active', true)],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Cabang tidak valid atau sudah tidak aktif.',
                'errors' => $validator->errors(),
            ], 422);
        }
        $data = $validator->validated();
        abort_unless(in_array((int) $data['branch_id'], $this->organizationScope->branchIds($request->user(), 'expenses'), true), 403);

        try {
            $projects = LeadMaster::where('branch_id', $data['branch_id'])->where('is_active', true)
                ->when($this->organizationScope->requiresProjectScope($request->user(), 'expenses'), fn ($query) => $query->whereIn('id', $this->organizationScope->projectIds($request->user(), 'expenses')))
                ->orderBy('project_name')->get(['id', 'project_name'])
                ->map(fn (LeadMaster $project) => ['id' => $project->id, 'name' => $project->project_name]);

            return response()->json(['projects' => $projects]);
        } catch (Throwable $exception) {
            Log::error('Gagal memuat pilihan proyek pengeluaran.', ['exception' => $exception]);

            return response()->json([
                'message' => 'Pilihan proyek gagal dimuat. Silakan coba lagi.',
                'retryable' => true,
            ], 500);
        }
    }

    private function formData(?Expense $expense, mixed $branchId): array
    {
        $branchIds = $this->organizationScope->branchIds(request()->user(), 'expenses', 'manage');
        $branches = Branch::where('is_active', true)->whereIn('id', $branchIds)->forDropdown()->get(['id', 'name', 'code', 'is_active']);
        if ($expense && ! $branches->contains('id', $expense->branch_id)) {
            $branches->push($expense->branch);
        }
        $selectedBranchId = filled($branchId) ? (int) $branchId : ($branches->count() === 1 ? (int) $branches->first()->id : null);
        $categories = ExpenseCategory::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        if ($expense && ! $categories->contains('id', $expense->expense_category_id)) {
            $categories->push($expense->category);
        }
        $projects = filled($selectedBranchId)
            ? LeadMaster::where('branch_id', $selectedBranchId)->where('is_active', true)
                ->when($this->organizationScope->requiresProjectScope(request()->user(), 'expenses', 'manage'), fn ($query) => $query->whereIn('id', $this->organizationScope->projectIds(request()->user(), 'expenses', 'manage')))
                ->orderBy('project_name')->get(['id', 'project_name', 'is_active'])
            : collect();
        if ($expense && (int) $selectedBranchId === $expense->branch_id && $expense->project && ! $projects->contains('id', $expense->project_id)) {
            $projects->push($expense->project);
        }
        $initialProjectId = old('project_id', $expense?->project_id ?? ($projects->count() === 1 ? $projects->first()->id : null));

        return compact('expense', 'branches', 'categories', 'projects') + [
            'paymentMethods' => Expense::PAYMENT_METHODS,
            'optimisticToken' => $expense ? $this->optimisticLock->token($expense) : null,
            'initialBranchId' => (string) ($selectedBranchId ?? ''),
            'initialProjectId' => (string) ($initialProjectId ?? ''),
        ];
    }

    private function scopeFilters(Request $request, array $filters, string $action = 'view'): array
    {
        $filters['scope_branch_ids'] = $request->user()->hasPermission("expenses.{$action}_all")
            ? Branch::query()->pluck('id')->map(fn ($id) => (int) $id)->all()
            : $this->organizationScope->branchIds($request->user(), 'expenses', $action);
        if ($this->organizationScope->requiresProjectScope($request->user(), 'expenses', $action)) {
            $filters['scope_project_ids'] = $this->organizationScope->projectIds($request->user(), 'expenses', $action);
        }
        abort_if($filters['branch_id'] > 0 && ! in_array((int) $filters['branch_id'], $filters['scope_branch_ids'], true), 403);
        abort_if($filters['project_id'] && isset($filters['scope_project_ids']) && ! in_array((int) $filters['project_id'], $filters['scope_project_ids'], true), 403);

        return $filters;
    }
}
