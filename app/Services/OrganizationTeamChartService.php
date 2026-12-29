<?php

namespace App\Services;

use App\Models\OrganizationAssignment;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Read-only team chart for the organization workspace.
 *
 * The caller supplies users that are already scoped by
 * OrganizationScopeService::visibleUsersQuery(). This service only groups
 * those users by primary branch and resolves the supervisor link and the
 * Sales -> Coordinator link according to the effective organization graph
 * mode. It never writes data and never widens that scope.
 */
class OrganizationTeamChartService
{
    public function __construct(
        private readonly OrganizationGraphModeService $mode,
        private readonly ReportingHierarchyService $hierarchy,
    ) {}

    /**
     * @param  Collection<int, User>  $users
     * @return array<int, array{branch_id:?int, branch_name:string, user_count:int, summary:array<string,int>, roots:array<int,array<string,mixed>>}>
     */
    public function build(User $actor, Collection $users, ?int $selectedBranchId = null): array
    {
        $activeUsers = $users
            ->filter(fn (User $user): bool => $user->is_active && $user->isAccountActive())
            ->values();
        $usersById = $activeUsers->keyBy('id');

        $groups = $activeUsers->groupBy(fn (User $user): string => $user->branch_id === null ? 'none' : (string) $user->branch_id);

        $chart = $groups->map(function (Collection $groupUsers, string $groupKey) use ($actor, $usersById, $selectedBranchId): array {
            $branchId = $groupKey === 'none' ? null : (int) $groupKey;
            $branchName = $groupUsers->first()?->branch?->name ?? 'Tanpa cabang utama';

            return $this->chartForBranch($actor, $groupUsers, $usersById, $branchId, $branchName, $selectedBranchId);
        })->values();

        return $chart
            ->sortBy(fn (array $group): string => $group['branch_id'] === null ? 'zzzz' : $group['branch_name'])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, User>  $groupUsers
     * @param  Collection<int, User>  $usersById
     * @return array{branch_id:?int, branch_name:string, user_count:int, summary:array<string,int>, roots:array<int,array<string,mixed>>}
     */
    private function chartForBranch(User $actor, Collection $groupUsers, Collection $usersById, ?int $branchId, string $branchName, ?int $selectedBranchId): array
    {
        $effectiveMode = $this->mode->modeFor($actor, $branchId ?? $selectedBranchId ?? $actor->branch_id);
        $isGraphMode = $effectiveMode === 'graph';

        $reportingParentByUserId = $isGraphMode
            ? $this->graphReportingParentIds($groupUsers)
            : $groupUsers->mapWithKeys(fn (User $user): array => [$user->id => $user->supervisor_user_id !== null ? (int) $user->supervisor_user_id : null])->all();

        $salesUsers = $groupUsers->filter(fn (User $user): bool => $user->hasPrimaryRole('sales'));
        $coordinatorBySalesId = $salesUsers->isEmpty()
            ? []
            : ($isGraphMode ? $this->graphCoordinatorIds($salesUsers) : $this->legacyCoordinatorIds($salesUsers));

        $infos = $groupUsers->mapWithKeys(function (User $user) use ($coordinatorBySalesId, $reportingParentByUserId, $usersById): array {
            $reportingParentId = $reportingParentByUserId[$user->id] ?? null;
            $reportingParent = $reportingParentId !== null ? $usersById->get($reportingParentId) : null;
            $coordinatorId = $user->hasPrimaryRole('sales')
                ? ($coordinatorBySalesId[$user->id] ?? null)
                : null;
            $coordinator = $coordinatorId !== null ? $usersById->get($coordinatorId) : null;
            $isSales = $user->hasPrimaryRole('sales');

            $crossBranch = ($reportingParent !== null && $reportingParent->branch_id !== $user->branch_id)
                || ($coordinator !== null && $coordinator->branch_id !== $user->branch_id);

            $sameBranchCoordinatorId = $coordinator !== null && $coordinator->branch_id === $user->branch_id ? (int) $coordinator->id : null;
            $sameBranchReportingParentId = $reportingParent !== null && $reportingParent->branch_id === $user->branch_id ? (int) $reportingParent->id : null;

            return [$user->id => [
                'user' => $user,
                'role_slug' => $user->role?->slug,
                'rank' => $this->hierarchy->roleRank($user),
                'effective_parent_id' => $sameBranchCoordinatorId ?? $sameBranchReportingParentId,
                'reporting_parent' => $reportingParent,
                'coordinator' => $coordinator,
                'coordinator_id' => $coordinatorId,
                'without_coordinator' => $isSales && $coordinator === null,
                'without_supervisor' => in_array($user->role?->slug, ['sales_coordinator', 'supervisor'], true) && $reportingParentId === null,
                'cross_branch' => $crossBranch,
            ]];
        });

        $infos = $this->breakParentCycles($infos);
        $memberCountByCoordinatorId = $salesUsers
            ->filter(fn (User $sales): bool => isset($infos[$sales->id]) && $infos[$sales->id]['coordinator'] instanceof User && $infos[$sales->id]['coordinator']->branch_id === $sales->branch_id)
            ->groupBy(fn (User $sales): int => (int) $infos[$sales->id]['coordinator']->id)
            ->map(fn (Collection $rows): int => $rows->count())
            ->all();

        $sortedGroupUsers = $groupUsers
            ->sortBy([fn (User $user): int => -$infos[$user->id]['rank'], fn (User $user): string => $user->name])
            ->values();

        $childrenByParentId = [];
        $rootUserIds = [];
        foreach ($sortedGroupUsers as $user) {
            $parentId = $infos[$user->id]['effective_parent_id'];
            if ($parentId !== null && $parentId !== $user->id && $infos->has($parentId)) {
                $childrenByParentId[$parentId][] = $user->id;
            } else {
                $rootUserIds[] = $user->id;
            }
        }

        $buildNode = function (int $userId) use (&$buildNode, $childrenByParentId, $infos, $memberCountByCoordinatorId): array {
            $node = $this->node($infos[$userId], $memberCountByCoordinatorId);
            $node['children'] = collect($childrenByParentId[$userId] ?? [])
                ->sortBy([
                    fn (int $childId): int => -$infos[$childId]['rank'],
                    fn (int $childId): string => (string) $infos[$childId]['user']->name,
                ])
                ->map(fn (int $childId): array => $buildNode($childId))
                ->values()
                ->all();

            return $node;
        };

        $roots = collect($rootUserIds)
            ->sortBy([
                fn (int $userId): int => -$infos[$userId]['rank'],
                fn (int $userId): string => (string) $infos[$userId]['user']->name,
            ])
            ->map(fn (int $userId): array => $buildNode($userId))
            ->values()
            ->all();

        $coordinators = $groupUsers->filter(fn (User $user): bool => $user->hasPrimaryRole('sales_coordinator'));

        return [
            'branch_id' => $branchId,
            'branch_name' => $branchName,
            'user_count' => $groupUsers->count(),
            'summary' => [
                'sales_tanpa_koordinator' => $infos->where('without_coordinator', true)->count(),
                'koordinator_tanpa_anggota' => $coordinators->filter(fn (User $user): bool => ($memberCountByCoordinatorId[$user->id] ?? 0) === 0)->count(),
                'pimpinan_tanpa_atasan' => $infos->where('without_supervisor', true)->count(),
                'cabang_berbeda' => $infos->where('cross_branch', true)->count(),
            ],
            'roots' => $roots,
        ];
    }

    /** @param array<string,mixed> $info @return array<string,mixed> */
    private function node(array $info, array $memberCountByCoordinatorId): array
    {
        /** @var User $user */
        $user = $info['user'];
        $isCoordinator = $user->hasPrimaryRole('sales_coordinator');

        return [
            'user' => $user,
            'children' => [],
            'member_count' => $isCoordinator ? (int) ($memberCountByCoordinatorId[$user->id] ?? 0) : 0,
            'is_coordinator' => $isCoordinator,
            'primary_project_name' => $isCoordinator ? $this->primaryProjectName($user) : null,
            'sales_category_label' => $user->hasPrimaryRole('sales')
                ? ($user->sales_category?->label() ?? 'Belum ditentukan')
                : null,
            'coordinator_name' => $info['coordinator'] instanceof User ? $info['coordinator']->name : null,
            'supervisor_name' => $info['reporting_parent'] instanceof User ? $info['reporting_parent']->name : null,
            'without_coordinator' => (bool) $info['without_coordinator'],
            'without_supervisor' => (bool) $info['without_supervisor'],
            'cross_branch' => (bool) $info['cross_branch'],
        ];
    }

    private function primaryProjectName(User $user): ?string
    {
        $today = today()->toDateString();
        $currentProjects = $user->assignedProjects
            ->filter(fn ($project): bool => (bool) ($project->pivot->is_active ?? true)
                && (bool) ($project->is_active ?? true)
                && (($project->pivot->assignment_start_date ?? null) === null || substr((string) $project->pivot->assignment_start_date, 0, 10) <= $today)
                && (($project->pivot->assignment_end_date ?? null) === null || substr((string) $project->pivot->assignment_end_date, 0, 10) >= $today))
            ->values();

        $primaryProjects = $currentProjects->filter(fn ($project): bool => (bool) ($project->pivot->is_primary ?? false));

        if ($primaryProjects->count() === 1) {
            return $primaryProjects->first()?->project_name;
        }

        return $currentProjects->count() === 1 ? $currentProjects->first()?->project_name : null;
    }

    /**
     * @param  Collection<int, User>  $salesUsers
     * @return array<int,int|null>
     */
    private function legacyCoordinatorIds(Collection $salesUsers): array
    {
        $mappings = SalesCoordinatorSales::query()
            ->current()
            ->withValidRoles()
            ->whereIn('sales_user_id', $salesUsers->pluck('id'))
            ->get(['coordinator_user_id', 'sales_user_id']);

        return $this->uniqueParentByUserId($mappings->map(fn (SalesCoordinatorSales $mapping): array => [
            'user_id' => (int) $mapping->sales_user_id,
            'parent_user_id' => (int) $mapping->coordinator_user_id,
        ])->all());
    }

    /**
     * @param  Collection<int, User>  $salesUsers
     * @return array<int,int|null>
     */
    private function graphCoordinatorIds(Collection $salesUsers): array
    {
        $assignments = OrganizationAssignment::query()
            ->currentSalesTeam()
            ->whereIn('user_id', $salesUsers->pluck('id'))
            ->get(['user_id', 'parent_user_id']);

        return $this->uniqueParentByUserId($assignments->map(fn (OrganizationAssignment $assignment): array => [
            'user_id' => (int) $assignment->user_id,
            'parent_user_id' => (int) $assignment->parent_user_id,
        ])->all());
    }

    /** @param Collection<int, User> $users @return array<int,int|null> */
    private function graphReportingParentIds(Collection $users): array
    {
        $assignments = OrganizationAssignment::query()
            ->current()
            ->whereIn('user_id', $users->pluck('id'))
            ->get(['user_id', 'parent_user_id']);

        return $this->uniqueParentByUserId($assignments->map(fn (OrganizationAssignment $assignment): array => [
            'user_id' => (int) $assignment->user_id,
            'parent_user_id' => (int) $assignment->parent_user_id,
        ])->all());
    }

    /**
     * Ambiguous current assignments are treated as absent, mirroring
     * SalesTeamScopeService and OrganizationGraphService.
     *
     * @param  array<int, array{user_id:int,parent_user_id:int}>  $rows
     * @return array<int,int|null>
     */
    private function uniqueParentByUserId(array $rows): array
    {
        $grouped = collect($rows)->groupBy('user_id');

        return $grouped->map(function (Collection $group): ?int {
            if ($group->count() !== 1) {
                return null;
            }

            return (int) $group->first()['parent_user_id'];
        })->all();
    }

    /**
     * Break each parent cycle once so every user stays reachable exactly once.
     *
     * @param  Collection<int, array<string,mixed>>  $infos
     * @return Collection<int, array<string,mixed>>
     */
    private function breakParentCycles(Collection $infos): Collection
    {
        $state = [];

        foreach ($infos->keys() as $startId) {
            $path = [];
            $currentId = $startId;
            while ($currentId !== null && isset($infos[$currentId])) {
                if (($state[$currentId] ?? null) === 'done') {
                    break;
                }
                if (in_array($currentId, $path, true)) {
                    $cycleStart = array_search($currentId, $path, true);
                    if ($cycleStart !== false) {
                        $breakId = $path[$cycleStart];
                        $breakInfo = $infos->get($breakId);
                        $breakInfo['effective_parent_id'] = null;
                        $infos->put($breakId, $breakInfo);
                    }
                    break;
                }
                $path[] = $currentId;
                $currentId = $infos[$currentId]['effective_parent_id'];
            }
            foreach ($path as $id) {
                $state[$id] = 'done';
            }
        }

        return $infos;
    }
}
