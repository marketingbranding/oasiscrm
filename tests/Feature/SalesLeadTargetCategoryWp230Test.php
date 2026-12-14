<?php

namespace Tests\Feature;

use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\Role;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Services\AppSettingService;
use App\Services\SalesLeadTargetService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

class SalesLeadTargetCategoryWp230Test extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->superadmin = $this->user('superadmin', 'Superadmin');
        app(AppSettingService::class)->update($this->superadmin, [
            'sales_target.default_inhouse' => 15,
            'sales_target.default_ojt' => 8,
        ]);
    }

    public function test_wp230_apply_gives_inhouse_and_ojt_their_defaults_and_skips_unclassified(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $ojt = $this->sales(SalesCategory::Ojt, 'OJT');
        $unclassified = $this->sales(null, 'Belum Kategori');
        $inactive = $this->sales(SalesCategory::Inhouse, 'Nonaktif');
        $inactive->forceFill(['is_active' => false])->saveQuietly();

        $result = app(SalesLeadTargetService::class)->applyCategoryDefaults($this->superadmin, CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(['inhouse' => 1, 'ojt' => 1, 'skipped_unclassified' => 1, 'kept_overrides' => 0, 'written' => 2], $result);
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $inhouse->id, 'lead_target' => 15, 'target_leads' => 15, 'is_override' => false]);
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $ojt->id, 'lead_target' => 8, 'target_leads' => 8, 'is_override' => false]);
        $this->assertDatabaseMissing('sales_lead_targets', ['sales_user_id' => $unclassified->id]);
        $this->assertDatabaseMissing('sales_lead_targets', ['sales_user_id' => $inactive->id]);
    }

    public function test_wp230_preview_counts_without_writing_and_existing_targets(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $this->sales(SalesCategory::Ojt, 'OJT');
        $this->sales(null, 'Belum');
        app(SalesLeadTargetService::class)->setOverride($this->superadmin, $inhouse, CarbonImmutable::parse('2026-10-01'), 99);

        $preview = app(SalesLeadTargetService::class)->preview(CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(0, $preview['inhouse']);
        $this->assertSame(1, $preview['ojt']);
        $this->assertSame(1, $preview['skipped_unclassified']);
        $this->assertSame(1, $preview['kept_overrides']);
        $this->assertSame(1, $preview['inhouse_overrides']);
        $this->assertSame(1, $preview['existing_targets']);
        $this->assertSame(1, SalesLeadTarget::query()->count());
    }

    public function test_wp230_override_is_not_overwritten_and_other_month_is_unchanged(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $service = app(SalesLeadTargetService::class);
        $october = CarbonImmutable::parse('2026-10-01');

        $service->applyCategoryDefaults($this->superadmin, $october);
        $service->setOverride($this->superadmin, $inhouse, $october, 99);
        $result = $service->applyCategoryDefaults($this->superadmin, $october);

        $this->assertSame(1, $result['kept_overrides']);
        $this->assertSame(0, $result['written']);
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $inhouse->id, 'lead_target' => 99, 'is_override' => true]);

        $service->applyCategoryDefaults($this->superadmin, CarbonImmutable::parse('2026-11-01'));
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $inhouse->id, 'period_month' => 10, 'lead_target' => 99]);
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $inhouse->id, 'period_month' => 11, 'lead_target' => 15, 'is_override' => false]);
    }

    public function test_wp230_clear_override_returns_to_category_default_or_deletes_row(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $ojt = $this->sales(SalesCategory::Ojt, 'OJT');
        $service = app(SalesLeadTargetService::class);
        $month = CarbonImmutable::parse('2026-10-01');

        $service->setOverride($this->superadmin, $inhouse, $month, 99);
        $cleared = $service->clearOverride($this->superadmin, $inhouse, $month);
        $this->assertSame(15, $cleared->lead_target);
        $this->assertFalse($cleared->is_override);

        $service->setOverride($this->superadmin, $ojt, $month, 77);
        app(AppSettingService::class)->update($this->superadmin, ['sales_target.default_ojt' => null]);
        $this->assertNull($service->clearOverride($this->superadmin, $ojt, $month));
        $this->assertDatabaseMissing('sales_lead_targets', ['sales_user_id' => $ojt->id]);
    }

    public function test_wp230_non_superadmin_cannot_apply_set_or_clear_override(): void
    {
        $sales = $this->sales(SalesCategory::Inhouse, 'Sales');
        $service = app(SalesLeadTargetService::class);
        $month = CarbonImmutable::parse('2026-10-01');

        foreach ([
            fn () => $service->applyCategoryDefaults($sales, $month),
            fn () => $service->setOverride($sales, $sales, $month, 5),
            fn () => $service->clearOverride($sales, $sales, $month),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected AccessDeniedHttpException.');
            } catch (AccessDeniedHttpException) {
                $this->assertTrue(true);
            }
        }
        $this->assertDatabaseCount('sales_lead_targets', 0);
    }

    public function test_wp230_settings_page_shows_target_board_and_no_sidebar_menu(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $this->sales(SalesCategory::Ojt, 'OJT');
        $this->sales(null, 'Belum');
        app(SalesLeadTargetService::class)->setOverride($this->superadmin, $inhouse, CarbonImmutable::parse('2026-10-01'), 99);

        $this->actingAs($this->superadmin)
            ->get(route('admin.app-settings.index', ['month' => '2026-10']))
            ->assertOk()
            ->assertSee('id="target-lead"', false)
            ->assertSee('Target lead bulanan')
            ->assertSee('Simpan bawaan')
            ->assertSee('tidak diberi target. Lengkapi kategorinya di')
            ->assertSee('sales_category=unclassified', false)
            ->assertSee('1 sales sudah punya target untuk Oktober 2026; akan diperbarui.')
            ->assertSee('pengecualian tidak ditimpa')
            ->assertSee('Terapkan ke Oktober 2026')
            ->assertSee('Kembalikan ke bawaan')
            ->assertSee('+ Tambah pengecualian')
            ->assertDontSee('Target Lead Sales');
    }

    public function test_wp230_defaults_apply_and_override_routes_work_from_settings_page(): void
    {
        $inhouse = $this->sales(SalesCategory::Inhouse, 'Inhouse');
        $ojt = $this->sales(SalesCategory::Ojt, 'OJT');
        $service = app(SalesLeadTargetService::class);
        $service->setOverride($this->superadmin, $inhouse, CarbonImmutable::parse('2026-10-01'), 99);

        $this->actingAs($this->superadmin)->post(route('admin.app-settings.targets.defaults'), [
            'default_inhouse' => 20,
            'default_ojt' => 5,
        ])->assertRedirect(route('admin.app-settings.index', ['month' => now(config('app.timezone'))->format('Y-m')]).'#target-lead')
            ->assertSessionHas('success', 'Target bawaan disimpan.');

        $this->actingAs($this->superadmin)->post(route('admin.app-settings.targets.apply'), ['month' => '2026-10'])
            ->assertRedirect(route('admin.app-settings.index', ['month' => '2026-10']).'#target-lead')
            ->assertSessionHas('success', 'Target Oktober 2026 diterapkan ke 1 sales.');

        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $inhouse->id, 'lead_target' => 99, 'is_override' => true]);
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $ojt->id, 'lead_target' => 5, 'is_override' => false]);

        $this->actingAs($this->superadmin)->post(route('admin.app-settings.targets.override-store'), [
            'sales_user_id' => $ojt->id, 'month' => '2026-10', 'target_leads' => 42,
        ])->assertRedirect();
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $ojt->id, 'lead_target' => 42, 'is_override' => true]);

        $this->actingAs($this->superadmin)->post(route('admin.app-settings.targets.override-clear'), [
            'sales_user_id' => $ojt->id, 'month' => '2026-10',
        ])->assertRedirect();
        $this->assertDatabaseHas('sales_lead_targets', ['sales_user_id' => $ojt->id, 'lead_target' => 5, 'is_override' => false]);

        $this->actingAs($ojt)->post(route('admin.app-settings.targets.apply'), ['month' => '2026-10'])->assertForbidden();
    }

    private function sales(?SalesCategory $category, string $name): User
    {
        $user = $this->user('sales', $name);
        $user->forceFill(['sales_category' => $category])->saveQuietly();

        return $user->fresh();
    }

    private function user(string $roleSlug, string $name): User
    {
        $role = Role::firstOrCreate(['slug' => $roleSlug], ['name' => ucfirst($roleSlug), 'is_superadmin' => $roleSlug === 'superadmin']);

        return User::factory()->create([
            'name' => $name,
            'role_id' => $role->id,
            'branch_id' => $this->branch->id,
            'password_changed_at' => now(),
        ]);
    }
}
