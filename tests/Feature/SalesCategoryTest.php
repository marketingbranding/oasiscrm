<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_category_is_nullable_and_legacy_sales_remains_unclassified(): void
    {
        [$sales] = $this->salesContext();

        $this->assertTrue(Schema::hasColumn('users', 'sales_category'));
        $this->assertNull($sales->sales_category);
        $this->assertSame('sales-pocketbook.index', $sales->landingRouteName());
    }

    #[DataProvider('salesCategories')]
    public function test_each_sales_category_keeps_login_buku_saku_and_agenda_workflow(?SalesCategory $category): void
    {
        Storage::fake('agenda_evidence');
        [$sales, $project] = $this->salesContext($category);

        $this->post('/login', ['email' => $sales->email, 'password' => 'password'])
            ->assertRedirect(route('sales-pocketbook.index'));
        $this->assertAuthenticatedAs($sales);
        $this->get(route('sales-pocketbook.index'))->assertOk()->assertSee('Buku Saku Saya')->assertSee('Lead Saya');

        $this->post(route('sales-agendas.store'), [
            'scheduled_date' => '2026-10-31',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Agenda Kategori Sales',
        ])->assertRedirect();
        $agenda = ContentItem::query()->where('owner_user_id', $sales->id)->firstOrFail();

        $this->post(route('sales-agendas.evidence.store', $agenda), [
            'photo' => UploadedFile::fake()->image('category.jpg'),
        ])->assertRedirect();

        $this->patch(route('sales-agendas.update', $agenda), [
            'activity_result' => 'Selesai ditindaklanjuti',
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ])->assertRedirect();
        $this->assertSame('Selesai ditindaklanjuti', $agenda->fresh()->activity_result);
        $this->post('/logout')->assertRedirect('/');
    }

    public function test_authorized_administrator_can_cycle_sales_category_without_changing_access_context(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $project] = $this->salesContext();
        $original = [
            'role_id' => $sales->role_id,
            'branch_id' => $sales->branch_id,
            'project_id' => $project->id,
            'account_status' => $sales->account_status,
            'permission' => $sales->hasPermission('sales_pocketbook.view_own'),
        ];

        foreach ([SalesCategory::Inhouse->value, SalesCategory::Ojt->value, null] as $category) {
            $sales->refresh();
            $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
                'sales_category' => $category,
            ]))->assertRedirect(route('admin-users.show', $sales));
        }

        $sales->refresh();
        $this->assertSame($original['role_id'], $sales->role_id);
        $this->assertSame($original['branch_id'], $sales->branch_id);
        $this->assertTrue($sales->assignedProjects()->whereKey($original['project_id'])->exists());
        $this->assertSame($original['account_status'], $sales->account_status);
        $this->assertSame($original['permission'], $sales->hasPermission('sales_pocketbook.view_own'));
        // WP-2.48.1: kiriman null/kosong mempertahankan status tersimpan terakhir (OJT), bukan mengosongkannya.
        $this->assertSame(SalesCategory::Ojt, $sales->sales_category);
    }

    public function test_wp2481_edit_page_marks_saved_sales_category_as_selected(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'WP2481 Project', 'is_active' => true]);
        $ojt = $this->sales($branch, $project, SalesCategory::Ojt, 'Edit OJT Sales');
        $inhouse = $this->sales($branch, $project, SalesCategory::Inhouse, 'Edit Inhouse Sales');

        $this->actingAs($administrator)->get(route('admin-users.edit', $ojt))
            ->assertOk()
            ->assertSee('value="OJT" selected', false);
        $this->actingAs($administrator)->get(route('admin-users.edit', $inhouse))
            ->assertOk()
            ->assertSee('value="INHOUSE" selected', false);

        // old() setelah gagal validasi (string) juga harus menandai pilihan yang dikirim ulang.
        $this->actingAs($administrator)->withSession(['_old_input' => ['sales_category' => SalesCategory::Inhouse->value]])
            ->get(route('admin-users.edit', $ojt))
            ->assertOk()
            ->assertSee('value="INHOUSE" selected', false);
    }

    public function test_wp2481_update_preserves_status_when_submission_is_empty_or_missing(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $project] = $this->salesContext(SalesCategory::Ojt);

        // Tanpa field sales_category sama sekali.
        $this->actingAs($administrator)->put(route('admin-users.update', $sales->refresh()), $this->adminUpdatePayload($sales->refresh(), $project))
            ->assertRedirect(route('admin-users.show', $sales));
        $this->assertSame(SalesCategory::Ojt, $sales->fresh()->sales_category);

        // Dengan field kosong.
        $this->actingAs($administrator)->put(route('admin-users.update', $sales->refresh()), $this->adminUpdatePayload($sales->refresh(), $project, [
            'sales_category' => '',
        ]))->assertRedirect(route('admin-users.show', $sales));
        $this->assertSame(SalesCategory::Ojt, $sales->fresh()->sales_category);

        // Mengganti secara eksplisit tetap bisa.
        $this->actingAs($administrator)->put(route('admin-users.update', $sales->refresh()), $this->adminUpdatePayload($sales->refresh(), $project, [
            'sales_category' => SalesCategory::Inhouse->value,
        ]))->assertRedirect(route('admin-users.show', $sales));
        $this->assertSame(SalesCategory::Inhouse, $sales->fresh()->sales_category);
    }

    public function test_wp2482_edit_page_binds_selected_coordinator_and_shows_historical_coordinator(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'WP2482 Project', 'is_active' => true]);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator WP2482');
        $sales = $this->sales($branch, $project, SalesCategory::Ojt, 'Sales WP2482');
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);

        $this->actingAs($administrator)->get(route('admin-users.edit', $sales))
            ->assertOk()
            ->assertSee(':selected="String(coordinator.id) === String(coordinatorId)"', false)
            ->assertSee('historicalCoordinatorName', false);

        // Koordinator dinonaktifkan: tetap tampil sebagai pilihan terpilih (historis).
        $coordinator->update(['is_active' => false]);
        $this->actingAs($administrator)->get(route('admin-users.edit', $sales->refresh()))
            ->assertOk()
            ->assertSee('Koordinator WP2482', false);
    }

    public function test_wp2482_update_preserves_coordinator_and_historical_coordinator_without_failing(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'WP2482 Project', 'is_active' => true]);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator WP2482');
        $sales = $this->sales($branch, $project, SalesCategory::Ojt, 'Sales WP2482');
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);

        // Simpan dengan koordinator yang sama (tidak diubah).
        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
            'coordinator_user_id' => $coordinator->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();
        $this->assertTrue(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinator->id)
            ->where('is_active', true)
            ->exists());

        // Koordinator historis (dinonaktifkan): simpan tanpa mengubahnya tidak melepas / menggagalkan.
        $coordinator->update(['is_active' => false]);
        $this->actingAs($administrator)->put(route('admin-users.update', $sales->refresh()), $this->adminUpdatePayload($sales->refresh(), $project, [
            'coordinator_user_id' => $coordinator->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();
        $this->assertTrue(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinator->id)
            ->where('is_active', true)
            ->exists());
    }

    public function test_wp2482_choosing_no_coordinator_intentionally_releases_assignment(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'WP2482 Project', 'is_active' => true]);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator WP2482');
        $supervisor = $this->user('supervisor', $branch, 'Supervisor WP2482');
        $sales = $this->sales($branch, $project, SalesCategory::Ojt, 'Sales WP2482');
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
            'coordinator_user_id' => '',
            'supervisor_user_id' => $supervisor->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();

        $this->assertFalse(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinator->id)
            ->where('is_active', true)
            ->exists());
    }

    public function test_wp2483_branch_move_with_old_coordinator_is_rejected_and_nothing_changes(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $branchA, $projectA, $coordinatorA, $branchB, $projectB] = $this->wp2483Context();

        $response = $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $projectB, [
            'branch_id' => $branchB->id,
            'branch_ids' => [$branchB->id],
            'coordinator_user_id' => $coordinatorA->id,
        ]));

        $response->assertSessionHasErrors('coordinator_user_id');
        $this->assertSame('Cabang berubah. Pilih Koordinator Tim di cabang baru atau Atasan Langsung.', session('errors')->first('coordinator_user_id'));
        $sales->refresh();
        $this->assertSame($branchA->id, $sales->branch_id);
        $this->assertTrue(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinatorA->id)
            ->where('is_active', true)
            ->exists());
    }

    public function test_wp2483_branch_move_with_new_branch_coordinator_succeeds_and_ends_old_assignment(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $branchA, $projectA, $coordinatorA, $branchB, $projectB, $coordinatorB] = $this->wp2483Context();

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $projectB, [
            'branch_id' => $branchB->id,
            'branch_ids' => [$branchB->id],
            'coordinator_user_id' => $coordinatorB->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();

        $sales->refresh();
        $this->assertSame($branchB->id, $sales->branch_id);
        $this->assertFalse(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinatorA->id)
            ->where('is_active', true)
            ->exists());
        $this->assertTrue(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinatorB->id)
            ->where('is_active', true)
            ->exists());
    }

    public function test_wp2483_branch_move_with_no_coordinator_and_new_branch_supervisor_succeeds(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $branchA, $projectA, $coordinatorA, $branchB, $projectB, $coordinatorB, $supervisorB] = $this->wp2483Context();

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $projectB, [
            'branch_id' => $branchB->id,
            'branch_ids' => [$branchB->id],
            'coordinator_user_id' => '',
            'supervisor_user_id' => $supervisorB->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();

        $sales->refresh();
        $this->assertSame($branchB->id, $sales->branch_id);
        $this->assertSame($supervisorB->id, $sales->supervisor_user_id);
        $this->assertFalse(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('is_active', true)
            ->exists());
    }

    public function test_wp2483_same_branch_with_historical_inactive_coordinator_still_saves(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $branchA, $projectA, $coordinatorA] = $this->wp2483Context();
        $coordinatorA->update(['is_active' => false]);

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $projectA, [
            'coordinator_user_id' => $coordinatorA->id,
        ]))->assertRedirect(route('admin-users.show', $sales))->assertSessionHasNoErrors();

        $this->assertTrue(SalesCoordinatorSales::query()
            ->where('sales_user_id', $sales->id)
            ->where('coordinator_user_id', $coordinatorA->id)
            ->where('is_active', true)
            ->exists());
    }

    /** @return array{0: User, 1: Branch, 2: LeadMaster, 3: User, 4: Branch, 5: LeadMaster, 6: User, 7: User} */
    private function wp2483Context(): array
    {
        $branchA = Branch::create(['name' => 'Cabang WP2483 A', 'code' => 'W83A', 'is_active' => true]);
        $branchB = Branch::create(['name' => 'Cabang WP2483 B', 'code' => 'W83B', 'is_active' => true]);
        $projectA = LeadMaster::create(['branch_id' => $branchA->id, 'project_name' => 'Proyek WP2483 A', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branchB->id, 'project_name' => 'Proyek WP2483 B', 'is_active' => true]);
        $coordinatorA = $this->user('sales_coordinator', $branchA, 'Koordinator A WP2483');
        $coordinatorB = $this->user('sales_coordinator', $branchB, 'Koordinator B WP2483');
        $supervisorB = $this->user('supervisor', $branchB, 'Supervisor B WP2483');
        $sales = $this->sales($branchA, $projectA, SalesCategory::Ojt, 'Sales WP2483');
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinatorA->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);

        return [$sales, $branchA, $projectA, $coordinatorA, $branchB, $projectB, $coordinatorB, $supervisorB];
    }

    public function test_wp2481_sales_without_status_can_still_be_saved_without_status(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $project] = $this->salesContext();

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project))
            ->assertRedirect(route('admin-users.show', $sales));

        $this->assertNull($sales->fresh()->sales_category);
    }

    public function test_role_change_clears_sales_category_and_non_sales_user_remains_non_sales(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $project] = $this->salesContext(SalesCategory::Ojt);
        $staffRole = Role::query()->where('slug', 'staff')->firstOrFail();

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
            'role_id' => $staffRole->id,
            'staff_type' => 'umum',
            'sales_category' => SalesCategory::Inhouse->value,
        ]))->assertRedirect(route('admin-users.show', $sales));

        $sales->refresh();
        $this->assertSame($staffRole->id, $sales->role_id);
        $this->assertNull($sales->sales_category);
        $this->assertFalse($sales->isSales());
    }

    public function test_authorized_administrator_can_view_and_filter_sales_category(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Sales Category Project', 'is_active' => true]);
        $inhouse = $this->sales($branch, $project, SalesCategory::Inhouse, 'Visible Inhouse');
        $ojt = $this->sales($branch, $project, SalesCategory::Ojt, 'Visible OJT');

        $this->actingAs($administrator)->get(route('admin-users.edit', $inhouse))
            ->assertOk()
            ->assertSee('Kategori Sales')
            ->assertSee('INHOUSE', false)
            ->assertSee('OJT', false)
            ->assertSee('id="admin-user-edit-form"', false)
            ->assertSee('form="admin-user-edit-form"', false);
        $this->actingAs($administrator)->get(route('admin-users.show', $inhouse))
            ->assertOk()
            ->assertSee('Inhouse');

        $users = $this->actingAs($administrator)->get(route('admin-users.index', ['sales_category' => 'INHOUSE']))
            ->assertOk()
            ->viewData('users');
        $this->assertContains($inhouse->id, $users->pluck('id')->all());
        $this->assertNotContains($ojt->id, $users->pluck('id')->all());
    }

    public function test_sales_category_can_be_set_when_an_authorized_administrator_creates_sales(): void
    {
        $administrator = $this->user('superadmin');
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Sales Category Project', 'is_active' => true]);
        $coordinator = $this->user('sales_coordinator', $branch, 'Creation Coordinator');
        $salesRole = Role::query()->where('slug', 'sales')->firstOrFail();

        $this->actingAs($administrator)->post(route('admin-users.store'), [
            'name' => 'Created Inhouse Sales',
            'email' => 'created-inhouse-sales@example.test',
            'role_id' => $salesRole->id,
            'sales_category' => SalesCategory::Inhouse->value,
            'branch_id' => $branch->id,
            'branch_ids' => [$branch->id],
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$project->id],
            'coordinator_user_id' => $coordinator->id,
            'provisioning_mode' => 'direct',
            'temporary_password' => 'Initial123',
            'temporary_password_confirmation' => 'Initial123',
            'submit_action' => 'activate',
        ])->assertRedirect();

        $created = User::query()->where('email', 'created-inhouse-sales@example.test')->firstOrFail();
        $this->assertSame(SalesCategory::Inhouse, $created->sales_category);
        $this->assertTrue($created->isSales());
    }

    public function test_sales_cannot_change_sales_category_through_admin_or_profile_editing(): void
    {
        [$sales, $project] = $this->salesContext();

        $this->actingAs($sales)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
            'sales_category' => SalesCategory::Ojt->value,
        ]))->assertForbidden();
        $this->actingAs($sales)->patch(route('profile.update'), [
            'name' => $sales->name,
            'email' => $sales->email,
            'phone' => $sales->phone,
            'sales_category' => SalesCategory::Ojt->value,
        ])->assertRedirect(route('profile.edit'));

        $this->assertNull($sales->fresh()->sales_category);
    }

    public function test_admin_rejects_unknown_sales_category_values(): void
    {
        $administrator = $this->user('superadmin');
        [$sales, $project] = $this->salesContext();

        $this->actingAs($administrator)->put(route('admin-users.update', $sales), $this->adminUpdatePayload($sales, $project, [
            'sales_category' => 'FIELD_TRAINING',
        ]))->assertSessionHasErrors('sales_category');

        $this->assertNull($sales->fresh()->sales_category);
    }

    public function test_sales_coordinator_scope_is_unchanged_by_sales_category(): void
    {
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Sales Category Project', 'is_active' => true]);
        $coordinator = $this->user('sales_coordinator', $branch);
        $legacy = $this->sales($branch, $project, null, 'Legacy Sales');
        $inhouse = $this->sales($branch, $project, SalesCategory::Inhouse, 'Inhouse Sales');
        $ojt = $this->sales($branch, $project, SalesCategory::Ojt, 'OJT Sales');
        SalesCoordinatorSales::insert([
            ['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $legacy->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $inhouse->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $ojt->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($coordinator)->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee($legacy->name)
            ->assertSee($inhouse->name)
            ->assertSee($ojt->name);
    }

    public static function salesCategories(): array
    {
        return [
            'legacy' => [null],
            'inhouse' => [SalesCategory::Inhouse],
            'ojt' => [SalesCategory::Ojt],
        ];
    }

    private function salesContext(?SalesCategory $category = null): array
    {
        $branch = $this->branch();
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Sales Category Project', 'is_active' => true]);
        $sales = $this->sales($branch, $project, $category);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$sales, $project];
    }

    private function sales(Branch $branch, LeadMaster $project, ?SalesCategory $category, string $name = 'Sales User'): User
    {
        $sales = $this->user('sales', $branch, $name);
        $sales->update(['sales_category' => $category]);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);

        return $sales->refresh();
    }

    private function user(string $roleSlug, ?Branch $branch = null, string $name = 'Test User'): User
    {
        return User::factory()->create([
            'name' => $name,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'branch_id' => $branch?->id,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Sales Category Branch', 'code' => 'SCB', 'is_active' => true]);
    }

    private function adminUpdatePayload(User $user, LeadMaster $project, array $overrides = []): array
    {
        return array_merge([
            'expected_updated_at' => app(OptimisticLockService::class)->token($user),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role_id' => $user->role_id,
            'staff_type' => $user->staff_type,
            'scope_level' => $user->scope_level,
            'branch_id' => $user->branch_id,
            'branch_ids' => [$user->branch_id],
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$project->id],
        ], $overrides);
    }
}
