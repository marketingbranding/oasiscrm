<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * WP-2.29: satu sumber kebenaran untuk "siapa boleh memakai aksi koordinator
 * terhadap Sales ini". Koordinator memakai timnya sendiri; SPV dan BM hanya
 * sebagai fallback untuk Sales tanpa koordinator aktif.
 */
class FallbackCoordinatorService
{
    public function __construct(private readonly CoordinatorLeadTeamService $teams) {}

    public function isLeader(User $actor): bool
    {
        return $actor->hasPrimaryRole(['sales_coordinator', 'supervisor', 'branch_manager']);
    }

    public function canActFor(User $actor, User $sales): bool
    {
        if (! $this->isLeader($actor)
            || ! $actor->is_active
            || ! $actor->isAccountActive()
            || ! $sales->is_active
            || ! $sales->isAccountActive()
            || ! $sales->isSales()
            || (int) $actor->id === (int) $sales->id) {
            return false;
        }

        if ($actor->hasPrimaryRole('sales_coordinator')) {
            return $actor->hasPermission('sales_pocketbook.manage_team')
                && $this->teams->contains($actor, $sales);
        }

        if ($this->hasActiveCoordinator($sales)) {
            return false;
        }

        if ($actor->hasPrimaryRole('supervisor')) {
            return (int) $sales->supervisor_user_id === (int) $actor->id;
        }

        // BM hanya untuk Sales "Langsung ke BM": tanpa koordinator aktif
        // dan tidak tersambung ke SPV aktif.
        return ! $this->hasActiveSupervisor($sales)
            && $sales->branch_id !== null
            && (int) $sales->branch_id === (int) $actor->branch_id;
    }

    public function hasActiveCoordinator(User $sales): bool
    {
        return SalesCoordinatorSales::query()
            ->current()
            ->withValidRoles()
            ->where('sales_user_id', $sales->id)
            ->whereHas('coordinator', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('account_status', AccountStatus::Active->value))
            ->exists();
    }

    public function hasActiveSupervisor(User $sales): bool
    {
        if ($sales->supervisor_user_id === null) {
            return false;
        }

        $supervisor = User::query()->with('role:id,slug')->find($sales->supervisor_user_id);

        return $supervisor !== null
            && $supervisor->is_active
            && $supervisor->isAccountActive()
            && $supervisor->hasPrimaryRole('supervisor');
    }

    public function positionLabel(User $actor): string
    {
        return match (true) {
            $actor->hasPrimaryRole('supervisor') => 'SPV',
            $actor->hasPrimaryRole('branch_manager') => 'BM',
            $actor->hasPrimaryRole('sales_coordinator') => 'Koordinator',
            default => 'Atasan',
        };
    }
}
