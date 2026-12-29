<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\OrganizationAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\SalesCoordinatorAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationTeamChartMoveTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp258_move_single_sales_closes_history_records_actor_and_keeps_other_fields(): void
    {
        $slo = $this->branch('SLO');
        $actor = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $actor);
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorBaru = $this->user('sales_coordinator', $slo, 'Koor Baru', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Pindah', supervisor: $spv, salesCategory: SalesCategory::Ojt);
        $project = LeadMaster::query()->create(['branch_id' => $slo->id, 'project_name' => 'Proyek Sales', 'is_active' => true]);
        $sales->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true, 'assignment_start_date' => today()->toDateString()]);
        $oldRow = $this->assignTeam($sales, $koorLama);
        $before = $this->protectedSnapshot($sales);

        $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $koorBaru->id,
                'expected_coordinator_user_id' => $koorLama->id,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Sales Pindah dipindahkan dari tim Koor Lama ke tim Koor Baru.');

        $this->assertSame($koorBaru->id, $this->currentCoordinatorId($sales));
        $this->assertFalse($oldRow->fresh()->is_active);
        $this->assertSame(today()->toDateString(), $oldRow->fresh()->ended_at->toDateString());
        $this->assertSame(2, SalesCoordinatorSales::query()->count());

        $graphAssignment = OrganizationAssignment::query()
            ->currentSalesTeam()
            ->where('user_id', $sales->id)
            ->firstOrFail();
        $this->assertSame($koorBaru->id, $graphAssignment->parent_user_id);
        $this->assertSame($actor->id, $graphAssignment->changed_by);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => User::class,
            'subject_id' => $sales->id,
            'event' => 'organization_sales_team_assignment_changed',
            'causer_id' => $actor->id,
        ]);
        $this->assertSame($before, $this->protectedSnapshot($sales->fresh()));
    }

    public function test_wp258_replace_coordinator_moves_whole_team_and_records_actor(): void
    {
        $slo = $this->branch('SLO');
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorBaru = $this->user('sales_coordinator', $slo, 'Koor Pengganti', supervisor: $spv);
        $salesOne = $this->user('sales', $slo, 'Sales Satu', supervisor: $spv, salesCategory: SalesCategory::Inhouse);
        $salesTwo = $this->user('sales', $slo, 'Sales Dua', supervisor: $spv, salesCategory: SalesCategory::Ojt);
        $this->assignTeam($salesOne, $koorLama);
        $this->assignTeam($salesTwo, $koorLama);

        $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.replace-coordinator', $koorLama), [
                'new_coordinator_user_id' => $koorBaru->id,
                'expected_coordinator_user_id' => $koorLama->id,
                'expected_member_ids' => [$salesOne->id, $salesTwo->id],
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Seluruh anggota tim Koor Lama (2 sales) dipindahkan ke tim Koor Pengganti.');

        $this->assertSame($koorBaru->id, $this->currentCoordinatorId($salesOne));
        $this->assertSame($koorBaru->id, $this->currentCoordinatorId($salesTwo));
        $this->assertSame(0, SalesCoordinatorSales::query()->current()->where('coordinator_user_id', $koorLama->id)->count());
        $this->assertSame(2, SalesCoordinatorSales::query()->where('coordinator_user_id', $koorLama->id)->where('is_active', false)->count());
        $this->assertSame(
            [$actor->id, $actor->id],
            OrganizationAssignment::query()->currentSalesTeam()
                ->whereIn('user_id', [$salesOne->id, $salesTwo->id])
                ->orderBy('user_id')
                ->pluck('changed_by')
                ->all(),
        );
    }

    public function test_wp258_sales_without_coordinator_can_be_moved_into_a_team(): void
    {
        $slo = $this->branch('SLO');
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koor = $this->user('sales_coordinator', $slo, 'Koor Tujuan', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Bebas', supervisor: $spv);

        $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $koor->id,
                'expected_coordinator_user_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Sales Bebas dipindahkan dari tim belum memiliki koordinator ke tim Koor Tujuan.');

        $this->assertSame($koor->id, $this->currentCoordinatorId($sales));
    }

    public function test_wp258_rejects_cross_branch_non_coordinator_and_inactive_destinations(): void
    {
        $slo = $this->branch('SLO');
        $mgl = $this->branch('MGL');
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorOtherBranch = $this->user('sales_coordinator', $mgl, 'Koor Magelang');
        $notCoordinator = $this->user('sales', $slo, 'Bukan Koor');
        $inactiveKoor = $this->user('sales_coordinator', $slo, 'Koor Nonaktif', supervisor: $spv);
        $inactiveKoor->forceFill(['is_active' => false, 'account_status' => AccountStatus::Inactive])->saveQuietly();
        $sales = $this->user('sales', $slo, 'Sales Tetap', supervisor: $spv);
        $this->assignTeam($sales, $koorLama);

        $response = $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $koorOtherBranch->id,
                'expected_coordinator_user_id' => $koorLama->id,
            ])
            ->assertStatus(422);
        $this->assertStringContainsString('Koor Magelang', $this->responseMessage($response));

        $response = $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $notCoordinator->id,
                'expected_coordinator_user_id' => $koorLama->id,
            ])
            ->assertStatus(422);
        $this->assertStringContainsString('Bukan Koor', $this->responseMessage($response));

        $response = $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $inactiveKoor->id,
                'expected_coordinator_user_id' => $koorLama->id,
            ])
            ->assertStatus(422);
        $this->assertStringContainsString('Koor Nonaktif', $this->responseMessage($response));

        $this->assertSame($koorLama->id, $this->currentCoordinatorId($sales));
    }

    public function test_wp258_rejects_without_users_update_additional_role_only_self_and_out_of_scope(): void
    {
        $slo = $this->branch('SLO');
        $mgl = $this->branch('MGL');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorBaru = $this->user('sales_coordinator', $slo, 'Koor Baru', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Sasaran', supervisor: $spv);
        $this->assignTeam($sales, $koorLama);
        $payload = [
            'coordinator_user_id' => $koorBaru->id,
            'expected_coordinator_user_id' => $koorLama->id,
        ];

        // organization.view saja, tanpa users.update.
        $observerRole = Role::create([
            'name' => 'Pengamat Bagan',
            'slug' => 'pengamat_bagan',
            'authority_level' => 30,
            'is_active' => true,
        ]);
        $observerRole->permissions()->attach(Permission::query()->where('slug', 'organization.view')->value('id'));
        $observer = $this->user('pengamat_bagan', $slo, 'Pengamat Saja');
        $this->actingAs($observer)
            ->patchJson(route('organization.team-chart.move-sales', $sales), $payload)
            ->assertForbidden();

        // Peran tambahan superadmin tidak menaikkan hak akses role utama sales.
        $salesActor = $this->user('sales', $slo, 'Actor Sales');
        $salesActor->roles()->attach(Role::query()->where('slug', 'superadmin')->value('id'));
        $this->actingAs($salesActor)
            ->patchJson(route('organization.team-chart.move-sales', $sales), $payload)
            ->assertForbidden();

        // Akun sendiri: role sales diberi organization.view + users.update hanya di database tes ini.
        $salesRole = Role::query()->where('slug', 'sales')->firstOrFail();
        $salesRole->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('slug', ['organization.view', 'users.update'])->pluck('id'),
        );
        $this->actingAs($sales)
            ->patchJson(route('organization.team-chart.move-sales', $sales), $payload)
            ->assertForbidden();

        // Di luar scope: BM SLO tidak dapat memindahkan sales cabang MGL.
        $bmSlo = $this->user('branch_manager', $slo, 'Bm Slo');
        $koorMgl = $this->user('sales_coordinator', $mgl, 'Koor Mgl');
        $salesMgl = $this->user('sales', $mgl, 'Sales Mgl');
        $this->assignTeam($salesMgl, $koorMgl);
        $this->actingAs($bmSlo)
            ->patchJson(route('organization.team-chart.move-sales', $salesMgl), [
                'coordinator_user_id' => $this->user('sales_coordinator', $mgl, 'Koor Mgl Dua')->id,
                'expected_coordinator_user_id' => $koorMgl->id,
            ])
            ->assertForbidden();

        $this->assertSame($koorLama->id, $this->currentCoordinatorId($sales));
        $this->assertSame($koorMgl->id, $this->currentCoordinatorId($salesMgl));
    }

    public function test_wp258_impersonation_is_rejected(): void
    {
        $slo = $this->branch('SLO');
        $superadmin = $this->user('superadmin', $slo, 'Superadmin Asli');
        $actor = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorBaru = $this->user('sales_coordinator', $slo, 'Koor Baru', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Sasaran', supervisor: $spv);
        $this->assignTeam($sales, $koorLama);

        $this->actingAs($actor)
            ->withSession(['impersonation.original_user_id' => $superadmin->id])
            ->patchJson(route('organization.team-chart.move-sales', $sales), [
                'coordinator_user_id' => $koorBaru->id,
                'expected_coordinator_user_id' => $koorLama->id,
            ])
            ->assertForbidden();

        $this->assertSame($koorLama->id, $this->currentCoordinatorId($sales));
    }

    public function test_wp258_stale_move_returns_409_and_stale_replace_is_atomic(): void
    {
        $slo = $this->branch('SLO');
        $actor = $this->user('superadmin', $slo, 'Actor Superadmin');
        $spv = $this->user('supervisor', $slo, 'Spv Slo');
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $koorBaru = $this->user('sales_coordinator', $slo, 'Koor Baru', supervisor: $spv);
        $koorLain = $this->user('sales_coordinator', $slo, 'Koor Lain', supervisor: $spv);
        $salesOne = $this->user('sales', $slo, 'Sales Satu', supervisor: $spv);
        $salesTwo = $this->user('sales', $slo, 'Sales Dua', supervisor: $spv);
        $this->assignTeam($salesOne, $koorLama);
        $this->assignTeam($salesTwo, $koorLama);

        $response = $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.move-sales', $salesOne), [
                'coordinator_user_id' => $koorBaru->id,
                'expected_coordinator_user_id' => $koorLain->id,
            ])
            ->assertStatus(409);
        $this->assertStringContainsString('Sales Satu', $this->responseMessage($response));
        $this->assertStringContainsString('Muat ulang', $this->responseMessage($response));
        $this->assertSame($koorLama->id, $this->currentCoordinatorId($salesOne));

        // Sales Dua sudah pindah ke koor lain: satu anggota basi membatalkan seluruh ganti koordinator.
        app(SalesCoordinatorAssignmentService::class)->assign($salesTwo, $koorLain, $actor);

        $this->actingAs($actor)
            ->patchJson(route('organization.team-chart.replace-coordinator', $koorLama), [
                'new_coordinator_user_id' => $koorBaru->id,
                'expected_coordinator_user_id' => $koorLama->id,
                'expected_member_ids' => [$salesOne->id, $salesTwo->id],
            ])
            ->assertStatus(409);

        $this->assertSame($koorLama->id, $this->currentCoordinatorId($salesOne));
        $this->assertSame($koorLain->id, $this->currentCoordinatorId($salesTwo));
        $this->assertSame(0, SalesCoordinatorSales::query()->current()->where('coordinator_user_id', $koorBaru->id)->count());
    }

    public function test_wp258_chart_shows_move_controls_only_for_entitled_actor(): void
    {
        $slo = $this->branch('SLO');
        $actor = $this->user('branch_manager', $slo, 'Bm Slo');
        $spv = $this->user('supervisor', $slo, 'Spv Slo', supervisor: $actor);
        $koorLama = $this->user('sales_coordinator', $slo, 'Koor Lama', supervisor: $spv);
        $this->user('sales_coordinator', $slo, 'Koor Baru', supervisor: $spv);
        $sales = $this->user('sales', $slo, 'Sales Sasaran', supervisor: $spv);
        $this->assignTeam($sales, $koorLama);

        $this->actingAs($actor)->get(route('organization.index'))
            ->assertOk()
            ->assertSee('data-team-move-sales="'.$sales->id.'"', false)
            ->assertSee('Ganti koordinator')
            ->assertSee('data-team-replace-coordinator="'.$koorLama->id.'"', false);

        $superadmin = $this->user('superadmin', $slo, 'Superadmin Asli');
        $this->actingAs($actor)
            ->withSession(['impersonation.original_user_id' => $superadmin->id])
            ->get(route('organization.index'))
            ->assertOk()
            ->assertDontSee('data-team-move-sales="'.$sales->id.'"', false)
            ->assertDontSee('data-team-replace-coordinator="'.$koorLama->id.'"', false);
    }

    private function responseMessage(mixed $response): string
    {
        $payload = json_decode((string) $response->getContent(), true);

        return (string) collect($payload['errors'] ?? [])->flatten()->first()
            ?: (string) ($payload['message'] ?? $response->getContent() ?? '');
    }

    private function currentCoordinatorId(User $sales): ?int
    {
        $id = SalesCoordinatorSales::query()->current()
            ->where('sales_user_id', $sales->id)
            ->value('coordinator_user_id');

        return $id === null ? null : (int) $id;
    }

    private function assignTeam(User $sales, User $coordinator): SalesCoordinatorSales
    {
        return SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today()->subWeek(),
            'ended_at' => null,
        ]);
    }

    /** @return array<string,mixed> */
    private function protectedSnapshot(User $sales): array
    {
        $sales->loadMissing('assignedProjects');

        return [
            'role_id' => $sales->role_id,
            'branch_id' => $sales->branch_id,
            'supervisor_user_id' => $sales->supervisor_user_id,
            'account_status' => $sales->account_status->value,
            'sales_category' => $sales->sales_category?->value,
            'is_active' => $sales->is_active,
            'project_ids' => $sales->assignedProjects->pluck('id')->sort()->values()->all(),
        ];
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => "Cabang {$code}", 'code' => $code, 'is_active' => true]);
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
