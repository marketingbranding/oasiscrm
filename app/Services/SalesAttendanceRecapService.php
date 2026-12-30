<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\SalesAttendanceStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class SalesAttendanceRecapService
{
    public function __construct(
        private readonly SalesTeamScopeService $teamScope,
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesWorkCalendarService $calendar,
    ) {}

    /**
     * Hak lihat rekap berdasarkan permission terdaftar dan kategori peran.
     * Role staff hanya lolos bila merupakan admin cabang; sales, manager,
     * ass_manager, dan staff tipe lain tidak pernah lolos.
     */
    public function canAccessRecap(User $actor): bool
    {
        if (! $actor->hasPermission('sales_attendance.view_recap')) {
            return false;
        }

        if ($actor->isSuperadmin() || $actor->hasPrimaryRole('pusat')) {
            return true;
        }

        if ($actor->hasPrimaryRole(['sales_coordinator', 'supervisor', 'branch_manager'])) {
            return true;
        }

        return $actor->isAdminCabang();
    }

    /**
     * Akses halaman penuh: kategori lolos dan ada cabang dalam lingkup
     * yang flag absensinya aktif.
     */
    public function canAccess(User $actor): bool
    {
        return $this->canAccessRecap($actor) && $this->visibleBranchIds($actor) !== [];
    }

    /**
     * Cabang yang boleh dilihat pada rekap, selalu dibatasi flag
     * sales_attendance_ojt per cabang.
     *
     * @return list<int>
     */
    public function visibleBranchIds(User $actor): array
    {
        if (! $this->canAccessRecap($actor)) {
            return [];
        }

        $branchIds = match (true) {
            $actor->isSuperadmin() || $actor->hasPrimaryRole('pusat') => Branch::query()->where('is_active', true)->pluck('id')->all(),
            $actor->hasPrimaryRole('sales_coordinator') => $this->coordinatorVisibleBranchIds($actor),
            default => $this->workspaceAccess->accessibleBranchIds($actor),
        };

        return collect($branchIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => FeatureFlag::enabledForBranch('sales_attendance_ojt', $id))
            ->unique()
            ->values()
            ->all();
    }

    public function canViewAttendance(User $actor, SalesAttendance $attendance): bool
    {
        if (! $this->canAccessRecap($actor)) {
            return false;
        }

        $target = $attendance->user;
        if (! $target || ! in_array((int) $target->branch_id, $this->visibleBranchIds($actor), true)) {
            return false;
        }

        if ($actor->hasPrimaryRole('sales_coordinator')) {
            return $this->teamScope->currentSalesQuery($actor, (int) $target->branch_id)->whereKey($target->id)->exists();
        }

        return true;
    }

    /**
     * Satu baris per sales pada tanggal tertentu. Sales OJT aktif tanpa
     * catatan tetap tampil pada hari kerja; pada hari libur hanya yang
     * absen. Catatan dari orang yang sudah tidak OJT tetap disertakan.
     *
     * @return array{rows:list<array{user:User,attendance:?SalesAttendance,is_free_day:bool}>,summary:array{checked_in:int,late:int,not_yet:int}}
     */
    public function rows(User $actor, CarbonImmutable $date, ?int $branchId = null, ?string $name = null): array
    {
        $date = $date->setTimezone(config('app.timezone'));
        $branchIds = $this->visibleBranchIds($actor);
        if ($branchId !== null) {
            $branchIds = array_values(array_intersect($branchIds, [$branchId]));
        }
        $isCoordinator = $actor->hasPrimaryRole('sales_coordinator');

        $freeDayByBranch = [];
        foreach ($branchIds as $id) {
            $freeDayByBranch[$id] = $this->calendar->schedule($date, $id)['is_free_day'];
        }

        $teamSalesIds = $isCoordinator
            ? $this->coordinatorTeamIds($actor, $branchIds)
            : [];

        $attendances = SalesAttendance::query()
            ->with(['user.branch'])
            ->whereDate('attendance_date', $date->toDateString())
            ->when($isCoordinator, fn (Builder $query) => $query->whereIn('user_id', $teamSalesIds))
            ->when(! $isCoordinator, fn (Builder $query) => $query->whereHas('user', fn (Builder $user) => $user->whereIn('users.branch_id', $branchIds)))
            ->get();

        $rowsByUserId = [];
        foreach ($attendances as $attendance) {
            $user = $attendance->user;
            if (! $user || ! in_array((int) $user->branch_id, $branchIds, true)) {
                continue;
            }
            $rowsByUserId[$user->id] = [
                'user' => $user,
                'attendance' => $attendance,
                'is_free_day' => $freeDayByBranch[(int) $user->branch_id] ?? false,
            ];
        }

        $candidates = $isCoordinator
            ? User::query()->with('branch')->whereIn('id', $teamSalesIds)->whereIn('branch_id', $branchIds)->get()
            : User::query()
                ->with('branch')
                ->whereHas('role', fn (Builder $role) => $role->where('slug', 'sales'))
                ->whereIn('branch_id', $branchIds)
                ->where('account_status', AccountStatus::Active->value)
                ->where('is_active', true)
                ->get();

        foreach ($candidates as $user) {
            if (isset($rowsByUserId[$user->id]) || $user->sales_category !== SalesCategory::Ojt) {
                continue;
            }
            if ($freeDayByBranch[(int) $user->branch_id] ?? true) {
                continue;
            }
            $rowsByUserId[$user->id] = [
                'user' => $user,
                'attendance' => null,
                'is_free_day' => false,
            ];
        }

        $rows = array_values($rowsByUserId);
        if (filled($name)) {
            $needle = mb_strtolower($name);
            $rows = array_values(array_filter($rows, fn (array $row): bool => str_contains(mb_strtolower($row['user']->name), $needle)));
        }
        usort($rows, fn (array $a, array $b): int => [$a['user']->branch?->name ?? '', $a['user']->name] <=> [$b['user']->branch?->name ?? '', $b['user']->name]);

        return [
            'rows' => $rows,
            'summary' => [
                'checked_in' => count(array_filter($rows, fn (array $row): bool => $row['attendance']?->check_in_at !== null)),
                'late' => count(array_filter($rows, fn (array $row): bool => $row['attendance']?->check_in_status === SalesAttendanceStatus::Late)),
                'not_yet' => count(array_filter($rows, fn (array $row): bool => $row['attendance'] === null)),
            ],
        ];
    }

    /**
     * Cabang konteks koordinator yang benar-benar memiliki anggota tim
     * saat ini. Query tim dipanggil per cabang agar pemilihan mode
     * graf/legacy mengikuti cabang tersebut.
     *
     * @return list<int>
     */
    private function coordinatorVisibleBranchIds(User $actor): array
    {
        return collect($this->workspaceAccess->accessibleBranchIds($actor))
            ->filter(fn (int $id): bool => $this->teamScope->currentSalesQuery($actor, $id)->where('users.branch_id', $id)->exists())
            ->values()
            ->all();
    }

    /**
     * ID tim koordinator saat ini, digabung dari query per cabang.
     *
     * @param  list<int>  $branchIds
     * @return list<int>
     */
    private function coordinatorTeamIds(User $actor, array $branchIds): array
    {
        $ids = [];
        foreach ($branchIds as $branchId) {
            $ids = [
                ...$ids,
                ...$this->teamScope->currentSalesQuery($actor, (int) $branchId)
                    ->where('users.branch_id', (int) $branchId)
                    ->pluck('users.id')
                    ->map(fn ($id): int => (int) $id)
                    ->all(),
            ];
        }

        return collect($ids)->unique()->values()->all();
    }
}
