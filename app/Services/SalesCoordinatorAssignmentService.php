<?php

namespace App\Services;

use App\Exceptions\OrganizationAssignmentConflictException;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesCoordinatorAssignmentService
{
    public function __construct(private readonly OrganizationGraphService $graph) {}

    public function sync(User $coordinator, array $salesIds): void
    {
        $selected = collect($salesIds)->map(fn ($id) => (int) $id)->unique()->values();
        if (! $coordinator->hasPrimaryRole('sales_coordinator')) {
            return;
        }

        DB::transaction(function () use ($coordinator, $selected): void {
            $selectedUsers = User::query()
                ->whereIn('id', $selected)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $lockedCoordinator = User::query()->lockForUpdate()->findOrFail($coordinator->id);

            foreach ($selected as $salesId) {
                $sales = $selectedUsers->get($salesId);
                if (! $sales instanceof User) {
                    throw ValidationException::withMessages(['sales_ids' => "Pengguna Sales {$salesId} tidak ditemukan."]);
                }
                $this->graph->validateSalesTeamMember($sales, $lockedCoordinator);
            }

            $current = SalesCoordinatorSales::query()
                ->where('coordinator_user_id', $lockedCoordinator->id)
                ->current()
                ->lockForUpdate()
                ->get();
            $current->whereNotIn('sales_user_id', $selected)->each(fn (SalesCoordinatorSales $assignment) => $this->end($assignment));

            foreach ($selectedUsers as $sales) {
                $this->assign($sales, $lockedCoordinator);
            }
        });
    }

    public function closeSalesCoordinator(User $sales, User $coordinator, ?User $actor = null, ?string $reason = null): void
    {
        SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinator->id)
            ->current()
            ->with(['coordinator', 'sales'])
            ->lockForUpdate()
            ->get()
            ->each(fn (SalesCoordinatorSales $assignment) => $this->end($assignment, $actor, $reason));
    }

    public function syncSalesCoordinator(User $sales, ?User $coordinator, ?User $actor = null, ?string $reason = null): void
    {
        if ($coordinator !== null) {
            $this->assign($sales, $coordinator, $actor);

            return;
        }

        SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->current()
            ->with(['coordinator', 'sales'])
            ->get()
            ->each(fn (SalesCoordinatorSales $assignment) => $this->end($assignment, $actor, $reason));
    }

    public function assign(User $sales, User $coordinator, ?User $actor = null): SalesCoordinatorSales
    {
        if (! $sales->hasPrimaryRole('sales') || ! $coordinator->hasPrimaryRole('sales_coordinator')) {
            throw ValidationException::withMessages([
                'sales_coordinator_email' => 'Assignment operasional membutuhkan primary role sales dan sales_coordinator.',
            ]);
        }

        if (! $coordinator->is_active || ! $coordinator->isAccountActive()) {
            throw ValidationException::withMessages([
                'coordinator_user_id' => 'Sales dan Koordinator Tim harus merupakan pengguna aktif.',
            ]);
        }

        if (blank($sales->branch_id) || blank($coordinator->branch_id) || (int) $sales->branch_id !== (int) $coordinator->branch_id) {
            throw ValidationException::withMessages([
                'coordinator_user_id' => 'Sales dan Koordinator Tim harus berada pada cabang utama yang sama.',
            ]);
        }

        return DB::transaction(function () use ($actor, $coordinator, $sales): SalesCoordinatorSales {
            $lockedSales = User::query()->lockForUpdate()->findOrFail($sales->id);
            $current = SalesCoordinatorSales::query()->where('sales_user_id', $lockedSales->id)->current()->lockForUpdate()->get();
            $same = $current->firstWhere('coordinator_user_id', $coordinator->id);

            $this->graph->assignSalesTeamMember($lockedSales, $coordinator, actor: $actor, source: 'legacy_sales_coordinator');
            $current->where('coordinator_user_id', '!=', $coordinator->id)
                ->each(fn (SalesCoordinatorSales $assignment) => $this->end($assignment, $actor));

            if ($same !== null) {
                return $same;
            }

            return SalesCoordinatorSales::create([
                'coordinator_user_id' => $coordinator->id,
                'sales_user_id' => $sales->id,
                'is_active' => true,
                'started_at' => today(),
            ]);
        });
    }

    /**
     * Move one Sales user to another coordinator. The expected current
     * coordinator is re-checked under lock; a mismatch is a conflict so the
     * caller can ask the user to reload instead of overwriting newer work.
     */
    public function moveSales(User $actor, User $sales, User $coordinator, ?int $expectedCoordinatorId): ?User
    {
        $sales->loadMissing('role');
        $coordinator->loadMissing('role');
        $this->assertMovableSales($sales, 'coordinator_user_id');
        $this->assertDestinationCoordinator($coordinator, $sales, 'coordinator_user_id');

        return DB::transaction(function () use ($actor, $coordinator, $expectedCoordinatorId, $sales): ?User {
            $lockedSales = User::query()->with('role')->lockForUpdate()->findOrFail($sales->id);
            $lockedCoordinator = User::query()->with('role')->lockForUpdate()->findOrFail($coordinator->id);
            $this->assertMovableSales($lockedSales, 'coordinator_user_id');
            $this->assertDestinationCoordinator($lockedCoordinator, $lockedSales, 'coordinator_user_id');

            $currentCoordinatorId = $this->currentCoordinatorIdLocked($lockedSales->id);
            if ($currentCoordinatorId !== $expectedCoordinatorId) {
                throw new OrganizationAssignmentConflictException(null);
            }
            if ($currentCoordinatorId === (int) $lockedCoordinator->id) {
                throw ValidationException::withMessages([
                    'coordinator_user_id' => "{$lockedSales->name} sudah berada di tim {$lockedCoordinator->name}.",
                ]);
            }

            $previousCoordinator = $currentCoordinatorId !== null
                ? User::query()->find($currentCoordinatorId)
                : null;

            $this->assign($lockedSales, $lockedCoordinator, $actor);

            return $previousCoordinator;
        });
    }

    /**
     * Move the whole current team of a coordinator to a replacement
     * coordinator atomically. Members are re-read under lock and compared
     * with the member ids the caller confirmed; any drift is a conflict and
     * any validation failure rolls the whole move back.
     *
     * @param  array<int,int>  $expectedMemberIds
     */
    public function replaceCoordinatorTeam(User $actor, User $oldCoordinator, User $newCoordinator, ?int $expectedCoordinatorId, array $expectedMemberIds): int
    {
        $oldCoordinator->loadMissing('role');
        $newCoordinator->loadMissing('role');
        $this->assertDestinationCoordinator($newCoordinator, $oldCoordinator, 'new_coordinator_user_id');
        if ((int) $newCoordinator->id === (int) $oldCoordinator->id) {
            throw ValidationException::withMessages([
                'new_coordinator_user_id' => "{$newCoordinator->name} adalah koordinator yang sama dengan {$oldCoordinator->name}.",
            ]);
        }

        return DB::transaction(function () use ($actor, $expectedCoordinatorId, $expectedMemberIds, $newCoordinator, $oldCoordinator): int {
            $lockedOld = User::query()->with('role')->lockForUpdate()->findOrFail($oldCoordinator->id);
            $lockedNew = User::query()->with('role')->lockForUpdate()->findOrFail($newCoordinator->id);
            $this->assertDestinationCoordinator($lockedNew, $lockedOld, 'new_coordinator_user_id');

            if ($expectedCoordinatorId !== (int) $lockedOld->id) {
                throw new OrganizationAssignmentConflictException(null);
            }

            $actualMemberIds = $this->currentTeamMemberIds($lockedOld->id, lock: true);
            $expectedSorted = collect($expectedMemberIds)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
            if ($expectedSorted !== $actualMemberIds) {
                throw new OrganizationAssignmentConflictException(null);
            }
            if ($actualMemberIds === []) {
                throw ValidationException::withMessages([
                    'new_coordinator_user_id' => "{$lockedOld->name} belum memiliki anggota tim.",
                ]);
            }

            $members = User::query()->with('role')->whereIn('id', $actualMemberIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($members as $member) {
                $this->assertMovableSales($member, 'new_coordinator_user_id');
                $this->assertDestinationCoordinator($lockedNew, $member, 'new_coordinator_user_id');
            }

            foreach ($members as $member) {
                $this->assign($member, $lockedNew, $actor);
            }

            return $members->count();
        });
    }

    /** @return array<int,int> */
    public function currentTeamMemberIds(User|int $coordinator, bool $lock = false): array
    {
        $coordinatorId = $coordinator instanceof User ? (int) $coordinator->id : $coordinator;

        return SalesCoordinatorSales::query()
            ->where('coordinator_user_id', $coordinatorId)
            ->current()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('sales_user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function currentCoordinatorIdLocked(int $salesId): ?int
    {
        $current = SalesCoordinatorSales::query()
            ->where('sales_user_id', $salesId)
            ->current()
            ->lockForUpdate()
            ->get();

        if ($current->count() > 1) {
            throw new OrganizationAssignmentConflictException(null);
        }

        return $current->isEmpty() ? null : (int) $current->first()->coordinator_user_id;
    }

    private function assertMovableSales(User $sales, string $field): void
    {
        if (! $sales->hasPrimaryRole('sales')) {
            throw ValidationException::withMessages([
                $field => "{$sales->name} bukan pengguna Sales.",
            ]);
        }

        if (! $sales->is_active || ! $sales->isAccountActive()) {
            throw ValidationException::withMessages([
                $field => "{$sales->name} bukan pengguna Sales aktif.",
            ]);
        }
    }

    private function assertDestinationCoordinator(User $coordinator, User $referenceUser, string $field): void
    {
        if (! $coordinator->hasPrimaryRole('sales_coordinator')) {
            throw ValidationException::withMessages([
                $field => "{$coordinator->name} bukan Koordinator Sales.",
            ]);
        }

        if (! $coordinator->is_active || ! $coordinator->isAccountActive()) {
            throw ValidationException::withMessages([
                $field => "{$coordinator->name} bukan Koordinator Sales aktif.",
            ]);
        }

        if (blank($coordinator->branch_id) || blank($referenceUser->branch_id) || (int) $coordinator->branch_id !== (int) $referenceUser->branch_id) {
            throw ValidationException::withMessages([
                $field => "{$coordinator->name} berada di cabang utama berbeda dari {$referenceUser->name}.",
            ]);
        }
    }

    private function end(SalesCoordinatorSales $assignment, ?User $actor = null, ?string $reason = null): void
    {
        $assignment->loadMissing(['coordinator', 'sales']);
        $this->graph->closeSalesTeamMember($assignment->sales, $assignment->coordinator, $reason ?? 'Sales Coordinator mapping berakhir.', $actor);
        $assignment->update(['is_active' => false, 'ended_at' => today()]);
    }
}
