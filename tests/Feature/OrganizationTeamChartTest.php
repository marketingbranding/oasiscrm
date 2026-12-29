<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\OrganizationGraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class OrganizationTeamChartTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp256_bagan_tim_shows_bm_spv_coordinator_sales_hierarchy_from_current_team_assignments(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $bm = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $bm);
        $spvWithoutParent = $this->user('supervisor', $slo, 'Spv Tanpa Atasan');
        $coordinator = $this->user('sales_coordinator', $slo, 'Koor Slo', supervisor: $spv);
        $emptyCoordinator = $this->user('sales_coordinator', $slo, 'Koor Kosong', supervisor: $spv);
        $project = LeadMaster::query()->create(['branch_id' => $slo->id, 'project_name' => 'Proyek Utama Koor', 'is_active' => true]);
        $coordinator->assignedProjects()->attach($project->id, [
            'is_primary' => true,
            'is_active' => true,
            'assignment_start_date' => today()->toDateString(),
        ]);
        $salesTeam = $this->user('sales', $slo, 'Sales Tim Aktif', supervisor: $spv, salesCategory: SalesCategory::Inhouse);
        $salesWithoutCoordinator = $this->user('sales', $slo, 'Sales Tanpa Koor', supervisor: $spv, salesCategory: SalesCategory::Ojt);
        $salesExpired = $this->user('sales', $slo, 'Sales Tim Berakhir', supervisor: $spv);
        $inactiveSales = $this->user('sales', $slo, 'Sales Nonaktif', supervisor: $spv, salesCategory: SalesCategory::Inhouse);
        $inactiveSales->forceFill(['is_active' => false, 'account_status' => AccountStatus::Inactive])->saveQuietly();

        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $salesTeam->id,
            'is_active' => true,
            'started_at' => today()->subWeek(),
            'ended_at' => null,
        ]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $salesExpired->id,
            'is_active' => true,
            'started_at' => today()->subMonth(),
            'ended_at' => today()->subDay(),
        ]);

        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();

        $this->assertStringContainsString('data-org-default-view="tree"', $response->getContent());
        $response->assertSeeText('Bagan Tim');

        $chart = $response->viewData('teamChart');
        $this->assertIsArray($chart);
        $sloGroup = collect($chart)->firstWhere('branch_id', $slo->id);
        $this->assertNotNull($sloGroup);

        $nodesById = $this->flattenTeamChart($chart);
        $expectedIds = collect([$actor, $bm, $spv, $spvWithoutParent, $coordinator, $emptyCoordinator, $salesTeam, $salesWithoutCoordinator, $salesExpired])
            ->pluck('id')->sort()->values()->all();
        $this->assertSame($expectedIds, $nodesById->keys()->sort()->values()->all());
        $this->assertFalse($nodesById->has($inactiveSales->id));

        $this->assertSame([$spv->id], $this->childIds($nodesById, $bm->id));
        $this->assertContains($coordinator->id, $this->childIds($nodesById, $spv->id));
        $this->assertContains($emptyCoordinator->id, $this->childIds($nodesById, $spv->id));
        $this->assertContains($salesWithoutCoordinator->id, $this->childIds($nodesById, $spv->id));
        $this->assertContains($salesExpired->id, $this->childIds($nodesById, $spv->id));
        $this->assertNotContains($salesExpired->id, $this->childIds($nodesById, $coordinator->id));
        $this->assertSame([$salesTeam->id], $this->childIds($nodesById, $coordinator->id));

        $this->assertSame(1, $nodesById->get($coordinator->id)['member_count']);
        $this->assertSame('Proyek Utama Koor', $nodesById->get($coordinator->id)['primary_project_name']);
        $this->assertSame('Inhouse', $nodesById->get($salesTeam->id)['sales_category_label']);
        $this->assertSame('OJT', $nodesById->get($salesWithoutCoordinator->id)['sales_category_label']);
        $this->assertSame('Belum ditentukan', $nodesById->get($salesExpired->id)['sales_category_label']);
        $this->assertFalse($nodesById->get($salesWithoutCoordinator->id)['without_coordinator']);
        $this->assertFalse($nodesById->get($salesExpired->id)['without_coordinator']);
        $this->assertFalse($nodesById->get($salesTeam->id)['without_coordinator']);
        $this->assertSame(0, $nodesById->get($emptyCoordinator->id)['member_count']);
        $this->assertTrue($nodesById->get($spvWithoutParent->id)['without_supervisor']);
        $this->assertFalse($nodesById->get($bm->id)['without_supervisor']);

        $this->assertSame([
            'sales_tanpa_koordinator' => 0,
            'koordinator_tanpa_anggota' => 1,
            'pimpinan_tanpa_atasan' => 1,
            'cabang_berbeda' => 0,
        ], $sloGroup['summary']);

        $response->assertSeeText('Belum ada tim');
        $response->assertDontSeeText('Tanpa koordinator');
        $response->assertSeeText('Tanpa atasan');
        $response->assertSeeText('Atasan: Spv Slo');
        $response->assertDontSeeText('Sales tanpa koordinator: 0');
        $response->assertSee(route('admin-users.edit', $salesTeam), false);
        $response->assertDontSee(route('admin-users.edit', $actor), false);
    }

    public function test_wp2581_sales_directly_under_valid_supervisors_are_not_without_coordinator(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $mgl = Branch::create(['name' => 'MGL', 'code' => 'MGL', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $supervisor = $this->user('supervisor', $slo, 'Spv Sah', supervisor: $actor);
        $branchManager = $this->user('branch_manager', $slo, 'Bm Sah', supervisor: $actor);
        $manager = $this->user('manager', $slo, 'Manager Sah', supervisor: $actor);
        $invalidRole = $this->user('sales_coordinator', $slo, 'Koor Bukan Atasan', supervisor: $actor);
        $otherBranchSupervisor = $this->user('supervisor', $mgl, 'Spv Cabang Lain');
        $inactiveSupervisor = $this->user('supervisor', $slo, 'Spv Nonaktif', supervisor: $actor);
        $inactiveSupervisor->forceFill(['is_active' => false, 'account_status' => AccountStatus::Inactive])->saveQuietly();
        $unverifiedSupervisor = $this->user('supervisor', $slo, 'Spv Belum Terverifikasi', supervisor: $actor);
        $unverifiedSupervisor->forceFill(['email_verified_at' => null])->saveQuietly();
        $staleCoordinator = $this->user('sales_coordinator', $slo, 'Koor Nonaktif');
        $staleCoordinator->forceFill(['is_active' => false, 'account_status' => AccountStatus::Inactive])->saveQuietly();

        $salesUnderSupervisor = $this->user('sales', $slo, 'Sales Di Bawah Spv', supervisor: $supervisor);
        $salesUnderBranchManager = $this->user('sales', $slo, 'Sales Di Bawah Bm', supervisor: $branchManager);
        $salesUnderManager = $this->user('sales', $slo, 'Sales Di Bawah Manager', supervisor: $manager);
        $salesWithoutEither = $this->user('sales', $slo, 'Sales Tanpa Keduanya');
        $salesWithOtherBranchSupervisor = $this->user('sales', $slo, 'Sales Atasan Beda Cabang', supervisor: $otherBranchSupervisor);
        $salesWithInvalidRole = $this->user('sales', $slo, 'Sales Atasan Tidak Sah', supervisor: $invalidRole);
        $salesWithInactiveSupervisor = $this->user('sales', $slo, 'Sales Atasan Nonaktif', supervisor: $inactiveSupervisor);
        $salesWithUnverifiedSupervisor = $this->user('sales', $slo, 'Sales Atasan Belum Terverifikasi', supervisor: $unverifiedSupervisor);
        $salesWithStaleCoordinator = $this->user('sales', $slo, 'Sales Koordinator Basi', supervisor: $supervisor);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $staleCoordinator->id,
            'sales_user_id' => $salesWithStaleCoordinator->id,
            'is_active' => true,
            'started_at' => today()->subWeek(),
            'ended_at' => null,
        ]);

        // Keep this matrix aligned with AdminUserUpdateRequest::validDirectSupervisor().
        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();
        $nodesById = $this->flattenTeamChart($response->viewData('teamChart'));

        $this->assertFalse($nodesById->get($salesUnderSupervisor->id)['without_coordinator']);
        $this->assertFalse($nodesById->get($salesUnderBranchManager->id)['without_coordinator']);
        $this->assertFalse($nodesById->get($salesUnderManager->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($salesWithoutEither->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($salesWithOtherBranchSupervisor->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($salesWithInvalidRole->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($salesWithInactiveSupervisor->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($salesWithUnverifiedSupervisor->id)['without_coordinator']);
        $this->assertFalse($nodesById->get($salesWithStaleCoordinator->id)['without_coordinator']);

        $this->assertSame('Spv Sah', $nodesById->get($salesUnderSupervisor->id)['supervisor_name']);
        $this->assertSame('Bm Sah', $nodesById->get($salesUnderBranchManager->id)['supervisor_name']);
        $this->assertSame('Manager Sah', $nodesById->get($salesUnderManager->id)['supervisor_name']);
        $content = $response->getContent();
        $this->assertStringContainsString('Atasan: Spv Sah', $this->teamNodeMarkup($content, 'Sales Di Bawah Spv'));
        $this->assertStringContainsString('Atasan: Bm Sah', $this->teamNodeMarkup($content, 'Sales Di Bawah Bm'));
        $this->assertStringContainsString('Atasan: Manager Sah', $this->teamNodeMarkup($content, 'Sales Di Bawah Manager'));
        $this->assertStringContainsString('Atasan: Spv Sah', $this->teamNodeMarkup($content, 'Sales Koordinator Basi'));
        $this->assertStringContainsString('Tanpa koordinator', $this->teamNodeMarkup($content, 'Sales Tanpa Keduanya'));
        $this->assertSame(5, collect($response->viewData('teamChart'))->sum(fn (array $group): int => $group['summary']['sales_tanpa_koordinator']));
    }

    public function test_wp256_bagan_tim_marks_cross_branch_relations_without_moving_users_between_branch_groups(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $mgl = Branch::create(['name' => 'MGL', 'code' => 'MGL', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $bmSlo = $this->user('branch_manager', $slo, 'Bm Slo');
        $spvSlo = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $bmSlo);
        $koorSlo = $this->user('sales_coordinator', $slo, 'Koor Slo', supervisor: $spvSlo);
        $spvMgl = $this->user('supervisor', $mgl, 'Spv Mgl', supervisor: $bmSlo);
        $koorMgl = $this->user('sales_coordinator', $mgl, 'Koor Mgl', supervisor: $spvSlo);
        $salesCrossCoordinator = $this->user('sales', $mgl, 'Sales Lintas Koor', supervisor: $spvMgl, salesCategory: SalesCategory::Ojt);
        $salesAlone = $this->user('sales', $mgl, 'Sales Sendiri Mgl', salesCategory: SalesCategory::Inhouse);

        SalesCoordinatorSales::create([
            'coordinator_user_id' => $koorSlo->id,
            'sales_user_id' => $salesCrossCoordinator->id,
            'is_active' => true,
            'started_at' => today()->subWeek(),
            'ended_at' => null,
        ]);

        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();
        $chart = $response->viewData('teamChart');
        $nodesById = $this->flattenTeamChart($chart);
        $mglGroup = collect($chart)->firstWhere('branch_id', $mgl->id);

        $this->assertNotNull($mglGroup);
        $this->assertContains($salesCrossCoordinator->id, $this->childIds($nodesById, $spvMgl->id));
        $this->assertNotContains($salesCrossCoordinator->id, $this->childIds($nodesById, $koorSlo->id));
        $this->assertTrue($nodesById->get($salesCrossCoordinator->id)['cross_branch']);
        $this->assertSame('Koor Slo', $nodesById->get($salesCrossCoordinator->id)['coordinator_name']);
        $this->assertFalse($nodesById->get($salesCrossCoordinator->id)['without_coordinator']);
        $this->assertTrue($nodesById->get($koorMgl->id)['cross_branch']);
        $this->assertTrue($nodesById->get($spvMgl->id)['cross_branch']);
        $this->assertFalse($nodesById->get($salesAlone->id)['cross_branch']);
        $this->assertTrue($nodesById->get($salesAlone->id)['without_coordinator']);
        $this->assertSame(0, $nodesById->get($koorSlo->id)['member_count']);
        $this->assertSame([
            'sales_tanpa_koordinator' => 1,
            'koordinator_tanpa_anggota' => 1,
            'pimpinan_tanpa_atasan' => 0,
            'cabang_berbeda' => 3,
        ], $mglGroup['summary']);

        $response->assertSeeText('Cabang berbeda');
        $response->assertSeeText('Cabang berbeda: 3');
    }

    public function test_wp256_bagan_tim_follows_graph_mode_assignments_when_graph_mode_is_effective(): void
    {
        config(['organization.graph_mode' => 'graph']);
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $bm = $this->user('branch_manager', $slo, 'Bm Graf');
        $spvGraph = $this->user('supervisor', $slo, 'Spv Graf');
        $spvLegacyWrongTarget = $this->user('supervisor', $slo, 'Spv Legacy Salah');
        $coordinator = $this->user('sales_coordinator', $slo, 'Koor Graf', supervisor: $spvLegacyWrongTarget);
        $sales = $this->user('sales', $slo, 'Sales Graf', supervisor: $spvLegacyWrongTarget, salesCategory: SalesCategory::Inhouse);
        $salesDirect = $this->user('sales', $slo, 'Sales Langsung Graf', supervisor: $spvLegacyWrongTarget);

        $graph = app(OrganizationGraphService::class);
        $graph->assign($spvGraph, $bm);
        $graph->assign($coordinator, $spvGraph);
        $graph->assignSalesTeamMember($sales, $coordinator);
        $graph->assign($salesDirect, $spvGraph);
        $coordinator->forceFill(['supervisor_user_id' => $spvLegacyWrongTarget->id])->saveQuietly();
        $sales->forceFill(['supervisor_user_id' => $spvLegacyWrongTarget->id])->saveQuietly();

        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();
        $nodesById = $this->flattenTeamChart($response->viewData('teamChart'));

        $this->assertSame([$spvGraph->id], $this->childIds($nodesById, $bm->id));
        $this->assertSame([$coordinator->id, $salesDirect->id], $this->childIds($nodesById, $spvGraph->id));
        $this->assertSame([$sales->id], $this->childIds($nodesById, $coordinator->id));
        $this->assertSame([], $this->childIds($nodesById, $spvLegacyWrongTarget->id));
        $this->assertFalse($nodesById->get($salesDirect->id)['without_coordinator']);
        $this->assertSame('Spv Graf', $nodesById->get($salesDirect->id)['supervisor_name']);
    }

    public function test_wp256_bagan_tim_requires_organization_view_and_rejects_branch_outside_access(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $mgl = Branch::create(['name' => 'MGL', 'code' => 'MGL', 'is_active' => true]);
        $denied = $this->user('sales', $slo, 'Sales Ditolak');
        $branchManager = $this->user('branch_manager', $slo, 'Bm Slo');

        $this->actingAs($denied)->get(route('organization.index'))->assertForbidden();
        $this->actingAs($branchManager)->get(route('organization.index', ['branch_id' => $mgl->id]))->assertForbidden();

        $response = $this->actingAs($branchManager)->get(route('organization.index', ['branch_id' => $slo->id]))->assertOk();
        $this->assertSame([$slo->id], collect($response->viewData('teamChart'))->pluck('branch_id')->all());
    }

    public function test_wp256_additional_role_does_not_grant_organization_view(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $sales = $this->user('sales', $slo, 'Sales Peran Tambahan');
        $sales->roles()->attach(Role::query()->where('slug', 'superadmin')->value('id'));

        $this->actingAs($sales)->get(route('organization.index'))->assertForbidden();
    }

    public function test_wp2561_summary_shows_susunan_lengkap_without_warning_counts_when_all_zero(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $bm = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $bm);
        $coordinator = $this->user('sales_coordinator', $slo, 'Koor Slo', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Slo', supervisor: $spv, salesCategory: SalesCategory::Inhouse);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today()->subWeek(),
            'ended_at' => null,
        ]);

        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();
        $group = collect($response->viewData('teamChart'))->firstWhere('branch_id', $slo->id);
        $this->assertSame([
            'sales_tanpa_koordinator' => 0,
            'koordinator_tanpa_anggota' => 0,
            'pimpinan_tanpa_atasan' => 0,
            'cabang_berbeda' => 0,
        ], $group['summary']);

        $response->assertSeeText('Susunan lengkap')
            ->assertSee('crm-status-badge--success', false)
            ->assertDontSeeText('Sales tanpa koordinator: 0')
            ->assertDontSeeText('Koordinator tanpa anggota: 0')
            ->assertDontSeeText('Koordinator/SPV tanpa atasan: 0')
            ->assertDontSeeText('Cabang berbeda: 0');
    }

    public function test_wp2561_summary_only_shows_problems_with_nonzero_counts(): void
    {
        $slo = Branch::create(['name' => 'SLO', 'code' => 'SLO', 'is_active' => true]);
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $bm = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $bm);
        $this->user('sales', $slo, 'Sales Tanpa Koor', salesCategory: SalesCategory::Ojt);

        $response = $this->actingAs($actor)->get(route('organization.index'))->assertOk();
        $group = collect($response->viewData('teamChart'))->firstWhere('branch_id', $slo->id);
        $this->assertSame([
            'sales_tanpa_koordinator' => 1,
            'koordinator_tanpa_anggota' => 0,
            'pimpinan_tanpa_atasan' => 0,
            'cabang_berbeda' => 0,
        ], $group['summary']);

        $response->assertSeeText('Sales tanpa koordinator: 1')
            ->assertDontSeeText('Susunan lengkap')
            ->assertDontSeeText('Koordinator tanpa anggota: 0')
            ->assertDontSeeText('Koordinator/SPV tanpa atasan: 0')
            ->assertDontSeeText('Cabang berbeda: 0');
    }

    public function test_wp256_bagan_tim_search_opens_team_path_in_workspace_script(): void
    {
        $script = file_get_contents(resource_path('js/organization-workspace.js'));

        $this->assertStringContainsString("viewMode: 'tree'", $script);
        $this->assertStringContainsString('openTeamChartSearchPath', $script);
        $this->assertStringContainsString('data-team-chart-item', file_get_contents(resource_path('views/crm/organization/_team-node.blade.php')));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function flattenTeamChart(mixed $chart): Collection
    {
        $this->assertIsArray($chart);
        $nodes = [];
        $walk = function (array $nodesList) use (&$walk, &$nodes): void {
            foreach ($nodesList as $node) {
                $nodes[(int) $node['user']->id] = $node;
                $walk($node['children'] ?? []);
            }
        };

        foreach ($chart as $group) {
            $walk($group['roots'] ?? []);
        }

        return collect($nodes);
    }

    private function teamNodeMarkup(string $content, string $name): string
    {
        preg_match('/<li[^>]*data-team-name="'.preg_quote($name, '/').'"[^>]*>.*?<\/li>/s', $content, $matches);

        $this->assertNotSame([], $matches, "Team node not found for {$name}.");

        return $matches[0];
    }

    /** @return array<int> */
    private function childIds(Collection $nodesById, int $parentId): array
    {
        return collect($nodesById->get($parentId)['children'] ?? [])
            ->pluck('user.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    private function user(string $roleSlug, Branch $branch, string $name, ?User $supervisor = null, ?SalesCategory $salesCategory = null): User
    {
        return User::factory()->create([
            'name' => $name,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'branch_id' => $branch->id,
            'supervisor_user_id' => $supervisor?->id,
            'sales_category' => $salesCategory,
            'is_active' => true,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
        ]);
    }
}
