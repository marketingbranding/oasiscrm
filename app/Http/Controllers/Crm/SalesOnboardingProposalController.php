<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesOnboardingDecisionRequest;
use App\Http\Requests\SalesOnboardingProposalRequest;
use App\Models\SalesOnboardingProposal;
use App\Services\SalesOnboardingProposalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesOnboardingProposalController extends Controller
{
    public function __construct(
        private readonly SalesOnboardingProposalService $proposals,
    ) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission('users.approve_sales') || $actor->hasPermission('users.propose_sales'), 403);
        $mine = ! $actor->hasPermission('users.approve_sales');
        $proposals = SalesOnboardingProposal::query()
            ->with(['branch', 'project', 'coordinator', 'submitter', 'decider'])
            ->when($mine, fn ($query) => $query->where('submitted_by', $actor->id))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('crm.admin-users.sales-proposals', [
            'proposals' => $proposals,
            'mine' => $mine,
            'tab' => $request->string('tab', $mine ? 'mine' : 'pending')->toString(),
        ]);
    }

    public function create(): RedirectResponse
    {
        return redirect()->route('admin-users.create');
    }

    public function store(SalesOnboardingProposalRequest $request): RedirectResponse
    {
        $this->proposals->create($request->validated(), $request->user());

        return redirect()->route($request->user()->isSuperadmin() ? 'admin-users.sales-proposals.index' : 'admin-users.index')
            ->with('success', 'Proposal onboarding Sales berhasil diajukan untuk persetujuan Superadmin.');
    }

    public function approve(SalesOnboardingDecisionRequest $request, SalesOnboardingProposal $sales_onboarding_proposal): RedirectResponse
    {
        $result = $this->proposals->approve($sales_onboarding_proposal, $request->user(), $request->validated('decision_token'));
        $response = redirect()->route('admin-users.sales-proposals.index')->with('success', 'Proposal Sales disetujui dan akun berhasil diprovisikan.');

        if ($result['temporary_password'] !== null) {
            $response = $response->with('temporary_password_reset', [
                'user_id' => $result['user']->id,
                'password' => $result['temporary_password'],
                'expires_at' => $result['user']->temporary_password_expires_at?->toIso8601String(),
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
}
