<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Models\Branch;
use App\Models\OrganizationAssignment;
use App\Models\SalesAttendanceLeave;
use App\Models\User;
use App\Support\FeatureFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SalesAttendanceLeaveAccess
{
    public function __construct(
        private readonly SalesAttendanceService $attendance,
        private readonly WorkspaceAccessService $workspace,
        private readonly OrganizationGraphModeService $graphMode,
    ) {}

    public function canRequest(User $user): bool
    {
        return $this->attendance->isEligible($user) && $user->hasPermission('sales_attendance.request_leave');
    }

    public function canReview(User $user): bool
    {
        return $this->reviewBranches($user) !== [];
    }

    /** @return Collection<int, SalesAttendanceLeave> */
    public function pending(User $user): Collection
    {
        $branches = $this->reviewBranches($user);
        if ($branches === []) {
            return collect();
        }

        $query = SalesAttendanceLeave::query()
            ->where('status', 'pending')
            ->whereIn('branch_id', $branches)
            ->where('user_id', '!=', $user->id);

        if (! $user->isSuperadmin()) {
            $candidates = (clone $query)->get(['id', 'user_id', 'branch_id']);
            $query->whereKey($this->forCurrentTeam($user, $candidates)->pluck('id')->all());
        }

        return $query->with(['user', 'branch'])->orderBy('id')->get();
    }

    public function pendingCount(User $user): int
    {
        $branches = $this->reviewBranches($user);
        if ($branches === []) {
            return 0;
        }

        $query = SalesAttendanceLeave::query()
            ->where('status', 'pending')
            ->whereIn('branch_id', $branches)
            ->where('user_id', '!=', $user->id);

        if ($user->isSuperadmin()) {
            return $query->count();
        }

        $candidates = $query->get(['id', 'user_id', 'branch_id']);

        return $this->forCurrentTeam($user, $candidates)->count();
    }

    public function canDecide(User $user, SalesAttendanceLeave $leave): bool
    {
        return $user->id !== $leave->user_id
            && in_array((int) $leave->branch_id, $this->authorityBranches($user), true)
            && ($user->isSuperadmin() || $this->forCurrentTeam($user, collect([$leave]))->isNotEmpty());
    }

    /** @return list<int> */
    private function reviewBranches(User $user): array
    {
        return array_values(array_filter($this->authorityBranches($user),
            fn (int $id): bool => FeatureFlag::enabledForBranch('sales_attendance_ojt', $id)));
    }

    /** @return list<int> */
    private function authorityBranches(User $user): array
    {
        if (! $this->isAuthorityEligible($user)) {
            return [];
        }

        if ($user->isSuperadmin()) {
            return Branch::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return $this->workspace->accessibleBranchIds($user);
    }

    /**
     * Relasi mengikuti cabang Sales saat ini, sedangkan hak akses mengikuti cabang pengajuan.
     *
     * @param  Collection<int, SalesAttendanceLeave>  $leaves
     * @return Collection<int, SalesAttendanceLeave>
     */
    private function forCurrentTeam(User $actor, Collection $leaves): Collection
    {
        if ($leaves->isEmpty()) {
            return $leaves;
        }

        $sales = User::query()->whereKey($leaves->pluck('user_id')->unique()->all())
            ->where('account_status', AccountStatus::Active->value)->where('is_active', true)
            ->whereHas('role', fn (Builder $query) => $query->where('slug', 'sales'))
            ->get(['id', 'branch_id', 'supervisor_user_id'])->keyBy('id');
        [$graph, $legacy] = $sales->partition(fn (User $owner): bool => $this->graphMode->isGraph($actor, $owner->branch_id));
        $legacy->load('currentSalesCoordinators.role.permissions', 'currentSalesCoordinators.branches');

        // Berbeda dari rekap, semua koordinator aktif boleh memutuskan (WP-2.62).
        $teams = OrganizationAssignment::query()->currentSalesTeam()->whereIn('user_id', $graph->keys())
            ->with('parent.role.permissions', 'parent.branches')->get()->groupBy('user_id');
        $reports = OrganizationAssignment::query()->current()->whereIn('user_id', $graph->keys())
            ->get()->groupBy('user_id');

        $isCoordinator = $actor->hasPrimaryRole('sales_coordinator');

        return $leaves->filter(function (SalesAttendanceLeave $leave) use ($actor, $isCoordinator, $sales, $graph, $teams, $reports): bool {
            $owner = $sales->get($leave->user_id);
            if (! $owner) {
                return false;
            }

            if ($graph->has($owner->id)) {
                $parents = $reports->get($owner->id, collect());
                $supervisorId = $parents->count() === 1 && $parents->first()->branch_id === $owner->branch_id
                    ? $parents->first()->parent_user_id : null;
                $coordinators = $teams->get($owner->id, collect())
                    ->where('branch_id', $owner->branch_id)->pluck('parent')->where('branch_id', $owner->branch_id);
            } else {
                $supervisorId = $owner->supervisor_user_id;
                $coordinators = $owner->currentSalesCoordinators;
            }

            if ($isCoordinator) {
                return $coordinators->contains('id', $actor->id);
            }
            if ($supervisorId !== $actor->id) {
                return false;
            }

            foreach ($coordinators as $coordinator) {
                if ($coordinator->hasPrimaryRole('sales_coordinator')
                    && $this->isAuthorityEligible($coordinator)
                    && $this->canAccessLoadedBranch($coordinator, (int) $leave->branch_id)) {
                    return false;
                }
            }

            return true;
        });
    }

    private function isAuthorityEligible(User $user): bool
    {
        return $user->isAccountActive() && $user->is_active && $user->email_verified_at !== null
            && ! $user->must_change_password
            && ($user->isSuperadmin() || $user->hasPrimaryRole(['sales_coordinator', 'supervisor', 'branch_manager']))
            && $user->hasPermission('sales_attendance.approve_leave');
    }

    private function canAccessLoadedBranch(User $user, int $branchId): bool
    {
        if (! $this->isAuthorityEligible($user)) {
            return false;
        }

        if ($user->isSuperadmin() || $user->canViewAllBranches()) {
            return true;
        }

        $membership = $user->relationLoaded('branches')
            ? $user->branches->firstWhere('id', $branchId)?->pivot
            : null;
        if ($membership !== null) {
            return (bool) $membership->is_current && (bool) $membership->can_view;
        }

        return (int) $user->branch_id === $branchId;
    }
}
