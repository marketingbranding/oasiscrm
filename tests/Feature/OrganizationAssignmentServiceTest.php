<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\BranchAssignmentService;
use App\Services\ProjectAssignmentService;
use App\Services\WorkspaceAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrganizationAssignmentServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_assignment_requires_active_primary_membership_and_preserves_flags(): void
    {
        $first = $this->branch('SLO');
        $second = $this->branch('MGL');
        $user = $this->user('manager', $first);
        $superadmin = $this->user('superadmin', $first);

        app(BranchAssignmentService::class)->assign($user, [
            $first->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
            $second->id => ['can_view' => false, 'can_edit' => false, 'can_sync' => true, 'can_manage_members' => true],
        ], $second->id, $superadmin);

        $user = $user->fresh();
        $this->assertSame($second->id, $user->branch_id);
        $membership = $user->branches()->whereKey($second->id)->firstOrFail()->pivot;
        $this->assertFalse((bool) $membership->can_view);
        $this->assertTrue((bool) $membership->can_sync);
        $this->assertTrue((bool) $membership->can_manage_members);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $user->id, 'event' => 'branch_assignments_changed']);
    }

    public function test_branch_assignment_preserves_existing_flags_when_assignment_uses_plain_ids(): void
    {
        $branch = $this->branch('SLO');
        $user = $this->user('manager', $branch);
        $user->branches()->updateExistingPivot($branch->id, [
            'membership_role' => 'primary',
            'can_view' => false,
            'can_edit' => true,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);

        app(BranchAssignmentService::class)->assign($user, [$branch->id], $branch->id);

        $membership = $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot;
        $this->assertSame('primary', $membership->membership_role);
        $this->assertFalse((bool) $membership->can_view);
        $this->assertTrue((bool) $membership->can_edit);
        $this->assertTrue((bool) $membership->can_sync);
        $this->assertTrue((bool) $membership->can_manage_members);
    }

    public function test_br_user_edit_primary_non_admin_membership_is_not_editable(): void
    {
        $branch = $this->branch('SLO');
        $user = $this->user('manager', $branch);

        $membership = $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot;
        $this->assertFalse((bool) $membership->can_edit);
    }

    public function test_primary_membership_for_manager_remains_editable_for_legacy_lead_routes(): void
    {
        $branch = $this->branch('MGL');
        $user = $this->user('manager', $branch);

        $user->branches()->updateExistingPivot($branch->id, ['can_edit' => true]);

        $this->assertTrue((bool) $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot->can_edit);
    }

    public function test_br_user_edit_primary_admin_cabang_membership_defaults_to_editable(): void
    {
        $branch = $this->branch('SLO');
        $user = User::factory()->create([
            'role_id' => Role::where('slug', 'staff')->firstOrFail()->id,
            'staff_type' => 'admin_cabang',
            'branch_id' => $branch->id,
        ]);

        app(BranchAssignmentService::class)->assign($user, [$branch->id], $branch->id);

        $membership = $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot;
        $this->assertTrue((bool) $membership->can_edit);
    }

    public function test_new_primary_sales_membership_defaults_to_editable(): void
    {
        $branch = $this->branch('SLO');
        $user = User::factory()->create([
            'role_id' => Role::where('slug', 'sales')->firstOrFail()->id,
            'branch_id' => null,
        ]);

        app(BranchAssignmentService::class)->assign($user, [$branch->id], $branch->id);

        $membership = $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot;
        $this->assertTrue((bool) $membership->can_view);
        $this->assertTrue((bool) $membership->can_edit);
        $this->assertFalse((bool) $membership->can_sync);
        $this->assertFalse((bool) $membership->can_manage_members);
    }

    public function test_explicit_false_flag_overrides_existing_membership_flag(): void
    {
        $branch = $this->branch('SLO');
        $user = $this->user('sales', $branch);
        $user->branches()->updateExistingPivot($branch->id, ['can_edit' => true, 'can_sync' => true]);

        app(BranchAssignmentService::class)->assign($user, [
            $branch->id => ['can_edit' => false],
        ], $branch->id);

        $membership = $user->fresh()->branches()->whereKey($branch->id)->firstOrFail()->pivot;
        $this->assertFalse((bool) $membership->can_edit);
        $this->assertTrue((bool) $membership->can_sync);
    }

    public function test_transfer_keeps_existing_historical_membership_read_only(): void
    {
        $oldBranch = $this->branch('OLD');
        $newBranch = $this->branch('NEW');
        $user = $this->user('sales', $oldBranch);
        $user->branches()->attach($newBranch->id, [
            'is_current' => true,
            'can_view' => true,
            'can_edit' => true,
            'can_sync' => true,
            'can_manage_members' => true,
        ]);
        $superadmin = User::factory()->create([
            'role_id' => Role::where('slug', 'superadmin')->firstOrFail()->id,
            'branch_id' => null,
        ]);

        app(BranchAssignmentService::class)->assign($user, [$newBranch->id], $newBranch->id, $superadmin);

        $historical = $user->fresh()->branches()->whereKey($oldBranch->id)->firstOrFail()->pivot;
        $this->assertFalse((bool) $historical->is_current);
        $this->assertFalse((bool) $historical->can_edit);
        $this->assertFalse((bool) $historical->can_sync);
        $this->assertFalse((bool) $historical->can_manage_members);
    }

    public function test_branch_assignment_rejects_inactive_branch_and_keeps_existing_inactive_membership(): void
    {
        $active = $this->branch('SLO');
        $inactive = $this->branch('OLD');
        $user = $this->user('manager', $active);
        $user->branches()->attach($inactive->id, ['can_view' => true]);
        $inactive->update(['is_active' => false]);

        app(BranchAssignmentService::class)->assign($user, [$active->id], $active->id);
        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $inactive->id]);

        try {
            app(BranchAssignmentService::class)->assign($user, [$inactive->id], $inactive->id);
            $this->fail('Inactive branch assignment should fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('branch_ids', $exception->errors());
        }
    }

    public function test_project_assignment_supports_leadership_roles_and_keeps_one_primary(): void
    {
        $branch = $this->branch('SLO');
        $user = $this->user('supervisor', $branch);
        $first = $this->project($branch, 'Satu');
        $second = $this->project($branch, 'Dua');

        app(ProjectAssignmentService::class)->assign($user, [$first->id, $second->id], $second->id);

        $this->assertCount(2, $user->fresh()->assignedProjects);
        $this->assertSame(1, $user->assignedProjects()->wherePivot('is_primary', true)->count());
        $this->assertTrue($user->primaryAssignedProject()->firstOrFail()->is($second));
        $this->assertDatabaseHas('activity_log', ['subject_id' => $user->id, 'event' => 'project_assignments_changed']);
    }

    public function test_project_assignment_rejects_inactive_or_inaccessible_projects(): void
    {
        $branch = $this->branch('SLO');
        $otherBranch = $this->branch('MGL');
        $user = $this->user('supervisor', $branch);
        $inactive = $this->project($branch, 'Lama', false);
        $inaccessible = $this->project($otherBranch, 'Luar');

        foreach ([[$inactive->id, 'assigned_project_ids'], [$inaccessible->id, 'assigned_project_ids']] as [$projectId, $key]) {
            try {
                app(ProjectAssignmentService::class)->assign($user, [$projectId], $projectId);
                $this->fail('Invalid project assignment should fail.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }
    }

    public function test_workspace_access_honors_assignment_active_state_and_inclusive_date_window(): void
    {
        $branch = $this->branch('SLO');
        $sales = $this->user('sales', $branch);
        $current = $this->project($branch, 'Saat Ini');
        $future = $this->project($branch, 'Mendatang');
        $expired = $this->project($branch, 'Selesai');
        $inactive = $this->project($branch, 'Dinonaktifkan');

        app(ProjectAssignmentService::class)->assign($sales, [
            $current->id => ['assignment_start_date' => today(), 'assignment_end_date' => today()],
            $future->id => ['assignment_start_date' => today()->addDay()],
            $expired->id => ['assignment_end_date' => today()->subDay()],
            $inactive->id => ['is_active' => false],
        ], $current->id);

        $currentAssignment = $sales->assignedProjects()->whereKey($current->id)->firstOrFail()->pivot;
        $this->assertSame(today()->toDateString(), $currentAssignment->assignment_start_date->toDateString());
        $this->assertSame(today()->toDateString(), $currentAssignment->assignment_end_date->toDateString());
        $this->assertSame([$current->id], app(WorkspaceAccessService::class)->accessibleProjectIds($sales));
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function project(Branch $branch, string $name, bool $active = true): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => $active]);
    }

    private function user(string $role, Branch $branch): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->firstOrFail()->id, 'branch_id' => $branch->id]);
    }
}
