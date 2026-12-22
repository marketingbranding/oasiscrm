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

    public function test_wp245_permission_migration_is_idempotent_and_audits_actual_revocations(): void
    {
        $migration = require database_path('migrations/2026_12_22_160000_update_wp245_branch_fund_expense_access.php');
        $branchManager = Role::where('slug', 'branch_manager')->firstOrFail();
        $supervisor = Role::where('slug', 'supervisor')->firstOrFail();

        $legacy = Permission::whereIn('slug', [
            'bridge_fund.manage_all',
            'bridge_fund.sync_all',
            'expenses.manage_all',
            'expenses.configure',
        ])->get();
        $branchManager->permissions()->attach($legacy);
        $supervisor->permissions()->attach(Permission::where('slug', 'bridge_fund.manage_all')->firstOrFail());

        $migration->up();
        $migration->up();

        $this->assertFalse($branchManager->fresh()->permissions->contains('slug', 'bridge_fund.manage_all'));
        $this->assertFalse($branchManager->fresh()->permissions->contains('slug', 'expenses.manage_all'));
        $this->assertTrue($branchManager->fresh()->permissions->contains('slug', 'bridge_fund.view_branch'));
        $this->assertTrue($branchManager->fresh()->permissions->contains('slug', 'expenses.export_branch'));

        $this->assertSame(1, ActivityLog::where('event', 'wp245_permissions_revoked')
            ->where('subject_id', $branchManager->id)
            ->count());
        $this->assertSame([
            'bridge_fund.manage_all', 'bridge_fund.sync_all', 'expenses.manage_all', 'expenses.configure',
        ], ActivityLog::where('event', 'wp245_permissions_revoked')->where('subject_id', $branchManager->id)->value('properties')['revoked_slugs']);

        $migration->down();

        $restored = $branchManager->fresh()->permissions->pluck('slug')->all();
        $this->assertContains('bridge_fund.manage', $restored);
        $this->assertContains('bridge_fund.manage_branch', $restored);
        $this->assertContains('bridge_fund.sync_branch', $restored);
        $this->assertNotContains('expenses.view', $restored);
        $this->assertSame(0, DB::table('changelogs')->where('title', 'Akses Dana Talangan dan Pengeluaran untuk BM, SPV, dan Admin Cabang')->count());
    }
}
