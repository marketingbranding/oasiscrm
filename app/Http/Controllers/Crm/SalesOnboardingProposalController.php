<?php

namespace App\Http\Controllers\Crm;

use App\Enums\AccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SalesCategoryUpgradeDecisionRequest;
use App\Http\Requests\SalesCategoryUpgradeProposalRequest;
use App\Http\Requests\SalesOnboardingDecisionRequest;
use App\Http\Requests\SalesOnboardingProposalRequest;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use App\Services\PhoneNormalizationService;
use App\Services\SalesCategoryUpgradeProposalService;
use App\Services\SalesOnboardingProposalService;
use App\Services\WorkspaceAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesOnboardingProposalController extends Controller
{
    public function __construct(
        private readonly SalesOnboardingProposalService $proposals,
        private readonly SalesCategoryUpgradeProposalService $categoryUpgrades,
        private readonly WorkspaceAccessService $workspace,
        private readonly PhoneNormalizationService $phones,
    ) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        $isApprover = $actor->hasPermission('users.approve_sales');
        $isSubmitter = $actor->isAdminCabang() && $actor->hasPermission('users.propose_sales');
        abort_unless($isApprover || $isSubmitter, 403);

        $tab = $request->string('tab', $isApprover ? 'pending' : 'mine')->toString();
        $tab = in_array($tab, ['mine', 'pending', 'history'], true) ? $tab : ($isApprover ? 'pending' : 'mine');
        if (! $isApprover) {
            $tab = 'mine';
        }

        $accessibleBranchIds = $this->workspace->accessibleBranchIds($actor);
        $requestedBranchId = $request->filled('branch_id') ? $request->integer('branch_id') : null;
        abort_unless($requestedBranchId === null || in_array($requestedBranchId, $accessibleBranchIds, true), 404);

        if (! $isSubmitter && $tab === 'mine') {
            $tab = 'pending';
        }

        $mine = $tab === 'mine' && $isSubmitter;
        $authorizedQuery = SalesOnboardingProposal::query();
        if ($isApprover) {
            $authorizedQuery->whereIn('branch_id', $accessibleBranchIds);
        } else {
            $authorizedQuery->where('submitted_by', $actor->id);
        }

        $query = (clone $authorizedQuery)
            ->with(['branch', 'project', 'coordinator', 'submitter', 'decider'])
            ->when($mine, fn ($query) => $query->where('submitted_by', $actor->id))
            ->when($tab === 'pending' && $isApprover, fn ($query) => $query->where('status', SalesOnboardingProposal::STATUS_PENDING))
            ->when($tab === 'history' && $isApprover, fn ($query) => $query->where('status', '!=', SalesOnboardingProposal::STATUS_PENDING))
            ->when($requestedBranchId !== null && $isApprover, fn ($query) => $query->where('branch_id', $requestedBranchId))
            ->latest('id');

        $pendingCount = $isApprover
            ? (clone $authorizedQuery)->where('status', SalesOnboardingProposal::STATUS_PENDING)->count()
            : 0;
        $blockedResubmissionEmails = SalesOnboardingProposal::query()
            ->whereIn('status', [SalesOnboardingProposal::STATUS_PENDING, SalesOnboardingProposal::STATUS_APPROVED])
            ->pluck('email')
            ->merge(User::query()->pluck('email'))
            ->filter()
            ->map(fn (string $email): string => mb_strtolower($email))
            ->unique()
            ->values()
            ->all();
        $proposals = $query->paginate(20)->withQueryString();
        $proposals->getCollection()->each(
            fn (SalesOnboardingProposal $proposal) => $proposal->setRelation('proposalProjects', $proposal->proposalProjects()),
        );

        $canApproveCategoryUpgrade = $actor->isSuperadmin() && $isApprover;
        $authorizedUpgradeQuery = SalesCategoryUpgradeProposal::query()
            ->when($canApproveCategoryUpgrade, fn ($query) => $query->whereIn('branch_id', $accessibleBranchIds))
            ->when(! $canApproveCategoryUpgrade, fn ($query) => $query->where('submitted_by', $actor->id));
        $upgradeQuery = (clone $authorizedUpgradeQuery)
            ->with(['sales', 'branch', 'submitter', 'decider'])
            ->when($tab === 'pending', fn ($query) => $query->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING))
            ->when($tab === 'history', fn ($query) => $query->where('status', '!=', SalesCategoryUpgradeProposal::STATUS_PENDING))
            ->latest('id');
        $upgradeProposals = $upgradeQuery->limit(50)->get();
        $pendingUpgradeCount = $canApproveCategoryUpgrade
            ? (clone $authorizedUpgradeQuery)->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)->count()
            : 0;
        $pendingCount += $pendingUpgradeCount;
        $upgradeSales = $isSubmitter
            ? User::query()
                ->with('branch')
                ->where('account_status', AccountStatus::Active->value)
                ->where('is_active', true)
                ->whereIn('branch_id', $accessibleBranchIds)
                ->whereHas('role', fn ($query) => $query->where('slug', 'sales'))
                ->where('sales_category', 'OJT')
                ->orderBy('name')
                ->get()
            : collect();

        return view('crm.admin-users.sales-proposals', [
            'proposals' => $proposals,
            'mine' => $mine,
            'isApprover' => $isApprover,
            'isSubmitter' => $isSubmitter,
            'pendingCount' => $pendingCount,
            'blockedResubmissionEmails' => $blockedResubmissionEmails,
            'branches' => $isApprover ? $this->workspace->accessibleBranches($actor) : collect(),
            'tab' => $tab,
            'upgradeProposals' => $upgradeProposals,
            'upgradeSales' => $upgradeSales,
            'canApproveCategoryUpgrade' => $canApproveCategoryUpgrade,
            'pendingUpgradeCount' => $pendingUpgradeCount,
        ]);
    }

    public function create(): RedirectResponse
    {
        return redirect()->route('admin-users.create');
    }

    public function store(SalesOnboardingProposalRequest $request): RedirectResponse
    {
        $this->proposals->create($request->validated(), $request->user());

        return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'mine'])
            ->with('success', 'Proposal onboarding Sales berhasil diajukan untuk persetujuan Superadmin.');
    }

    public function approve(SalesOnboardingDecisionRequest $request, SalesOnboardingProposal $sales_onboarding_proposal): RedirectResponse
    {
        $result = $this->proposals->approve($sales_onboarding_proposal, $request->user(), $request->validated('decision_token'));
        $response = redirect()->route('admin-users.sales-proposals.index', ['tab' => 'pending'])->with('success', 'Proposal Sales disetujui dan akun berhasil diprovisikan.');

        if ($result['temporary_password'] !== null) {
            $response = $response->with('temporary_password_reset', [
                'user_id' => $result['user']->id,
                'password' => $result['temporary_password'],
                'expires_at' => $result['user']->temporary_password_expires_at?->toIso8601String(),
                'phone' => $this->phones->normalize($result['user']->phone),
                'app_url' => config('app.url'),
                'email' => $result['user']->email,
                'must_change_password' => true,
            ]);
        }

        return $response;
    }

    public function reject(SalesOnboardingDecisionRequest $request, SalesOnboardingProposal $sales_onboarding_proposal): RedirectResponse
    {
        $this->proposals->reject($sales_onboarding_proposal, $request->user(), $request->validated('decision_token'), $request->validated('reason'));

        return redirect()->route('admin-users.sales-proposals.index')->with('success', 'Proposal Sales ditolak.');
    }

    public function cancel(Request $request, SalesOnboardingProposal $sales_onboarding_proposal): RedirectResponse
    {
        $this->proposals->cancel($sales_onboarding_proposal, $request->user());

        return redirect()->route('admin-users.sales-proposals.index')->with('success', 'Pengajuan Sales dibatalkan.');
    }

    public function storeCategoryUpgrade(SalesCategoryUpgradeProposalRequest $request): RedirectResponse
    {
        $this->categoryUpgrades->create($request->validated(), $request->user());

        return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'mine'])
            ->with('success', 'Pengajuan perubahan status Sales berhasil dikirim untuk persetujuan Superadmin.');
    }

    public function approveCategoryUpgrade(SalesCategoryUpgradeDecisionRequest $request, SalesCategoryUpgradeProposal $sales_category_upgrade_proposal): RedirectResponse
    {
        $this->categoryUpgrades->approve($sales_category_upgrade_proposal, $request->user(), $request->validated('decision_token'));

        return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'pending'])
            ->with('success', 'Pengajuan perubahan status Sales disetujui.');
    }

    public function rejectCategoryUpgrade(SalesCategoryUpgradeDecisionRequest $request, SalesCategoryUpgradeProposal $sales_category_upgrade_proposal): RedirectResponse
    {
        $this->categoryUpgrades->reject(
            $sales_category_upgrade_proposal,
            $request->user(),
            $request->validated('decision_token'),
            $request->validated('reason'),
        );

        return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'pending'])
            ->with('success', 'Pengajuan perubahan status Sales ditolak.');
    }

    public function cancelCategoryUpgrade(Request $request, SalesCategoryUpgradeProposal $sales_category_upgrade_proposal): RedirectResponse
    {
        $this->categoryUpgrades->cancel($sales_category_upgrade_proposal, $request->user());

        return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'mine'])
            ->with('success', 'Pengajuan perubahan status Sales dibatalkan.');
    }
}
