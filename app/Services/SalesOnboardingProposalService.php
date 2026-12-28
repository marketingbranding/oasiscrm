<?php

namespace App\Services;

use App\Enums\SalesCategory;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOnboardingProposalService
{
    public function __construct(
        private readonly WorkspaceAccessService $workspace,
        private readonly UserAdministrationService $administration,
        private readonly UserProvisioningService $provisioning,
        private readonly BranchAssignmentService $branches,
        private readonly ProjectAssignmentService $projects,
        private readonly SalesCoordinatorAssignmentService $coordinators,
        private readonly AccountAuditService $audit,
        private readonly TemporaryPasswordService $temporaryPasswords,
        private readonly CollaborationNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): SalesOnboardingProposal
    {
        abort_unless($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales'), 403);

        $email = mb_strtolower(trim((string) $data['email']));

        $role = Role::query()->whereKey((int) $data['role_id'])->where('is_active', true)->first();
        $branch = Branch::query()->whereKey((int) $data['branch_id'])->where('is_active', true)->first();
        $project = LeadMaster::query()->whereKey((int) $data['project_id'])->where('is_active', true)->first();
        $coordinator = User::query()->with('role')->whereKey((int) $data['coordinator_user_id'])->first();

        abort_unless($role?->slug === 'sales', 422, 'Proposal onboarding hanya dapat dibuat untuk primary role Sales.');
        abort_unless($branch !== null
            && (int) $branch->id === (int) $actor->branch_id
            && $this->workspace->canViewBranch($actor, $branch), 403);
        abort_unless($project !== null
            && (int) $project->branch_id === (int) $branch->id
            && $this->workspace->accessibleProjectsQuery($actor)->whereKey($project->id)->exists(), 403);
        abort_unless($this->coordinatorIsInScope($actor, $coordinator, $branch), 403);

        $salesCategory = $data['sales_category'] instanceof SalesCategory
            ? $data['sales_category']
            : SalesCategory::tryFrom((string) ($data['sales_category'] ?? ''));
        if ($salesCategory === null) {
            throw ValidationException::withMessages(['sales_category' => 'Status Sales wajib diisi dengan Inhouse atau OJT untuk pengajuan Sales.']);
        }

        $projectIds = collect([(int) $project->id, ...((array) ($data['project_ids'] ?? []))])
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $projectsById = LeadMaster::query()->whereIn('id', $projectIds)->get()->keyBy('id');
        foreach ($projectIds as $projectId) {
            $candidate = $projectsById->get($projectId);
            if ($candidate === null || ! $candidate->is_active) {
                throw ValidationException::withMessages(['project_ids' => 'Proyek '.($candidate?->project_name ?? "ID {$projectId}").' tidak lagi aktif atau tidak ditemukan untuk pengajuan ini.']);
            }
            if ((int) $candidate->branch_id !== (int) $branch->id
                || ! $this->workspace->accessibleProjectsQuery($actor)->whereKey($candidate->id)->exists()) {
                throw ValidationException::withMessages(['project_ids' => "Proyek {$candidate->project_name} tidak berada pada cabang pengajuan atau berada di luar akses Admin Cabang pengaju."]);
            }
        }
        if (SalesOnboardingProposal::query()->where('status', SalesOnboardingProposal::STATUS_PENDING)->where('pending_email', $email)->exists()) {
            throw ValidationException::withMessages(['proposal' => 'Email tersebut sudah memiliki proposal onboarding yang masih menunggu keputusan.']);
        }

        try {
            $proposal = DB::transaction(function () use ($actor, $data, $branch, $project, $projectIds, $salesCategory, $coordinator, $role, $email): SalesOnboardingProposal {
                $proposal = SalesOnboardingProposal::create([
                    'name' => $data['name'],
                    'email' => $email,
                    'phone' => $data['phone'] ?? null,
                    'role_id' => $role->id,
                    'branch_id' => $branch->id,
                    'project_id' => $project->id,
                    'project_ids' => $projectIds,
                    'sales_category' => $salesCategory->value,
                    'coordinator_user_id' => $coordinator->id,
                    'submitted_by' => $actor->id,
                    'submitted_scope' => [
                        'branch_id' => $branch->id,
                        'project_id' => $project->id,
                        'project_ids' => $projectIds,
                        'sales_category' => $salesCategory->value,
                        'coordinator_user_id' => $coordinator->id,
                    ],
                    'submitted_at' => now(),
                ]);

                $this->logProposal($proposal, 'sales_onboarding_proposed', $actor, [
                    'status' => SalesOnboardingProposal::STATUS_PENDING,
                    'branch_id' => $branch->id,
                    'project_id' => $project->id,
                    'project_ids' => $projectIds,
                    'sales_category' => $salesCategory->value,
                    'coordinator_user_id' => $coordinator->id,
                ]);

                return $proposal;
            });
            User::query()
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $user): bool => $user->isSuperadmin() && $user->hasPermission('users.approve_sales'))
                ->each(fn (User $user): mixed => $this->notifications->create(
                    $user,
                    'sales_onboarding_proposed',
                    'Proposal onboarding Sales diajukan',
                    'Proposal onboarding Sales untuk '.$proposal->name.' menunggu persetujuan Anda.',
                    route('admin-users.sales-proposals.index'),
                    $proposal,
                ));

            return $proposal;
        } catch (QueryException $exception) {
            if (SalesOnboardingProposal::query()->where('status', SalesOnboardingProposal::STATUS_PENDING)->where('pending_email', $email)->exists()) {
                throw ValidationException::withMessages(['proposal' => 'Email tersebut sudah memiliki proposal onboarding yang masih menunggu keputusan.']);
            }

            throw $exception;
        }
    }

    /** @return array{user: User, temporary_password: ?string} */
    public function approve(SalesOnboardingProposal $proposal, User $actor, string $decisionToken): array
    {
        abort_unless($actor->isSuperadmin() && $actor->hasPermission('users.approve_sales'), 403);

        return DB::transaction(function () use ($proposal, $actor, $decisionToken): array {
            $proposal = SalesOnboardingProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            if ($proposal->status === SalesOnboardingProposal::STATUS_APPROVED) {
                $user = User::query()->where('email', $proposal->email)->firstOrFail();

                return ['user' => $user, 'temporary_password' => null];
            }
            $this->assertPendingDecision($proposal, $decisionToken);
            $salesRole = Role::query()->whereKey($proposal->role_id)->where('slug', 'sales')->where('is_active', true)->first();
            if ($salesRole === null) {
                throw ValidationException::withMessages(['proposal' => 'Role Sales proposal tidak lagi aktif atau telah berubah.']);
            }
            if (User::query()->where('email', $proposal->email)->exists()) {
                throw ValidationException::withMessages(['proposal' => 'Email proposal sudah digunakan oleh akun lain.']);
            }

            $projectIds = $proposal->allProjectIds();
            $projectsById = LeadMaster::query()->whereIn('id', $projectIds)->get()->keyBy('id');
            foreach ($projectIds as $projectId) {
                $candidate = $projectsById->get($projectId);
                if ($candidate === null) {
                    throw ValidationException::withMessages(['proposal' => "Proyek ID {$projectId} tidak ditemukan dan tidak dapat disetujui. Hubungi pengaju untuk mengajukan ulang."]);
                }
                if (! $candidate->is_active || (int) $candidate->branch_id !== (int) $proposal->branch_id) {
                    throw ValidationException::withMessages(['proposal' => "Proyek {$candidate->project_name} tidak lagi aktif pada cabang pengajuan. Persetujuan ditolak; hubungi pengaju untuk mengajukan ulang."]);
                }
            }

            $temporaryPassword = $this->temporaryPasswords->generate();
            $sales = $this->provisioning->createDirectlyActivated([
                'name' => $proposal->name,
                'email' => $proposal->email,
                'phone' => $proposal->phone,
                'role_id' => $salesRole->id,
                'branch_id' => $proposal->branch_id,
                'sales_category' => $proposal->sales_category?->value,
            ], $temporaryPassword, $actor);
            $this->branches->assign($sales, [$proposal->branch_id], $proposal->branch_id, $actor);
            $this->projects->assign($sales, $projectIds, $proposal->project_id, $actor);
            $coordinator = User::query()->findOrFail($proposal->coordinator_user_id);
            if (! $this->coordinatorIsCurrent($coordinator, Branch::query()->findOrFail($proposal->branch_id))) {
                throw ValidationException::withMessages(['proposal' => 'Koordinator proposal tidak lagi aktif pada KC/KCP yang dipilih.']);
            }
            $this->coordinators->assign($sales, $coordinator);

            $proposal->forceFill([
                'status' => SalesOnboardingProposal::STATUS_APPROVED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_token' => str()->uuid()->toString(),
            ])->save();

            $this->audit->log('user_created', $sales, $actor);
            $this->audit->log('user_directly_activated', $sales, $actor, [], [
                'role_id' => $sales->role_id,
                'branch_ids' => [$proposal->branch_id],
                'project_ids' => $projectIds,
                'sales_category' => $proposal->sales_category?->value,
                'coordinator_user_id' => $proposal->coordinator_user_id,
                'provisioning_mode' => 'sales_proposal',
            ]);
            $this->logProposal($proposal, 'sales_onboarding_approved', $actor, [
                'status' => SalesOnboardingProposal::STATUS_APPROVED,
                'user_id' => $sales->id,
            ]);
            $this->notifications->create(
                $proposal->submitter,
                'sales_onboarding_approved',
                'Proposal onboarding Sales disetujui',
                'Proposal onboarding Sales untuk '.$proposal->name.' disetujui.',
                route('admin-users.show', $sales),
                $proposal,
            );

            return ['user' => $sales, 'temporary_password' => $temporaryPassword];
        });
    }

    public function cancel(SalesOnboardingProposal $proposal, User $actor): SalesOnboardingProposal
    {
        abort_unless($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales'), 403);

        return DB::transaction(function () use ($proposal, $actor): SalesOnboardingProposal {
            $proposal = SalesOnboardingProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            abort_unless((int) $proposal->submitted_by === (int) $actor->id, 403);
            $this->assertPendingDecision($proposal, $proposal->decision_token);
            $proposal->forceFill([
                'status' => SalesOnboardingProposal::STATUS_CANCELLED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_token' => str()->uuid()->toString(),
            ])->save();
            $this->logProposal($proposal, 'sales_onboarding_cancelled', $actor, [
                'status' => SalesOnboardingProposal::STATUS_CANCELLED,
            ]);

            return $proposal;
        });
    }

    public function reject(SalesOnboardingProposal $proposal, User $actor, string $decisionToken, ?string $reason = null): SalesOnboardingProposal
    {
        abort_unless($actor->isSuperadmin() && $actor->hasPermission('users.approve_sales'), 403);

        return DB::transaction(function () use ($proposal, $actor, $decisionToken, $reason): SalesOnboardingProposal {
            $proposal = SalesOnboardingProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            $this->assertPendingDecision($proposal, $decisionToken);
            $proposal->forceFill([
                'status' => SalesOnboardingProposal::STATUS_REJECTED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
                'decision_token' => str()->uuid()->toString(),
            ])->save();
            $this->logProposal($proposal, 'sales_onboarding_rejected', $actor, [
                'status' => SalesOnboardingProposal::STATUS_REJECTED,
            ]);
            $this->notifications->create(
                $proposal->submitter,
                'sales_onboarding_rejected',
                'Proposal onboarding Sales ditolak',
                'Proposal onboarding Sales untuk '.$proposal->name.' ditolak.'.(filled($reason) ? ' Alasan: '.$reason : ''),
                route('admin-users.index'),
                $proposal,
            );

            return $proposal;
        });
    }

    private function coordinatorIsInScope(User $actor, ?User $coordinator, Branch $branch): bool
    {
        return $this->coordinatorIsCurrent($coordinator, $branch)
            && $this->administration->visibleQuery($actor)->whereKey($coordinator)->exists();
    }

    private function coordinatorIsCurrent(?User $coordinator, Branch $branch): bool
    {
        return $coordinator !== null
            && $coordinator->isAccountActive()
            && $coordinator->hasPrimaryRole('sales_coordinator')
            && (int) $coordinator->branch_id === (int) $branch->id
            && $this->workspace->canViewBranch($coordinator, $branch);
    }

    private function assertPendingDecision(SalesOnboardingProposal $proposal, string $decisionToken): void
    {
        abort_if($proposal->status !== SalesOnboardingProposal::STATUS_PENDING, 409, 'Proposal sudah diputuskan.');
        if (! is_string($proposal->decision_token) || $decisionToken === '' || ! hash_equals($proposal->decision_token, $decisionToken)) {
            abort(409, 'Proposal telah berubah. Muat ulang daftar proposal.');
        }
    }

    /** @param array<string, mixed> $properties */
    private function logProposal(SalesOnboardingProposal $proposal, string $event, User $actor, array $properties): void
    {
        ActivityLog::create([
            'causer_id' => $actor->id,
            'subject_type' => SalesOnboardingProposal::class,
            'subject_id' => $proposal->id,
            'event' => $event,
            'description' => match ($event) {
                'sales_onboarding_proposed' => "Proposal onboarding Sales diajukan: {$proposal->email}",
                'sales_onboarding_approved' => "Proposal onboarding Sales disetujui: {$proposal->email}",
                'sales_onboarding_rejected' => "Proposal onboarding Sales ditolak: {$proposal->email}",
                'sales_onboarding_cancelled' => "Proposal onboarding Sales dibatalkan: {$proposal->email}",
                default => "Aktivitas proposal onboarding Sales: {$proposal->email}",
            },
            'properties' => $properties,
        ]);
    }
}
