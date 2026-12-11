<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\NavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NavigationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_navigation_contains_only_allowlisted_workspaces(): void
    {
        $navigation = $this->navigationFor('sales', 'sales-pocketbook.index');

        $this->assertSame(['sales'], array_column($navigation, 'key'));
        $this->assertSame(['Buku Saku Sales'], $this->labels($navigation));
        $this->assertNotContains('Dashboard', $this->labels($navigation));
        $this->assertNotContains('Database', $this->labels($navigation));
        $this->assertNotContains('Pengeluaran', $this->labels($navigation));
        $this->assertNotContains('Dana Talangan', $this->labels($navigation));
        $this->assertNotContains('User', $this->labels($navigation));
    }

    public function test_operational_roles_receive_only_groups_granted_by_primary_role_permissions(): void
    {
        $this->setMonitoringFlag(true);
        $coordinator = $this->navigationFor('sales_coordinator');
        $branchManager = $this->navigationFor('branch_manager');
        $pusat = $this->navigationFor('pusat');

        $this->assertSame(['Dashboard', 'Tugas & Konten', 'Buku Saku Sales', 'Riwayat Tim', 'Antrean Lead', 'Changelog'], $this->labels($coordinator));
        $this->assertContains('Database', $this->labels($branchManager));
        $this->assertNotContains('Pengeluaran', $this->labels($branchManager));
        $this->assertContains('User', $this->labels($branchManager));
        $this->assertNotContains('Cabang', $this->labels($branchManager));
        $this->assertNotContains('Proyek', $this->labels($branchManager));
        $this->assertNotContains('Review Laporan', $this->labels($pusat));
        $this->assertNotContains('System Health', $this->labels($pusat));
    }

    public function test_br_team_history_navigation_hides_when_hierarchical_monitoring_is_disabled(): void
    {
        $this->setMonitoringFlag(false);

        $this->assertNotContains('Riwayat Tim', $this->labels($this->navigationFor('superadmin')));

        $this->setMonitoringFlag(true);

        $this->assertContains('Riwayat Tim', $this->labels($this->navigationFor('superadmin')));
    }

    public function test_buku_saku_destination_is_present_without_manual_sync_destinations_for_monitoring_roles(): void
    {
        foreach (['sales_coordinator', 'supervisor', 'admin', 'branch_manager'] as $role) {
            $navigation = $this->navigationFor($role, 'sales-pocketbook.index');
            $items = collect($navigation)->flatMap(fn (array $group) => $group['children']);

            $this->assertTrue($items->contains('route', 'sales-pocketbook.index'), "{$role} should retain Buku Saku navigation.");
            $this->assertFalse($items->contains(fn (array $item): bool => str_contains($item['route'], 'sync') || str_contains($item['route'], 'reconcile')), "{$role} should not receive a manual sync navigation destination.");
        }
    }

    public function test_superadmin_receives_every_safe_registered_destination_without_empty_groups(): void
    {
        $navigation = $this->navigationFor('superadmin');

        $this->assertSame(
            ['dashboard', 'database', 'activities', 'sales', 'operations', 'finance', 'reports', 'administration'],
            array_column($navigation, 'key'),
        );
        $this->assertContains('Cabang', $this->labels($navigation));
        $this->assertContains('Proyek', $this->labels($navigation));
        $this->assertContains('System Health', $this->labels($navigation));
        $this->assertContains('Maintenance', $this->labels($navigation));
        $this->assertContains('Design System', $this->labels($navigation));
        $this->assertNotContains('Lead Source', $this->labels($navigation));
        $this->assertNotContains([], array_column($navigation, 'children'));
    }

    public function test_maintained_navigation_item_is_retained_with_item_and_group_markers(): void
    {
        $navigation = app(NavigationService::class)->forUser(
            $this->user('superadmin'),
            'database.index',
            ['database' => true],
        );
        $databaseGroup = collect($navigation)->firstWhere('key', 'database');
        $database = $databaseGroup['children'][0];

        $this->assertTrue($databaseGroup['direct']);
        $this->assertTrue($databaseGroup['maintenance']);
        $this->assertTrue($database['maintenance']);
        $this->assertTrue($database['active']);
        $this->assertSame('database', $database['module_key']);
    }

    public function test_br_staff_admin_navigation_memoizes_permission_queries_per_user(): void
    {
        $user = $this->user('staff');
        $user->forceFill(['staff_type' => 'admin_cabang'])->saveQuietly();
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'role_permission')) {
                $queries++;
            }
        });

        app(NavigationService::class)->forUser($user);

        $this->assertSame(1, $queries);
    }

    public function test_supplemental_role_does_not_add_navigation_access(): void
    {
        $user = $this->user('sales');
        $user->roles()->attach(Role::query()->where('slug', 'superadmin')->firstOrFail());

        $navigation = app(NavigationService::class)->forUser($user->fresh('role.permissions'));

        $this->assertSame(['sales'], array_column($navigation, 'key'));
        $this->assertNotContains('Administrasi', array_column($navigation, 'label'));
        $this->assertNotContains('Maintenance', $this->labels($navigation));
    }

    public function test_sales_fee_report_requires_primary_admin_or_superadmin_and_sales_pocketbook_export_scope(): void
    {
        Route::get('/test-sales-fee-reports', fn () => null)->name('sales-fee-reports.index');

        $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();
        $adminRole->permissions()->attach(Permission::query()->where('slug', 'sales_pocketbook.view_own')->firstOrFail());
        $admin = $this->user('admin');
        $supplementalAdmin = $this->user('sales_coordinator');
        $supplementalAdmin->roles()->attach(Role::query()->where('slug', 'admin')->firstOrFail());

        $adminNavigation = app(NavigationService::class)->forUser($admin, 'sales-fee-reports.index');
        $superadminNavigation = app(NavigationService::class)->forUser($this->user('superadmin'), 'sales-fee-reports.index');
        $supplementalNavigation = app(NavigationService::class)->forUser($supplementalAdmin->fresh('role.permissions'));
        $reports = collect($adminNavigation)->firstWhere('key', 'reports');
        $feeReport = collect($reports['children'])->firstWhere('label', 'Laporan Aktivitas Sales');

        $this->assertSame('sales-fee-reports.index', $feeReport['route']);
        $this->assertSame('report', $feeReport['icon']);
        $this->assertSame('reports', $feeReport['accent']);
        $this->assertSame(['sales-fee-reports.*'], $feeReport['active_patterns']);
        $this->assertTrue($feeReport['active']);
        $this->assertTrue($reports['active']);
        $this->assertNotContains('Review Laporan', $this->labels($adminNavigation));
        $this->assertContains('Laporan Aktivitas Sales', $this->labels($superadminNavigation));
        $this->assertNotContains('Laporan Aktivitas Sales', $this->labels($supplementalNavigation));
    }

    public function test_database_is_direct_group_and_sales_keeps_buku_saku_and_consumer_workspaces(): void
    {
        $this->setMonitoringFlag(true);
        $navigation = $this->navigationFor('superadmin', 'consumer-database.workspace');
        $database = collect($navigation)->firstWhere('key', 'database');
        $sales = collect($navigation)->firstWhere('key', 'sales');
        $labels = array_column($sales['children'], 'label');

        $this->assertSame(['Buku Saku Sales', 'Riwayat Tim', 'Antrean Lead', 'Database Konsumen', 'NUP / Waiting List', 'Konsumen Progress', 'Selesai'], $labels);
        $this->assertSame('Database', $database['label']);
        $this->assertSame('database', $database['icon']);
        $this->assertTrue($database['direct']);
        $this->assertTrue(collect($sales['children'])->firstWhere('label', 'Database Konsumen')['active']);
        $this->assertNotContains('Database', $labels);
    }

    public function test_konsumen_progress_navigation_requires_permission_and_scope(): void
    {
        $user = $this->user('branch_manager');
        $user->role->permissions()->detach(Permission::query()->where('slug', 'consumer_progress.view')->firstOrFail());

        $navigation = app(NavigationService::class)->forUser($user->fresh('role.permissions'), 'konsumen-progress.index');

        $this->assertNotContains('Konsumen Progress', $this->labels($navigation));
    }

    public function test_current_route_marks_child_and_parent_active(): void
    {
        $navigation = $this->navigationFor('superadmin', 'kavlings.index');
        $administration = collect($navigation)->firstWhere('key', 'administration');
        $project = collect($administration['children'])->firstWhere('label', 'Proyek');

        $this->assertTrue($administration['active']);
        $this->assertTrue($project['active']);
        $this->assertContains('kavlings.*', $project['active_patterns']);
    }

    public function test_design_system_marks_administration_and_destination_active(): void
    {
        $navigation = $this->navigationFor('superadmin', 'admin.design-system');
        $administration = collect($navigation)->firstWhere('key', 'administration');
        $designSystem = collect($administration['children'])->firstWhere('label', 'Design System');

        $this->assertTrue($administration['active']);
        $this->assertTrue($designSystem['active']);
        $this->assertSame('admin.design-system', $designSystem['route']);
    }

    private function navigationFor(string $role, ?string $routeName = null): array
    {
        return app(NavigationService::class)->forUser($this->user($role), $routeName);
    }

    private function setMonitoringFlag(bool $enabled): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'org_hierarchical_monitoring'], ['value' => json_encode($enabled), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('org_hierarchical_monitoring');
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'password_changed_at' => now(),
        ])->load('role.permissions');
    }

    private function labels(array $navigation): array
    {
        return collect($navigation)->flatMap(fn (array $group) => array_column($group['children'], 'label'))->all();
    }
}
