<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Wp245PermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp245_permission_migration_is_idempotent_audits_actual_revocations_and_restores_pre_wp_mappings(): void
    {
        $migration = require database_path('migrations/2026_12_22_160000_update_wp245_branch_fund_expense_access.php');
        $roles = Role::whereIn('slug', ['branch_manager', 'supervisor', 'admin'])->get()->keyBy('slug');
        $revokedSlugs = [
            'bridge_fund.manage_all',
            'bridge_fund.sync_all',
            'expenses.manage_all',
            'expenses.configure',
        ];
        $legacy = Permission::whereIn('slug', $revokedSlugs)->get();

        foreach ($roles as $role) {
            $role->permissions()->syncWithoutDetaching($legacy);
        }

        $migration->up();
        $migration->up();

        foreach ($roles as $roleSlug => $role) {
            $freshRole = $role->fresh();
            $permissions = $freshRole->permissions->pluck('slug')->all();

            foreach ($revokedSlugs as $slug) {
                $this->assertNotContains($slug, $permissions, $roleSlug);
            }

            $this->assertSame(1, ActivityLog::where('event', 'wp245_permissions_revoked')
                ->where('subject_type', Role::class)
                ->where('subject_id', $role->id)
                ->count(), $roleSlug);
            $this->assertSame($revokedSlugs, ActivityLog::where('event', 'wp245_permissions_revoked')
                ->where('subject_id', $role->id)
                ->firstOrFail()
                ->properties['revoked_slugs'], $roleSlug);
        }

        $this->assertSame(1, DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Akses Dana Talangan dan Pengeluaran untuk BM, SPV, dan Admin Cabang')
            ->count());

        $migration->down();

        $preWpMappings = [
            'branch_manager' => [
                'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
                'bridge_fund.view_branch', 'bridge_fund.manage_branch', 'bridge_fund.export_branch', 'bridge_fund.sync_branch',
            ],
            'supervisor' => [
                'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
                'bridge_fund.view_assigned', 'bridge_fund.manage_assigned', 'bridge_fund.export_assigned', 'bridge_fund.sync_assigned',
                'expenses.view_assigned', 'expenses.manage_assigned', 'expenses.export_assigned',
            ],
            'admin' => [
                'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
                'bridge_fund.view_branch', 'bridge_fund.manage_branch', 'bridge_fund.export_branch', 'bridge_fund.sync_branch',
            ],
        ];

        foreach ($preWpMappings as $roleSlug => $expected) {
            $actual = $roles[$roleSlug]->fresh()->permissions
                ->pluck('slug')
                ->filter(fn (string $slug): bool => str_starts_with($slug, 'bridge_fund.') || str_starts_with($slug, 'expenses.'))
                ->sort()
                ->values()
                ->all();

            sort($expected);
            $this->assertSame($expected, $actual, $roleSlug);
        }

        $this->assertSame(0, DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Akses Dana Talangan dan Pengeluaran untuk BM, SPV, dan Admin Cabang')
            ->count());
    }
}
