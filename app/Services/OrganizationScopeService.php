<?php

namespace App\Services;

use App\Models\AccessGrant;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\User;
use App\Support\FeatureFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class OrganizationScopeService
{
    private const MODULES = [
        'sales_pocketbook', 'work_planner', 'database', 'consumer_progress', 'bridge_fund', 'expenses',
    ];

    public function __construct(
        private WorkspaceAccessService $workspaceAccess,
        private ReportingHierarchyService $hierarchy,
        private SalesTeamScopeService $salesTeamScope,
        private OrganizationGraphService $graph,
        private OrganizationGraphModeService $mode,
        private OrganizationGraphShadowService $shadow,
        private AccessGrantService $accessGrants,
    ) {}

    private array $scopeCache = [];

    private function cached(string $key, callable $resolver): array
    {
        if (array_key_exists($key, $this->scopeCache)) {
            return $this->scopeCache[$key];
        }

        return $this->scopeCache[$key] = $resolver();
    }

    /** @return array<int> */
    public function visibleUserIds(User $viewer, ?string $module = null, string $action = 'view', ?string $grantModule = null): array
    {
        $workspaceBranchIds = $this->workspaceBranchIds($viewer);
        $hierarchicalMonitoring = $this->hierarchicalMonitoringEnabled($viewer);
        $semanticKey = $this->semanticCacheKey($viewer);

        return $this->cached('users:'.$viewer->id.':'.$module.':'.$action.':'.$grantModule.':'.$semanticKey.':'.implode(',', $workspaceBranchIds), function () use ($viewer, $module, $action, $grantModule, $workspaceBranchIds): array {
            $scopes = $this->scopes($viewer, $module, $action);
            if (in_array('all', $scopes, true) && ! $this->workspaceAccess->isBranchScopedOperator($viewer)) {
                return User::query()->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            if (in_array('all', $scopes, true)) {
                return $this->withSpecialGrants($viewer, $module, $action, $grantModule, $this->authorizedUserIdsForBranches($workspaceBranchIds));
            }

            if ($this->hierarchicalMonitoringEnabled($viewer)
                || (FeatureFlag::enabled('org_hierarchical_monitoring') && $this->isCoordinatorSalesScope($viewer, $module))) {
                return $this->withSpecialGrants($viewer, $module, $action, $grantModule, $this->hierarchicalVisibleUserIds($viewer, $module, $action, $scopes, $workspaceBranchIds));
            }

            if ($this->isSupervisorSalesScope($viewer, $module)) {
                $ids = in_array('own', $scopes, true) ? [(int) $viewer->id] : [];
                if (in_array('team', $scopes, true)) {
                    $ids = [...$ids, ...$this->teamIds($viewer, $module, $this->evaluationBranchId($workspaceBranchIds))];
                }

                return $this->withSpecialGrants($viewer, $module, $action, $grantModule, $ids);
            }

            $ids = in_array('own', $scopes, true) ? [(int) $viewer->id] : [];
            if (in_array('team', $scopes, true)) {
                $ids = [...$ids, ...$this->teamIds($viewer, $module, $this->evaluationBranchId($workspaceBranchIds))];
            }
            if (in_array('branch', $scopes, true)) {
                $branchIds = $this->branchIds($viewer, $module, $action);
                $ids = [...$ids, ...$this->authorizedUserIdsForBranches($branchIds)];
            }
            if (in_array('assigned', $scopes, true)) {
                $projectIds = $this->projectIds($viewer, $module, $action);
                $ids = [...$ids, ...$this->currentUserIdsForProjects($projectIds)];
            }
            if (in_array('project', $scopes, true)) {
                $projectIds = $this->projectIds($viewer, $module, $action);
                $ids = [...$ids, ...$this->currentUserIdsForProjects($projectIds)];
            }

            return $this->withSpecialGrants($viewer, $module, $action, $grantModule, $ids);
        });
    }

    /** @param array<int> $ids @return array<int> */
    private function withSpecialGrants(User $viewer, ?string $module, string $action, ?string $grantModule, array $ids): array
    {
        if ($grantModule === null || ! in_array($grantModule, AccessGrant::MODULES, true)) {
            return collect($ids)->map(fn ($id): int => (int) $id)->unique()->values()->all();
        }

        $granted = $this->specialGrantUserIds($viewer, $grantModule, $action);
        $workspaceVisible = $this->workspaceVisibleUserIds($this->workspaceBranchIds($viewer), $this->workspaceAccess->accessibleProjectIds($viewer));

        return collect([...$ids, ...array_intersect($granted, $workspaceVisible)])->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    public function visibleUsersQuery(User $viewer, ?string $module = null, string $action = 'view'): Builder
    {
        return User::query()->whereIn('id', $this->visibleUserIds($viewer, $module, $action));
    }

    public function visibleUsers(User $viewer, ?string $module = null, string $action = 'view'): Collection
    {
        return $this->visibleUsersQuery($viewer, $module, $action)->get();
    }

    /** @return array<int> */
    public function branchIds(User $viewer, ?string $module = null, string $action = 'view', ?string $grantModule = null): array
    {
        $workspaceBranchIds = $this->workspaceBranchIds($viewer);
        $semanticKey = $this->semanticCacheKey($viewer);

        return $this->cached('branch:'.$viewer->id.':'.$module.':'.$action.':'.$grantModule.':'.$semanticKey.':'.implode(',', $workspaceBranchIds), function () use ($viewer, $module, $action, $grantModule, $workspaceBranchIds): array {
            $scopes = $this->scopes($viewer, $module, $action);
            if (in_array('all', $scopes, true) && ! $this->workspaceAccess->isBranchScopedOperator($viewer)) {
                return Branch::query()->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            if ($this->pusatBranchScopeEnabled($viewer, $scopes)) {
                return Branch::query()->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            $ids = [];
            if (array_intersect($scopes, ['own', 'team', 'branch']) !== []) {
                $ids = $workspaceBranchIds;
            }
            if ($action === 'view' && in_array('own', $scopes, true)) {
                $ids = [...$ids, ...$this->workspaceAccess->historicalBranchIds($viewer)];
            }
            if (array_intersect($scopes, ['assigned', 'project']) !== []) {
                $ids = [...$ids, ...LeadMaster::query()->whereIn('id', $this->currentAssignedProjectIds($viewer, $workspaceBranchIds))->pluck('branch_id')->all()];
            }

            if ($grantModule !== null) {
                $grantedUserIds = $this->specialGrantUserIds($viewer, $grantModule);
                $ids = [...$ids, ...User::query()->whereIn('id', $grantedUserIds)->pluck('branch_id')->all()];
            }

            return collect($ids)->map(fn ($id) => (int) $id)->unique()->values()->all();
        });
    }

    /** @return array<int> */
    public function projectIds(User $viewer, ?string $module = null, string $action = 'view', ?string $grantModule = null): array
    {
        $workspaceBranchIds = $this->workspaceBranchIds($viewer);
        $semanticKey = $this->semanticCacheKey($viewer);

        return $this->cached('project:'.$viewer->id.':'.$module.':'.$action.':'.$grantModule.':'.$semanticKey.':'.implode(',', $workspaceBranchIds), function () use ($viewer, $module, $action, $grantModule, $workspaceBranchIds): array {
            $scopes = $this->scopes($viewer, $module, $action);
            if (in_array('all', $scopes, true) && ! $this->workspaceAccess->isBranchScopedOperator($viewer)) {
                return LeadMaster::query()->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            $scopeBranchIds = $this->hierarchicalBranchIds($viewer, $scopes, $workspaceBranchIds);
            if (in_array('all', $scopes, true)) {
                return LeadMaster::query()
                    ->where('is_active', true)
                    ->whereIn('branch_id', $scopeBranchIds)
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            $ids = [];
            $branchScopeApplies = ! $this->isSupervisorSalesScope($viewer, $module);
            if ($branchScopeApplies && in_array('branch', $scopes, true)) {
                $ids = LeadMaster::query()
                    ->where('is_active', true)
                    ->whereIn('branch_id', $this->hierarchicalBranchIds($viewer, $scopes, $workspaceBranchIds))
                    ->pluck('id')->all();
            }
            if ($action === 'view' && in_array('own', $scopes, true)) {
                $ids = [...$ids, ...LeadMaster::query()
                    ->where('is_active', true)
                    ->whereIn('branch_id', $this->workspaceAccess->historicalBranchIds($viewer))
                    ->pluck('id')->all()];
            }
            if (array_intersect($scopes, ['own', 'assigned', 'project']) !== []) {
                $ids = [...$ids, ...$this->currentAssignedProjectIds($viewer, $workspaceBranchIds)];
            }
            if (in_array('team', $scopes, true)) {
                $teamProjectIds = $this->currentProjectIdsForUsers($this->teamIds($viewer, $module, $this->evaluationBranchId($workspaceBranchIds)));
                $assignedProjectIds = $this->currentAssignedProjectIds($viewer, $workspaceBranchIds);
                $authorizedProjectIds = LeadMaster::query()
                    ->where('is_active', true)
                    ->whereIn('branch_id', $scopeBranchIds)
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
                $ids = [...$ids, ...array_intersect(
                    $teamProjectIds,
                    [...$assignedProjectIds, ...$authorizedProjectIds],
                )];
            }

            $grantUserIds = $grantModule === null ? [] : $this->specialGrantUserIds($viewer, $grantModule, $action);
            $grantProjectIds = $grantUserIds === [] ? [] : $this->currentProjectIdsForUsers($grantUserIds, $workspaceBranchIds);

            return collect([...$ids, ...$grantProjectIds])->map(fn ($id) => (int) $id)->unique()->values()->all();
        });
    }

    /** @return array<int> */
    private function hasBranchScope(User $viewer, string $module, string $action): bool
    {
        return $this->hasScope($viewer, $module, $action, 'branch');
    }

    private function isPusatScopeRole(User $viewer): bool
    {
        return $viewer->hasPrimaryRole(['manager', 'ass_manager', 'supervisor']);
    }

    public function projectIdsForBranchScope(User $viewer, string $module, string $action = 'view'): array
    {
        if ($viewer->scope_level === 'pusat' && $this->isPusatScopeRole($viewer)) {
            return LeadMaster::query()->where('is_active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }
        $projectIds = $this->projectIds($viewer, $module, $action);
        if ($projectIds !== [] || (! $this->hasBranchScope($viewer, $module, $action) && ! $this->hasScope($viewer, $module, $action, 'team'))) {
            return $projectIds;
        }

        $branchIds = $this->branchIds($viewer, $module, $action);
        if ($branchIds === []) {
            return [];
        }

        return LeadMaster::query()
            ->where('is_active', true)
            ->whereIn('branch_id', $branchIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function requiresProjectScope(User $viewer, string $module, string $action = 'view'): bool
    {
        $scopes = $this->scopes($viewer, $module, $action);

        if ($this->isSupervisorSalesScope($viewer, $module)) {
            return true;
        }

        return array_intersect($scopes, ['all', 'branch']) === []
            && array_intersect($scopes, ['own', 'team', 'assigned', 'project']) !== [];
    }

    public function hasScope(User $viewer, string $module, string $action, string $scope): bool
    {
        return in_array($scope, $this->scopes($viewer, $module, $action), true);
    }

    public function hasSpecialMonitoringGrant(User $viewer, string $module, mixed $subject): bool
    {
        if (! in_array($module, AccessGrant::MODULES, true)) {
            return false;
        }

        $subjectId = $subject instanceof User ? (int) $subject->id : (int) $subject;

        return in_array($subjectId, $this->accessGrants->grantedUserIds($viewer, $module), true);
    }

    /** @return array<int> */
    public function specialGrantUserIds(User $viewer, string $module, string $action = 'view'): array
    {
        $granted = $this->accessGrants->grantedUserIds($viewer, $module, $action === 'edit');
        $workspaceVisible = $this->workspaceVisibleUserIds($this->workspaceBranchIds($viewer), $this->workspaceAccess->accessibleProjectIds($viewer));

        return array_values(array_intersect($granted, $workspaceVisible));
    }

    public function allowsProjectRecord(User $viewer, string $module, string $action, int $branchId, ?int $projectId): bool
    {
        if (! in_array($branchId, $this->branchIds($viewer, $module, $action), true)) {
            return false;
        }

        return ! $this->requiresProjectScope($viewer, $module, $action)
            || ($projectId !== null && in_array($projectId, $this->projectIds($viewer, $module, $action), true));
    }

    /** @return array<int> */
    public function hierarchyIds(User $viewer, ?int $branchId = null): array
    {
        return $this->cached('hierarchy:'.$viewer->id.':'.$this->semanticCacheKey($viewer, $branchId).':'.($branchId ?? 'current'), function () use ($viewer, $branchId): array {
            $evaluationBranchId = $branchId ?? $viewer->branch_id;
            $effectiveMode = $this->mode->modeFor($viewer, $evaluationBranchId);
            $legacy = $this->legacyHierarchyIds($viewer, $this->hierarchy->legacyDescendantIds($viewer));
            if ($effectiveMode === 'legacy') {
                return $legacy;
            }

            try {
                $canonical = collect([
                    ...$this->graph->descendantIds($viewer, strict: true),
                    ...$this->graph->ancestors($viewer, strict: true)->pluck('id')->all(),
                ])
                    ->when($evaluationBranchId !== null, fn (Collection $ids) => $ids->filter(
                        fn (int $id): bool => (int) User::query()->whereKey($id)->value('branch_id') === (int) $evaluationBranchId,
                    ))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
            } catch (Throwable) {
                if ($effectiveMode === 'shadow') {
                    $this->shadow->recordFailure('hierarchy_ids');
                }

                return $legacy;
            }

            if ($effectiveMode === 'graph') {
                return $canonical;
            }

            $this->shadow->record('hierarchy_ids', $legacy === $canonical);

            return $legacy;
        });
    }

    /** @param array<int> $ids @return array<int> */
    private function legacyHierarchyIds(User $viewer, array $ids): array
    {
        $supervisorId = $viewer->supervisor_user_id;
        while ($supervisorId) {
            if (in_array((int) $supervisorId, $ids, true)) {
                break;
            }
            $ids[] = (int) $supervisorId;
            $supervisorId = User::query()->whereKey($supervisorId)->value('supervisor_user_id');
        }

        return collect($ids)->unique()->values()->all();
    }

    /** @return array<int> */
    public function teamIds(User $viewer, ?string $module = null, ?int $branchId = null): array
    {
        return $this->cached('team:'.$viewer->id.':'.$module.':'.$this->semanticCacheKey($viewer, $branchId).':'.($branchId ?? 'current'), function () use ($viewer, $module, $branchId): array {
            $workspaceBranchIds = $this->workspaceBranchIds($viewer);
            $hierarchicalMonitoring = FeatureFlag::enabled('org_hierarchical_monitoring');
            $coordinatorScope = $this->isCoordinatorSalesScope($viewer, $module);
            if ($branchId !== null && ! in_array($branchId, $workspaceBranchIds, true)) {
                return [];
            }
            $branchContextApplies = $branchId !== null;
            $scopeBranchIds = $branchContextApplies ? [$branchId] : $workspaceBranchIds;

            if ($coordinatorScope) {
                $query = $this->salesTeamScope->currentSalesQuery($viewer, $branchId);
                $query->whereIn('users.branch_id', $scopeBranchIds);

                return $query->whereIn('users.id', $this->authorizedUserIdsForBranches($scopeBranchIds))
                    ->pluck('users.id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();
            }

            if ($this->isSupervisorSalesScope($viewer, $module)) {
                $team = $this->salesTeamScope->forWorkspace(
                    $viewer,
                    $scopeBranchIds,
                    $this->workspaceAccess->accessibleProjectIds($viewer),
                    includeHistorical: false,
                    branchContext: $branchId,
                );

                return collect([$team['coordinators'], $team['sales']])
                    ->flatten(1)
                    ->filter(fn (User $user): bool => $branchId === null || (int) $user->branch_id === $branchId)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
            }

            $descendantIds = $this->hierarchy->descendantIds($viewer, branchId: $branchContextApplies ? $branchId : null);
            if ($descendantIds === []) {
                return [];
            }

            $branchIds = $scopeBranchIds;
            $projectIds = $this->currentAssignedProjectIds($viewer, $branchIds);
            $projectUserIds = $this->currentUserIdsForProjects($projectIds);
            $branchUserIds = $this->authorizedUserIdsForBranches($branchIds);
            if ($hierarchicalMonitoring) {
                $projectUserIds = array_intersect($projectUserIds, $branchUserIds);
            }

            return User::query()
                ->whereIn('id', $descendantIds)
                ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
                ->where('is_active', true)
                ->where(function (Builder $query) use ($branchUserIds, $projectUserIds) {
                    $query->whereIn('id', $branchUserIds);
                    if ($projectUserIds !== []) {
                        $query->orWhereIn('id', $projectUserIds);
                    }
                })
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
    }

    private function workspaceBranchIds(User $user): array
    {
        return $this->cached('workspace:'.$user->id, fn () => $this->workspaceAccess->accessibleBranchIds($user));
    }

    private function semanticCacheKey(User $viewer, ?int $branchId = null): string
    {
        $effectiveBranchId = $branchId ?? $viewer->branch_id;

        return implode(':', [
            (string) AccessGrant::query()->active()->where('grantee_user_id', $viewer->id)->max('updated_at'),
            FeatureFlag::enabled('org_hierarchical_monitoring') ? 'on' : 'off',
            (string) ($viewer->scope_level ?? ''),
            (string) ($effectiveBranchId ?? 'none'),
            $this->mode->modeFor($viewer, $effectiveBranchId),
        ]);
    }

    private function hierarchicalMonitoringEnabled(User $viewer): bool
    {
        return FeatureFlag::enabled('org_hierarchical_monitoring')
            && $viewer->hasPrimaryRole(['supervisor', 'branch_manager', 'manager', 'ass_manager']);
    }

    /** @param array<int> $scopes @param array<int> $workspaceBranchIds @return array<int> */
    private function hierarchicalVisibleUserIds(User $viewer, ?string $module, string $action, array $scopes, array $workspaceBranchIds): array
    {
        if ($this->isCoordinatorSalesScope($viewer, $module)) {
            if (! in_array('team', $scopes, true)) {
                return in_array('own', $scopes, true) ? [(int) $viewer->id] : [];
            }

            return $this->salesTeamScope->currentSalesQuery($viewer, $this->evaluationBranchId($workspaceBranchIds))
                ->whereIn('users.id', $this->authorizedUserIdsForBranches($workspaceBranchIds))
                ->whereIn('users.branch_id', $workspaceBranchIds)
                ->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        }

        $monitoringIds = $this->activeUserIds($this->graphMonitoringUserIds($viewer));
        $monitoringBranchIds = $this->hierarchicalBranchIds($viewer, $scopes, $workspaceBranchIds);
        $ids = [];
        if (in_array('own', $scopes, true) && $viewer->is_active) {
            $ids[] = (int) $viewer->id;
        }
        if (in_array('team', $scopes, true)) {
            $ids = [...$ids, ...array_intersect(
                $monitoringIds,
                $this->workspaceVisibleUserIds($monitoringBranchIds, $this->projectIds($viewer, $module, $action)),
            )];
        }
        if (in_array('branch', $scopes, true)) {
            $ids = [...$ids, ...array_intersect($this->authorizedUserIdsForBranches($monitoringBranchIds), $monitoringIds)];
        }
        if (in_array('assigned', $scopes, true) || in_array('project', $scopes, true)) {
            $assignedUserIds = $this->currentUserIdsForProjects($this->projectIds($viewer, $module, $action));
            $ids = [...$ids, ...array_intersect(
                $assignedUserIds,
                $monitoringIds,
                $this->workspaceVisibleUserIds($monitoringBranchIds, $this->projectIds($viewer, $module, $action)),
            )];
        }

        return collect($ids)->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /** @param array<int> $ids @return array<int> */
    private function activeUserIds(array $ids): array
    {
        return User::query()->whereIn('id', $ids)->where('is_active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param array<int> $branchIds @param array<int> $projectIds @return array<int> */
    private function workspaceVisibleUserIds(array $branchIds, array $projectIds): array
    {
        return User::query()->where('is_active', true)->where(function (Builder $query) use ($branchIds, $projectIds): void {
            $query->whereIn('branch_id', $branchIds);
            if ($projectIds !== []) {
                $query->orWhere(function (Builder $assigned) use ($branchIds, $projectIds): void {
                    $assigned->whereIn('id', $this->currentUserIdsForProjects($projectIds))
                        ->whereIn('branch_id', $branchIds);
                });
            }
        })->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function isCoordinatorSalesScope(User $viewer, ?string $module): bool
    {
        return $module === 'sales_pocketbook' && $viewer->hasPrimaryRole('sales_coordinator');
    }

    /** @return array<int> */
    private function graphMonitoringUserIds(User $viewer): array
    {
        if ($viewer->scope_level === 'pusat' && $this->isPusatScopeRole($viewer)) {
            return $this->graph->descendantIds($viewer);
        }

        $effectiveMode = $this->mode->modeFor($viewer, $viewer->branch_id);
        if ($effectiveMode === 'legacy') {
            return $this->hierarchy->legacyDescendantIds($viewer);
        }

        try {
            $canonical = $this->graph->descendantIds($viewer, strict: true);
        } catch (Throwable) {
            if ($effectiveMode === 'shadow') {
                return $this->hierarchy->legacyDescendantIds($viewer);
            }

            return $this->hierarchy->legacyDescendantIds($viewer);
        }

        if ($effectiveMode === 'graph') {
            return $canonical;
        }

        $this->shadow->record('monitoring_descendants', $this->normalizedIds($this->hierarchy->legacyDescendantIds($viewer)) === $this->normalizedIds($canonical));

        return $this->hierarchy->legacyDescendantIds($viewer);
    }

    /** @param array<int> $ids @return array<int> */
    private function normalizedIds(array $ids): array
    {
        sort($ids);

        return array_values(array_unique($ids));
    }

    /** @param array<int> $scopes @param array<int> $workspaceBranchIds @return array<int> */
    private function hierarchicalBranchIds(User $viewer, array $scopes, array $workspaceBranchIds): array
    {
        if ($this->pusatBranchScopeEnabled($viewer, $scopes)) {
            return Branch::query()->where('is_active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return $workspaceBranchIds;
    }

    /** @param array<int> $scopes */
    private function pusatBranchScopeEnabled(User $viewer, array $scopes): bool
    {
        return FeatureFlag::enabled('org_hierarchical_monitoring')
            && $viewer->hasPrimaryRole(['manager', 'ass_manager', 'supervisor'])
            && $viewer->scope_level === 'pusat'
            && in_array('branch', $scopes, true);
    }

    /** @param array<int> $branchIds */
    private function evaluationBranchId(array $branchIds): ?int
    {
        return count($branchIds) === 1 ? (int) $branchIds[0] : null;
    }

    private function isSupervisorSalesScope(User $viewer, ?string $module): bool
    {
        return $module === 'sales_pocketbook' && $viewer->hasPrimaryRole('supervisor');
    }

    private function scopes(User $viewer, ?string $module, string $action): array
    {
        if ($viewer->isSuperadmin()) {
            return ['all'];
        }

        $modules = $module ? [$module] : self::MODULES;

        return collect(['all', 'branch', 'assigned', 'project', 'team', 'own'])
            ->filter(fn (string $scope) => collect($modules)->contains(
                fn (string $candidate) => $viewer->hasPermission("{$candidate}.{$action}_{$scope}")
                    || ($candidate === 'consumer_progress' && $scope === 'project' && $action === 'manage' && $viewer->hasPermission('consumer_progress.manage')),
            ))
            ->values()->all();
    }

    private function currentAssignedProjectIds(User $user, array $workspaceBranchIds): array
    {
        $workspaceBranchIds = collect($workspaceBranchIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $key = 'assigned:'.$user->id.':'.implode(',', $workspaceBranchIds);

        return $this->cached($key, fn () => $this->currentProjectIdsForUsers([$user->id], $workspaceBranchIds));
    }

    private function currentProjectIdsForUsers(array $userIds, ?array $workspaceBranchIds = null): array
    {
        $today = today()->toDateString();

        return DB::table('project_user')
            ->join('lead_master', 'lead_master.id', '=', 'project_user.project_id')
            ->whereIn('project_user.user_id', $userIds)
            ->when($workspaceBranchIds !== null, fn ($query) => $query->whereIn('lead_master.branch_id', $workspaceBranchIds))
            ->where('project_user.is_active', true)
            ->where('lead_master.is_active', true)
            ->where(fn ($query) => $query->whereNull('assignment_start_date')->orWhereDate('assignment_start_date', '<=', $today))
            ->where(fn ($query) => $query->whereNull('assignment_end_date')->orWhereDate('assignment_end_date', '>=', $today))
            ->pluck('project_user.project_id')->map(fn ($id) => (int) $id)->all();
    }

    private function currentUserIdsForProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $today = today()->toDateString();

        return DB::table('project_user')
            ->join('users', 'users.id', '=', 'project_user.user_id')
            ->join('lead_master', 'lead_master.id', '=', 'project_user.project_id')
            ->whereIn('project_user.project_id', $projectIds)
            ->where('project_user.is_active', true)
            ->where('users.is_active', true)
            ->where('lead_master.is_active', true)
            ->where(fn ($query) => $query->whereNull('assignment_start_date')->orWhereDate('assignment_start_date', '<=', $today))
            ->where(fn ($query) => $query->whereNull('assignment_end_date')->orWhereDate('assignment_end_date', '>=', $today))
            ->pluck('project_user.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function authorizedUserIdsForBranches(array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $membershipIds = DB::table('branch_user')
            ->join('users', 'users.id', '=', 'branch_user.user_id')
            ->whereIn('branch_user.branch_id', $branchIds)
            ->where('branch_user.is_current', true)
            ->where('branch_user.can_view', true)
            ->where('users.is_active', true)
            ->pluck('branch_user.user_id');
        $legacyPrimaryIds = User::query()
            ->where('is_active', true)
            ->whereIn('branch_id', $branchIds)
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('branch_user')
                ->whereColumn('branch_user.user_id', 'users.id')
                ->whereColumn('branch_user.branch_id', 'users.branch_id'))
            ->pluck('id');

        return $membershipIds->merge($legacyPrimaryIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
