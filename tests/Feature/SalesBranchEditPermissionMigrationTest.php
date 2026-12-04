<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SalesBranchEditPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_repairs_only_current_sales_primary_memberships_and_is_idempotent(): void
    {
        Log::spy();
        $primary = $this->branch('PRI');
        $secondary = $this->branch('SEC');
        $historical = $this->branch('HIS');
        $sales = $this->user('sales', $primary);
        $otherSales = $this->user('sales', $primary);
        $manager = $this->user('manager', $primary);

        DB::table('branch_user')->where('user_id', $sales->id)->where('branch_id', $primary->id)->update(['can_edit' => false]);
        $sales->branches()->attach($secondary->id, [
            'membership_role' => 'secondary',
            'is_current' => true,
            'can_view' => false,
            'can_edit' => false,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);
        $sales->branches()->attach($historical->id, [
            'membership_role' => 'historical',
            'is_current' => false,
            'can_view' => false,
            'can_edit' => false,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);
        $otherSales->branches()->updateExistingPivot($primary->id, ['can_edit' => true]);
        $manager->branches()->updateExistingPivot($primary->id, ['can_edit' => false, 'can_sync' => true, 'can_manage_members' => true]);

        $migration = require database_path('migrations/2026_12_04_130000_repair_sales_primary_branch_edit_permissions.php');
        $migration->up();

        $this->assertDatabaseHas('branch_user', ['user_id' => $sales->id, 'branch_id' => $primary->id, 'can_edit' => true]);
        $this->assertDatabaseHas('branch_user', [
            'user_id' => $sales->id,
            'branch_id' => $secondary->id,
            'membership_role' => 'secondary',
            'is_current' => true,
            'can_view' => false,
            'can_edit' => false,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);
        $this->assertDatabaseHas('branch_user', [
            'user_id' => $sales->id,
            'branch_id' => $historical->id,
            'membership_role' => 'historical',
            'is_current' => false,
            'can_view' => false,
            'can_edit' => false,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $otherSales->id, 'branch_id' => $primary->id, 'can_edit' => true]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $manager->id, 'branch_id' => $primary->id, 'can_edit' => false, 'can_sync' => true, 'can_manage_members' => true]);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['updated_rows'] === 1);

        $migration->up();

        Log::shouldHaveReceived('info')->twice();
        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', 'Pulihkan hak edit cabang utama Sales')->count());

        $migration->down();

        $this->assertDatabaseHas('branch_user', ['user_id' => $sales->id, 'branch_id' => $primary->id, 'can_edit' => true]);
        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => 'Pulihkan hak edit cabang utama Sales']);
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function user(string $role, Branch $branch): User
    {
        return User::factory()->create([
            'role_id' => Role::where('slug', $role)->firstOrFail()->id,
            'branch_id' => $branch->id,
        ]);
    }
}
