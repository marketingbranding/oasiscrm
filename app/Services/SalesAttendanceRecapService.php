<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\SalesAttendanceStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class SalesAttendanceRecapService
{
    public function __construct(
        private readonly SalesTeamScopeService $teamScope,
        private readonly OrganizationGraphModeService $graphMode,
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
        return $this->recapScope($actor)['branches'];
    }

    /**
     * Tim mengikuti cabang Sales saat ini, terpisah dari filter cabang catatan.
     *
     * @return array{branches:list<int>,team:?list<int>}
     */
    private function recapScope(User $actor): array
    {
        if (! $this->canAccessRecap($actor)) {
            return ['branches' => [], 'team' => []];
        }

        $workspace = $actor->isSuperadmin() || $actor->hasPrimaryRole('pusat')
            ? Branch::query()->where('is_active', true)->pluck('id')->all()
            : $this->workspaceAccess->accessibleBranchIds($actor);
        $branches = array_values(array_filter($workspace,
            fn (int $id): bool => FeatureFlag::enabledForBranch('sales_attendance_ojt', $id)
        ));
        $team = $branches && $actor->hasPrimaryRole('sales_coordinator') ? $this->coordinatorTeamIds($actor) : null;

        return ['branches' => $team === [] ? [] : $branches, 'team' => $team];
    }

    public function canViewAttendance(User $actor, SalesAttendance $attendance): bool
    {
        $scope = $this->recapScope($actor);

        return in_array((int) $attendance->branch_id, $scope['branches'], true)
            && ($scope['team'] === null || in_array((int) $attendance->user_id, $scope['team'], true));
    }

    /**
     * Satu baris per sales pada tanggal tertentu. Sales OJT aktif tanpa
     * catatan tetap tampil pada hari kerja; pada hari libur hanya yang
     * absen. Catatan dari orang yang sudah tidak OJT tetap disertakan.
     *
     * @return array{rows:list<array{user:User,branch:?Branch,attendance:?SalesAttendance,is_free_day:bool,status:string}>,summary:array{checked_in:int,late:int,not_yet:int,izin:int,sakit:int,pending:int}}
     */
    public function rows(User $actor, CarbonImmutable $date, ?int $branchId = null, ?string $name = null): array
    {
        $date = $date->setTimezone(config('app.timezone'));
        ['branches' => $branchIds, 'team' => $teamSalesIds] = $this->recapScope($actor);
        if ($branchId !== null) {
            $branchIds = array_values(array_intersect($branchIds, [$branchId]));
        }

        $freeDayByBranch = [];
        foreach ($branchIds as $id) {
            $freeDayByBranch[$id] = $this->calendar->schedule($date, $id)['is_free_day'];
        }

        $workingBranches = array_keys($freeDayByBranch, false, true);
        $daily = SalesAttendance::query()->whereDate('attendance_date', $date->toDateString())->whereNotNull('check_in_at');
        $activeLeave = SalesAttendanceLeave::query()->active()->covering($date->toDateString());
        $attendances = (clone $daily)
            ->with(['user', 'branch'])
            ->whereIn('branch_id', $branchIds)
            ->when($teamSalesIds !== null, fn (Builder $query) => $query->whereIn('user_id', $teamSalesIds))
            ->get();

        $rows = [];
        foreach ($attendances as $attendance) {
            if (! $attendance->user) {
                continue;
            }
            $rows[] = [
                'user' => $attendance->user,
                'branch' => $attendance->branch,
                'attendance' => $attendance,
                'is_free_day' => $freeDayByBranch[$attendance->branch_id],
                'status' => 'checked_in',
            ];
        }

        // Absen di cabang mana pun mengalahkan pengajuan di cabang asal.
        $checkedInIds = $daily->select('user_id');
        $leaves = (clone $activeLeave)
            ->with(['user:id,name', 'branch:id,name'])
            ->whereIn('branch_id', $workingBranches)
            ->whereNotIn('user_id', $checkedInIds)
            ->when($teamSalesIds !== null, fn (Builder $query) => $query->whereIn('user_id', $teamSalesIds))
            ->get(['user_id', 'branch_id', 'status', 'type']);

        foreach ($leaves as $leave) {
            if (! $leave->user) {
                continue;
            }
            $rows[] = [
                'user' => $leave->user,
                'branch' => $leave->branch,
                'attendance' => null,
                'is_free_day' => false,
                'status' => $leave->status === 'approved' ? $leave->type : 'pending',
            ];
        }

        // Setelah mutasi, pengajuan aktif tetap berlaku meski flag cabang asal mati.
        $candidates = User::query()
            ->with('branch')
            ->whereIn('branch_id', $workingBranches)
            ->whereNotIn('id', $checkedInIds)
            ->whereNotIn('id', $activeLeave->select('user_id'))
            ->when($teamSalesIds !== null, fn (Builder $query) => $query->whereIn('id', $teamSalesIds))
            ->when($date->endOfDay()->isPast(), fn (Builder $query) => $query->where('created_at', '<', $date->addDay()->startOfDay()))
            ->whereHas('role', fn (Builder $role) => $role->where('slug', 'sales'))
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->where('sales_category', SalesCategory::Ojt->value)
            ->get();

        foreach ($candidates as $user) {
            $rows[] = [
                'user' => $user,
                'branch' => $user->branch,
                'attendance' => null,
                'is_free_day' => false,
                'status' => 'not_yet',
            ];
        }

        if (filled($name)) {
            $needle = mb_strtolower($name);
            $rows = array_values(array_filter($rows, fn (array $row): bool => str_contains(mb_strtolower($row['user']->name), $needle)));
        }
        usort($rows, fn (array $a, array $b): int => [$a['branch']?->name ?? '', $a['user']->name] <=> [$b['branch']?->name ?? '', $b['user']->name]);

        $counts = array_count_values(array_column($rows, 'status'));

        return [
            'rows' => $rows,
            'summary' => [
                'checked_in' => $counts['checked_in'] ?? 0,
                'late' => count(array_filter($rows, fn (array $row): bool => ! $row['is_free_day'] && $row['attendance']?->check_in_status === SalesAttendanceStatus::Late)),
                'not_yet' => $counts['not_yet'] ?? 0,
                'izin' => $counts['izin'] ?? 0,
                'sakit' => $counts['sakit'] ?? 0,
                'pending' => $counts['pending'] ?? 0,
            ],
        ];
    }

    /**
     * Saat graf aktif sebagian, gunakan mode cabang Sales sekarang, bukan
     * cabang absen atau cabang yang boleh dibuka koordinator.
     *
     * @return list<int>
     */
    private function coordinatorTeamIds(User $actor): array
    {
        if ($this->graphMode->configuredMode() !== 'graph') {
            return $this->teamScope->currentSalesQuery($actor)->pluck('users.id')->all();
        }

        $ids = [];
        foreach (Branch::query()->pluck('id') as $branchId) {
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
