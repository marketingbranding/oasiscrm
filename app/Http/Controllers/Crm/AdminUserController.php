<?php

namespace App\Http\Controllers\Crm;

use App\Enums\AccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminUserBulkResetAccessRequest;
use App\Http\Requests\AdminUserFilterRequest;
use App\Http\Requests\AdminUserStatusRequest;
use App\Http\Requests\AdminUserStoreRequest;
use App\Http\Requests\AdminUserUpdateRequest;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use App\Services\AccountAuditService;
use App\Services\BranchAssignmentService;
use App\Services\OptimisticLockService;
use App\Services\OrganizationScopeService;
use App\Services\ProjectAssignmentService;
use App\Services\ReportingHierarchyService;
use App\Services\SalesCoordinatorAssignmentService;
use App\Services\SalesOnboardingProposalService;
use App\Services\UserAccountService;
use App\Services\UserAdministrationService;
use App\Services\UserInvitationService;
use App\Services\UserLifecycleService;
use App\Services\UserProvisioningService;
use App\Services\WorkspaceAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly UserAdministrationService $administration,
        private readonly BranchAssignmentService $branches,
        private readonly ProjectAssignmentService $projects,
        private readonly ReportingHierarchyService $hierarchy,
        private readonly SalesCoordinatorAssignmentService $salesCoordinators,
        private readonly SalesOnboardingProposalService $salesProposals,
        private readonly UserInvitationService $invitations,
        private readonly UserProvisioningService $provisioning,
        private readonly UserAccountService $accounts,
        private readonly UserLifecycleService $lifecycle,
        private readonly OptimisticLockService $locks,
        private readonly AccountAuditService $audit,
        private readonly WorkspaceAccessService $workspace,
    ) {}

    public function index(AdminUserFilterRequest $request): View
    {
        $filters = $request->validated();
        $users = $this->administration->visibleQuery($request->user())
            ->with(['role', 'roles', 'branch', 'branches', 'assignedProjects.branch', 'supervisor', 'latestInvitation'])
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->where(fn (Builder $inner) => $inner
                ->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->when($filters['account_status'] ?? null, fn (Builder $q, string $status) => $q->where('account_status', $status))
            ->when($filters['role_id'] ?? null, fn (Builder $q, $id) => $q->where('role_id', $id))
            ->when($filters['sales_category'] ?? null, function (Builder $q, string $category): void {
                $q->whereHas('role', fn (Builder $role) => $role->where('slug', 'sales'))
                    ->when($category === 'unclassified', fn (Builder $query) => $query->whereNull('sales_category'), fn (Builder $query) => $query->where('sales_category', $category));
            })
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $inner) => $inner->where('branch_id', $id)->orWhereHas('branches', fn (Builder $b) => $b->whereKey($id))))
            ->when($filters['project_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('assignedProjects', fn (Builder $p) => $p->whereKey($id)))
            ->when($filters['supervisor_user_id'] ?? null, fn (Builder $q, $id) => $q->where('supervisor_user_id', $id))
            ->when($filters['invitation_status'] ?? null, function (Builder $q, string $status) {
                match ($status) {
                    'draft' => $q->where('account_status', AccountStatus::PendingInvitation->value),
                    'usable' => $q->whereHas('latestInvitation', fn (Builder $i) => $i->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())),
                    'expired' => $q->whereHas('latestInvitation', fn (Builder $i) => $i->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '<=', now())),
                    'accepted' => $q->whereHas('latestInvitation', fn (Builder $i) => $i->whereNotNull('accepted_at')),
                    'revoked' => $q->whereHas('latestInvitation', fn (Builder $i) => $i->whereNotNull('revoked_at')),
                };
            })
            ->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')
            ->paginate(20)->withQueryString();

        $pendingProposalCount = $request->user()->hasPermission('users.approve_sales')
            ? SalesOnboardingProposal::query()
                ->whereIn('branch_id', $this->workspace->accessibleBranchIds($request->user()))
                ->where('status', SalesOnboardingProposal::STATUS_PENDING)
                ->count()
            : 0;
        $pendingCategoryUpgradeCount = $request->user()->isSuperadmin() && $request->user()->hasPermission('users.approve_sales')
            ? SalesCategoryUpgradeProposal::query()
                ->whereIn('branch_id', $this->workspace->accessibleBranchIds($request->user()))
                ->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)
                ->count()
            : 0;
        $pendingProposalCount += $pendingCategoryUpgradeCount;

        return view('crm.admin-users.index', array_merge($this->options($request->user()), compact('users', 'filters', 'pendingProposalCount')));
    }

    public function create(Request $request): View
    {
        $this->authorize('create', User::class);
        $actor = $request->user();
        abort_unless($actor->isSuperadmin() || $actor->hasPrimaryRole('pusat') || ($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales')), 403, 'Pembuatan akun atau pengajuan Sales tidak tersedia untuk akun ini.');

        $options = $this->options($actor);
        $proposal = null;
        if ($actor->isAdminCabang() && $request->filled('proposal')) {
            $proposal = SalesOnboardingProposal::query()
                ->where('submitted_by', $actor->id)
                ->where('status', SalesOnboardingProposal::STATUS_REJECTED)
                ->findOrFail((int) $request->input('proposal'));
        }

        return view('crm.admin-users.create', [...$options, 'proposal' => $proposal]);
    }

    public function store(AdminUserStoreRequest $request): RedirectResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $role = Role::findOrFail($data['role_id']);

        if ($actor->isAdminCabang()) {
            abort_unless($role->slug === 'sales' && $data['provisioning_mode'] === 'invitation' && $data['submit_action'] === 'send', 403, 'Admin Cabang hanya dapat mengajukan Sales untuk persetujuan.');
            $this->salesProposals->create([
                ...$data,
                'project_id' => $data['primary_project_id'],
                'project_ids' => $this->projectIds($data),
                'coordinator_user_id' => $data['coordinator_user_id'],
            ], $actor);

            return redirect()->route('admin-users.sales-proposals.index', ['tab' => 'mine'])->with('success', 'Pengajuan onboarding Sales berhasil dikirim untuk persetujuan Superadmin.');
        }
        $branchIds = $this->branchIds($data);
        $projectIds = $this->projectIds($data);
        $this->coordinatorForCreation($actor, $role, $data['coordinator_user_id'] ?? null, $data['branch_id'] ?? null);
        $this->directSupervisorForCreation($actor, $role, $data['supervisor_user_id'] ?? null, $data['branch_id'] ?? null);
        $this->administration->assertCanAssignRole($actor, $role);
        $this->assertAssignmentPermissions($actor, $branchIds, $projectIds, $data['supervisor_user_id'] ?? null);

        $direct = $data['provisioning_mode'] === 'direct';
        abort_if($direct && ! $actor->isSuperadmin(), 403);

        $user = DB::transaction(function () use ($actor, $data, $branchIds, $projectIds, $direct, $role) {
            $attributes = [
                'name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null,
                'role_id' => $data['role_id'],
                'staff_type' => $role->slug === 'staff' ? $data['staff_type'] : null,
                'scope_level' => $data['scope_level'] ?? null,
                'sales_category' => $role->slug === 'sales' ? ($data['sales_category'] ?? null) : null,
            ];
            $user = $direct
                ? $this->provisioning->createDirectlyActivated($attributes, $data['temporary_password'], $actor)
                : $this->invitations->createDraft($attributes, $actor);
            if ($branchIds !== []) {
                $this->branches->assign($user, $branchIds, $this->nullableInt($data['branch_id'] ?? null), $actor);
            }
            if ($projectIds !== [] || $user->isSales()) {
                $this->projects->assign($user, $projectIds, $this->nullableInt($data['primary_project_id'] ?? null), $actor);
            }
            if (filled($data['supervisor_user_id'] ?? null)) {
                $this->hierarchy->assignSupervisor($user, $this->nullableInt($data['supervisor_user_id']), $actor);
            }
            if (filled($data['coordinator_user_id'] ?? null)) {
                $this->salesCoordinators->assign($user, User::query()->findOrFail((int) $data['coordinator_user_id']));
            }
            $this->audit->log('user_created', $user, $actor);
            if ($direct) {
                $this->audit->log('user_directly_activated', $user, $actor, [], [
                    'role_id' => $data['role_id'],
                    'branch_ids' => $branchIds,
                    'project_ids' => $projectIds,
                    'provisioning_mode' => 'direct',
                ]);
            }

            return $user;
        });

        if ($direct) {
            return redirect()->route('admin-users.show', $user)->with('success', 'Akun berhasil dibuat dan diaktifkan. Pengguna wajib mengganti password saat login pertama.');
        }

        if ($data['submit_action'] === 'send' || ($data['send_immediately'] ?? false)) {
            try {
                $this->invitations->send($user, $actor);
            } catch (Throwable $exception) {
                return redirect()->route('admin-users.show', $user)->with('warning', $exception->getMessage());
            }

            return redirect()->route('admin-users.show', $user)->with('success', 'Akun dibuat dan undangan berhasil dikirim.');
        }

        return redirect()->route('admin-users.show', $user)->with('success', 'Draft akun berhasil disimpan.');
    }

    public function show(User $admin_user): View
    {
        $this->authorize('view', $admin_user);
        $admin_user->load(['role', 'roles', 'branch', 'branches', 'assignedProjects.branch', 'supervisor', 'currentCoordinatorSales', 'invitations.inviter', 'activityLogs.causer']);
        $actor = request()->user();
        $deletionBlockers = $actor->hasPermission('users.delete_permanently')
            ? $this->lifecycle->deletionBlockers($admin_user)
            : [];

        return view('crm.admin-users.show', ['user' => $admin_user, 'deletionBlockers' => $deletionBlockers, 'activeLeadCount' => $this->accounts->activeLeadCount($admin_user)]);
    }

    public function edit(User $admin_user): View
    {
        $this->authorize('update', $admin_user);
        $admin_user->load(['branches', 'assignedProjects', 'supervisor', 'currentCoordinatorSales', 'currentSalesCoordinators']);
        $options = $this->options(request()->user(), $admin_user);
        $options['coordinatorSales'] = $admin_user->hasPrimaryRole('sales_coordinator')
            ? $this->manageableSales(request()->user())->get()
            : collect();

        return view('crm.admin-users.edit', array_merge($options, ['user' => $admin_user, 'lockToken' => $this->locks->token($admin_user)]));
    }

    public function update(AdminUserUpdateRequest $request, User $admin_user): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        abort_if($admin_user->account_status === AccountStatus::Anonymized, 403, 'Akun anonim tidak dapat diedit.');
        $data = $request->validated();
        $role = Role::findOrFail($data['role_id']);
        $branchIds = $this->branchIds($data);
        $projectIds = $this->projectIds($data);
        $this->administration->assertCanManage($actor, $admin_user, 'users.update');
        $this->administration->assertCanTransferBranch($actor, $admin_user, (int) $data['branch_id']);
        if ($admin_user->role_id !== $role->id) {
            $this->administration->assertCanAssignRole($actor, $role, $admin_user);
            if ($admin_user->isSuperadmin() && ! $role->is_superadmin) {
                $this->administration->assertNotLastActiveSuperadmin($admin_user);
            }
        }
        $supervisorId = $role->slug === 'sales' && ! array_key_exists('supervisor_user_id', $data)
            ? $admin_user->supervisor_user_id
            : $this->nullableInt($data['supervisor_user_id'] ?? null);
        $this->assertAssignmentPermissions($actor, $branchIds, $projectIds, $supervisorId, $admin_user);
        if (array_key_exists('supervisor_user_id', $data)) {
            $this->directSupervisorForCreation($actor, $role, $supervisorId, $data['branch_id'] ?? null);
        }
        $existingCoordinator = $admin_user->currentSalesCoordinators->first();
        $coordinatorUnchanged = array_key_exists('coordinator_user_id', $data)
            && filled($data['coordinator_user_id'] ?? null)
            && (int) ($data['branch_id'] ?? 0) === (int) $admin_user->branch_id
            && $existingCoordinator !== null
            && (int) $data['coordinator_user_id'] === (int) $existingCoordinator->id;
        $coordinator = $coordinatorUnchanged || ! array_key_exists('coordinator_user_id', $data)
            ? $existingCoordinator
            : $this->coordinatorForCreation($actor, $role, $data['coordinator_user_id'], $data['branch_id'] ?? null);

        return $this->locks->execute($request, $admin_user, $data['expected_updated_at'], function (User $user) use ($actor, $data, $branchIds, $projectIds, $role, $coordinator, $coordinatorUnchanged) {
            $submittedSalesCategory = $data['sales_category'] ?? null;
            $salesCategory = $role->slug === 'sales'
                ? (filled($submittedSalesCategory) ? $submittedSalesCategory : $user->sales_category?->value)
                : null;
            $old = $user->only(['name', 'email', 'phone', 'role_id', 'sales_category']);
            $user->fill([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'role_id' => $data['role_id'],
                'staff_type' => $role->slug === 'staff' ? $data['staff_type'] : null,
                'scope_level' => $data['scope_level'] ?? null,
                'sales_category' => $salesCategory,
                'updated_by' => $actor->id,
            ]);
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $this->branches->assign($user, $branchIds, (int) $data['branch_id'], $actor);
            $this->projects->assign($user, $projectIds, $this->nullableInt($data['primary_project_id'] ?? null), $actor);
            $supervisorId = array_key_exists('supervisor_user_id', $data)
                ? $this->nullableInt($data['supervisor_user_id'])
                : $user->supervisor_user_id;
            if ((int) $user->supervisor_user_id !== (int) $supervisorId) {
                $this->hierarchy->assignSupervisor($user, $supervisorId, $actor);
            }
            if ($user->isSales() && array_key_exists('coordinator_user_id', $data) && ! $coordinatorUnchanged) {
                $this->salesCoordinators->syncSalesCoordinator($user, $coordinator, $actor);
            }
            $this->salesCoordinators->sync($user, (array) ($data['coordinator_sales_ids'] ?? []));
            $this->audit->log('user_updated', $user, $actor, $old, $user->only(['name', 'email', 'phone', 'role_id', 'sales_category']));

            return redirect()->route('admin-users.show', $user)->with('success', 'Data pengguna berhasil diperbarui.');
        });
    }

    public function sendInvitation(User $admin_user): RedirectResponse
    {
        return $this->issueInvitation($admin_user, false);
    }

    public function resendInvitation(User $admin_user): RedirectResponse
    {
        return $this->issueInvitation($admin_user, true);
    }

    public function revokeInvitation(User $admin_user): RedirectResponse
    {
        $this->administration->assertCanManage(request()->user(), $admin_user, 'users.invite');
        $invitation = $admin_user->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->latest()->firstOrFail();
        $this->invitations->revoke($invitation, request()->user());

        return back()->with('success', 'Undangan berhasil dicabut.');
    }

    public function suspend(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        return $this->changeStatus($request, $admin_user, 'suspend');
    }

    public function deactivate(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        return $this->changeStatus($request, $admin_user, 'deactivate');
    }

    public function reactivate(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        return $this->changeStatus($request, $admin_user, 'reactivate');
    }

    public function bulkResetAccess(AdminUserBulkResetAccessRequest $request): RedirectResponse
    {
        try {
            $resets = $this->provisioning->resetExistingAccess($request->validated('user_ids'), $request->user());
        } catch (\DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', "Akses {$resets->count()} pengguna berhasil direset.")
            ->with('temporary_password_resets', $resets->map(fn (array $reset): array => [
                'user_id' => $reset['user']->id,
                'name' => $reset['user']->name,
                'email' => $reset['user']->email,
                'password' => $reset['temporary_password'],
                'expires_at' => $reset['user']->temporary_password_expires_at?->toIso8601String(),
            ])->values()->all());
    }

    public function resetAccess(User $admin_user): RedirectResponse
    {
        $actor = request()->user();
        abort_unless($actor->isSuperadmin(), 403, 'Hanya Super Admin yang dapat membuat password sementara.');
        $this->administration->assertCanManage($actor, $admin_user, 'users.reset_password');
        abort_if($admin_user->account_status === AccountStatus::Anonymized, 403, 'Akun anonim tidak dapat direset aksesnya.');
        if (in_array($admin_user->account_status, [AccountStatus::PendingInvitation, AccountStatus::Invited], true)) {
            return $this->issueInvitation($admin_user, true);
        }
        try {
            $temporaryPassword = $this->provisioning->resetAccess($admin_user, $actor);
        } catch (\DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Akses berhasil direset. Password sementara hanya ditampilkan sekali dan wajib diganti dalam 24 jam.')
            ->with('temporary_password_reset', [
                'user_id' => $admin_user->id,
                'password' => $temporaryPassword,
                'expires_at' => $admin_user->fresh()->temporary_password_expires_at?->toIso8601String(),
            ]);
    }

    public function anonymize(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        $actor = $request->user();
        $this->administration->assertCanManage($actor, $admin_user, 'users.anonymize');
        try {
            $this->lifecycle->anonymize($admin_user, $actor, $request->validated('reason'));
        } catch (\DomainException $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return back()->with('success', 'Akun berhasil dianonimkan. Data pribadi dilepas dan email dapat dipakai ulang.');
    }

    public function releaseEmail(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        $actor = $request->user();
        $this->administration->assertCanManage($actor, $admin_user, 'users.release_email');
        try {
            $this->lifecycle->releaseEmail($admin_user, $actor, $request->validated('reason'));
        } catch (\DomainException $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return back()->with('success', 'Email akun berhasil dilepas untuk dipakai ulang.');
    }

    public function destroy(AdminUserStatusRequest $request, User $admin_user): RedirectResponse
    {
        $actor = $request->user();
        $this->administration->assertCanManage($actor, $admin_user, 'users.delete_permanently');
        $this->administration->assertNotLastActiveSuperadmin($admin_user);
        try {
            $this->lifecycle->permanentlyDeleteDraft($admin_user, $actor, $request->validated('reason'));
        } catch (\DomainException $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return back()->with('success', 'Draf akun aman dan berhasil dihapus permanen.');
    }

    private function issueInvitation(User $user, bool $resend): RedirectResponse
    {
        $actor = request()->user();
        $this->administration->assertCanManage($actor, $user, 'users.invite');
        try {
            $resend ? $this->invitations->resend($user, $actor) : $this->invitations->send($user, $actor);
        } catch (Throwable $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return back()->with('success', $resend ? 'Undangan berhasil dikirim ulang.' : 'Undangan berhasil dikirim.');
    }

    private function changeStatus(AdminUserStatusRequest $request, User $user, string $action): RedirectResponse
    {
        $permission = "users.{$action}";
        $this->administration->assertCanManage($request->user(), $user, $permission);
        if ($action !== 'reactivate') {
            $this->administration->assertNotLastActiveSuperadmin($user);
        }
        $allowed = match ($action) {
            'suspend' => $user->account_status === AccountStatus::Active,
            'reactivate' => in_array($user->account_status, [AccountStatus::Suspended, AccountStatus::Inactive], true),
            'deactivate' => $user->account_status !== AccountStatus::Inactive && $user->account_status !== AccountStatus::Anonymized,
        };
        if (! $allowed) {
            return back()->with('warning', 'Perubahan status tersebut tidak berlaku untuk kondisi akun saat ini.');
        }
        try {
            $this->accounts->{$action}($user, $request->user());
        } catch (\DomainException $exception) {
            return back()->with('warning', $exception->getMessage());
        }
        $this->audit->log("account_{$action}_reason", $user, $request->user(), [], ['reason' => $request->validated('reason')]);

        $message = $action === 'deactivate'
            ? 'Status akun berhasil diperbarui. Lead aktif: '.$this->accounts->activeLeadCount($user).'. Lead tetap tercatat atas nama Sales lama sampai dialihkan.'
            : 'Status akun berhasil diperbarui.';

        return back()->with('success', $message);
    }

    private function options(User $actor, ?User $target = null): array
    {
        $all = $actor->isSuperadmin() || $actor->hasPrimaryRole('pusat');
        $branchIds = $all ? Branch::where('is_active', true)->pluck('id')->all() : app(OrganizationScopeService::class)->branchIds($actor);
        $branches = Branch::where('is_active', true)->whereIn('id', $branchIds)->forDropdown()->get();
        $projects = LeadMaster::with('branch')->where('is_active', true)->whereIn('branch_id', $branchIds)->orderBy('project_name')->get();
        $supervisors = $this->administration->visibleQuery($actor)
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $role) => $role->whereIn('slug', ['supervisor', 'branch_manager', 'manager']))
            ->with('role')->orderBy('name')->get();
        $currentSupervisor = $target?->supervisor?->loadMissing('role');
        if ($currentSupervisor !== null && ! $supervisors->contains('id', $currentSupervisor->id)) {
            $supervisors->push($currentSupervisor);
            $supervisors = $supervisors->sortBy('name')->values();
        }
        $coordinators = $this->administration->visibleQuery($actor)
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'sales_coordinator'))
            ->with(['branch:id,name', 'currentCoordinatorSales:id,name,branch_id'])
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id', 'role_id']);

        return ['roles' => $this->administration->availableRoles($actor, $target), 'branches' => $branches, 'projects' => $projects, 'projectsByBranch' => $projects->groupBy('branch_id'), 'coordinators' => $coordinators, 'supervisors' => $supervisors];
    }

    private function manageableSales(User $actor): Builder
    {
        return $this->administration->visibleQuery($actor)
            ->where('account_status', AccountStatus::Active->value)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'sales'))
            ->orderBy('name');
    }

    private function branchIds(array $data): array
    {
        return collect([...(array) ($data['branch_ids'] ?? []), $data['branch_id'] ?? null])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function projectIds(array $data): array
    {
        return collect([...(array) ($data['assigned_project_ids'] ?? []), $data['primary_project_id'] ?? null])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function coordinatorForCreation(User $actor, Role $role, mixed $coordinatorId, mixed $branchId): ?User
    {
        if (blank($coordinatorId)) {
            return null;
        }

        if ($role->slug !== 'sales') {
            throw ValidationException::withMessages(['coordinator_user_id' => 'Koordinator Tim hanya berlaku untuk user Sales.']);
        }

        $coordinator = $this->administration->visibleQuery($actor)
            ->with('role')
            ->whereKey($coordinatorId)
            ->first();

        if ($coordinator === null || ! $coordinator->is_active || ! $coordinator->isAccountActive() || ! $coordinator->hasPrimaryRole('sales_coordinator')) {
            throw ValidationException::withMessages(['coordinator_user_id' => 'Koordinator Tim yang dipilih tidak aktif atau tidak dapat diakses.']);
        }

        if (blank($branchId) || (int) $coordinator->branch_id !== (int) $branchId) {
            abort(403, 'Koordinator Tim harus berasal dari cabang utama yang dipilih.');
        }

        return $coordinator;
    }

    private function directSupervisorForCreation(User $actor, Role $role, mixed $supervisorId, mixed $branchId): ?User
    {
        if (blank($supervisorId)) {
            return null;
        }

        if ($role->slug !== 'sales') {
            return null;
        }

        $supervisor = $this->administration->visibleQuery($actor)->with('role')->whereKey($supervisorId)->first();
        if ($supervisor === null || ! $supervisor->is_active || ! $supervisor->isAccountActive() || ! in_array($supervisor->role?->slug, ['supervisor', 'branch_manager', 'manager'], true)) {
            throw ValidationException::withMessages(['supervisor_user_id' => 'Atasan Langsung yang dipilih tidak aktif atau bukan Supervisor, BM, atau Manager.']);
        }

        if (blank($branchId) || (int) $supervisor->branch_id !== (int) $branchId) {
            throw ValidationException::withMessages(['supervisor_user_id' => 'Atasan Langsung harus berasal dari cabang utama yang dipilih.']);
        }

        return $supervisor;
    }

    private function nullableInt(mixed $value): ?int
    {
        return filled($value) ? (int) $value : null;
    }

    private function assertAssignmentPermissions(User $actor, array $branchIds, array $projectIds, mixed $supervisorId, ?User $target = null): void
    {
        if ($target) {
            $this->administration->assertCanManage($actor, $target, 'users.update');
            $currentBranches = $target->branches()->wherePivot('is_current', true)->pluck('branches.id')->map(fn ($id) => (int) $id)->push((int) $target->branch_id)->filter()->unique()->sort()->values()->all();
            $currentProjects = $target->assignedProjects()->pluck('lead_master.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $currentPrimary = $target->primaryAssignedProject()->value('lead_master.id');
            abort_if($currentBranches !== collect($branchIds)->sort()->values()->all() && ! $actor->hasPermission('users.assign_branches'), 403);
            abort_if(($currentProjects !== collect($projectIds)->sort()->values()->all() || (int) $currentPrimary !== (int) request('primary_project_id')) && ! $actor->hasPermission('users.assign_projects'), 403);
            abort_if((int) $target->supervisor_user_id !== (int) $supervisorId && ! $actor->hasPermission('users.assign_supervisor'), 403);
        } else {
            abort_unless($actor->hasPermission('users.assign_branches'), 403);
            abort_if($projectIds !== [] && ! $actor->hasPermission('users.assign_projects'), 403);
            abort_if(filled($supervisorId) && ! $actor->hasPermission('users.assign_supervisor'), 403);
        }
        $this->administration->assertAssignmentsInScope($actor, $branchIds, $projectIds);
    }
}
