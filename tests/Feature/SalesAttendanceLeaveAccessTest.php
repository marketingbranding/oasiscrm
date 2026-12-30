<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\OrganizationAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesAttendanceLeave;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\SalesAttendanceLeaveAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SalesAttendanceLeaveAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp262_request_and_cancel_require_eligible_ojt_owner_in_current_enabled_branch(): void
    {
        $branch = $this->branch();
        $owner = $this->user('sales', $branch);
        $other = $this->user('sales', $branch);
        $leave = $this->leave($owner);
        $gate = Gate::forUser($owner);

        $this->assertFalse($gate->allows('create', SalesAttendanceLeave::class));
        $this->enable($branch);
        $this->assertTrue($gate->allows('create', SalesAttendanceLeave::class));
        $this->assertTrue($gate->allows('cancel', $leave));
        $this->assertTrue($gate->allows('photo', $leave));
        $this->assertFalse(Gate::forUser($other)->allows('cancel', $leave));
        $this->assertFalse(Gate::forUser($other)->allows('photo', $leave));

        $owner->update(['sales_category' => SalesCategory::Inhouse]);
        $this->assertFalse($gate->allows('create', SalesAttendanceLeave::class));
        $this->assertFalse($gate->allows('cancel', $leave));
        $owner->update(['role_id' => $this->user('staff', $branch)->role_id]);
        $this->assertTrue(Gate::forUser($owner->fresh())->allows('photo', $leave));
    }

    public function test_wp262_all_current_coordinators_have_priority_and_final_proof_access_follows_reassignment(): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $supervisor = $this->user('supervisor', $branch);
        $owner = $this->user('sales', $branch, $supervisor);
        $leave = $this->leave($owner);
        $first = $this->user('sales_coordinator', $branch);
        $second = $this->user('sales_coordinator', $branch);
        $assignment = $this->assign($owner, $first);
        $this->assign($owner, $second);
        $other = $this->leave($this->user('sales', $branch));
        $access = app(SalesAttendanceLeaveAccess::class);

        foreach ([$first, $second] as $coordinator) {
            $queue = $access->pending($coordinator);
            $this->assertSame([$leave->id], $queue->pluck('id')->all());
            $this->assertTrue($queue->first()->relationLoaded('user'));
            $this->assertTrue($queue->first()->relationLoaded('branch'));
            $this->assertTrue(Gate::forUser($coordinator)->allows('decide', $leave));
            $this->assertFalse(Gate::forUser($coordinator)->allows('photo', $other));
        }
        $this->assertTrue(Gate::forUser($supervisor)->allows('review', SalesAttendanceLeave::class));
        $this->assertFalse($access->canDecide($supervisor, $leave));
        $this->assertTrue($access->pending($supervisor)->isEmpty());

        $leave->update(['status' => 'approved', 'decided_by' => $first->id, 'decided_at' => now()]);
        $assignment->update(['is_active' => false]);
        $this->assertFalse(Gate::forUser($first)->allows('photo', $leave));
        $this->assertTrue(Gate::forUser($second)->allows('photo', $leave));
        $this->assertTrue(Gate::forUser($second)->allows('decide', $leave));
        $this->assertTrue($access->pending($second)->isEmpty());
    }

    #[TestWith(['supervisor'])]
    #[TestWith(['branch_manager'])]
    public function test_wp262_only_direct_superior_falls_back_when_no_coordinator_can_login_or_access_origin(string $role): void
    {
        $origin = $this->branch();
        $new = $this->branch();
        $this->enable($origin, $new);
        $peer = $this->user($role, $origin);
        $boss = $this->user($role, $origin, $peer);
        $owner = $this->user('sales', $origin, $boss);
        $leave = $this->leave($owner);
        $owner->update(['branch_id' => $new->id]);
        $coordinator = $this->user('sales_coordinator', $new);
        $this->assign($owner, $coordinator);
        $access = app(SalesAttendanceLeaveAccess::class);

        $this->assertTrue($access->canReview($coordinator));
        $this->assertFalse($access->canDecide($coordinator, $leave));
        $this->assertFalse($access->canDecide($peer, $leave));
        $this->assertSame([$leave->id], $access->pending($boss)->pluck('id')->all());
        $this->assertTrue(Gate::forUser($boss)->allows('photo', $leave));

        $coordinator->branches()->attach($origin, ['can_view' => true, 'is_current' => true]);
        $this->assertTrue($access->canDecide($coordinator, $leave));
        $this->assertFalse($access->canDecide($boss, $leave));
        $coordinator->update(['must_change_password' => true]);
        $this->assertFalse($access->canReview($coordinator));
        $this->assertTrue($access->canDecide($boss, $leave));
        $owner->update(['supervisor_user_id' => $peer->id]);
        $this->assertFalse($access->canDecide($boss, $leave));
        $this->assertTrue($access->canDecide($peer, $leave));
    }

    public function test_wp262_disabled_origin_after_transfer_blocks_proof_and_decisions_but_not_owner_cancellation(): void
    {
        $origin = $this->branch();
        $new = $this->branch();
        $this->enable($origin);
        $owner = $this->user('sales', $origin);
        $leave = $this->leave($owner);
        $admin = $this->user('superadmin', $new);
        $gate = Gate::forUser($admin);
        $this->assertTrue($gate->allows('decide', $leave));
        $this->assertTrue($gate->allows('photo', $leave));
        $this->assertFalse($gate->allows('cancel', $leave));

        $owner->update(['branch_id' => $new->id]);
        $this->assertFalse(Gate::forUser($owner)->allows('cancel', $leave));
        $this->assertTrue(Gate::forUser($owner)->allows('photo', $leave));
        $this->enable($new);
        $this->assertTrue(Gate::forUser($owner)->allows('cancel', $leave));
        $this->assertFalse(Gate::forUser($owner)->allows('photo', $leave));
        $this->assertFalse($gate->allows('photo', $leave));
        $this->assertTrue($gate->allows('decide', $leave));
        $this->assertTrue(app(SalesAttendanceLeaveAccess::class)->pending($admin)->isEmpty());
        $this->assertFalse(Gate::forUser($this->user('supervisor', $origin))->allows('review', SalesAttendanceLeave::class));
    }

    public function test_wp262_pending_count_matches_visible_queue_without_loading_queue_relations(): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $coordinator = $this->user('sales_coordinator', $branch);
        $owner = $this->user('sales', $branch);
        $this->assign($owner, $coordinator);
        $this->leave($owner);
        $this->leave($this->user('sales', $branch));

        $access = app(SalesAttendanceLeaveAccess::class);
        $this->assertSame($access->pending($coordinator)->count(), $access->pendingCount($coordinator));
    }

    public function test_wp262_superadmin_can_decide_request_from_inactive_origin_branch(): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $owner = $this->user('sales', $branch);
        $leave = $this->leave($owner);
        $admin = $this->user('superadmin', $branch);
        $branch->update(['is_active' => false]);

        $this->assertTrue(Gate::forUser($admin)->allows('decide', $leave));
    }

    public function test_wp262_superadmin_cannot_decide_own_request_after_promotion(): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $owner = $this->user('sales', $branch);
        $leave = $this->leave($owner);
        $owner->update(['role_id' => $this->user('superadmin', $branch)->role_id]);
        $owner = $owner->fresh();

        $this->assertTrue($owner->isSuperadmin());
        $this->assertFalse(Gate::forUser($owner)->allows('decide', $leave));
        $this->assertTrue(Gate::forUser($owner)->allows('photo', $leave));
        $this->assertTrue(app(SalesAttendanceLeaveAccess::class)->pending($owner)->isEmpty());
    }

    #[TestWith(['sales'])]
    #[TestWith(['pusat'])]
    #[TestWith(['admin'])]
    #[TestWith(['manager'])]
    #[TestWith(['ass_manager'])]
    #[TestWith(['staff'])]
    #[TestWith(['sas'])]
    #[TestWith(['sam'])]
    public function test_wp262_supplemental_roles_and_recap_do_not_grant_review_or_proof(string $role): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $actor = $this->user($role, $branch);
        $actor->roles()->attach($this->user('sales_coordinator', $branch)->role_id);
        $owner = $this->user('sales', $branch, $actor);
        $this->assign($owner, $actor);
        $leave = $this->leave($owner);
        $gate = Gate::forUser($actor);

        $this->assertFalse($gate->allows('review', SalesAttendanceLeave::class));
        $this->assertFalse($gate->allows('decide', $leave));
        $this->assertFalse($gate->allows('photo', $leave));
        $this->assertTrue(app(SalesAttendanceLeaveAccess::class)->pending($actor)->isEmpty());
    }

    public function test_wp262_revoked_coordinator_permission_allows_supervisor_fallback(): void
    {
        $branch = $this->branch();
        $this->enable($branch);
        $boss = $this->user('supervisor', $branch);
        $owner = $this->user('sales', $branch, $boss);
        $coordinator = $this->user('sales_coordinator', $branch);
        $this->assign($owner, $coordinator);
        $leave = $this->leave($owner);
        $coordinator->role->permissions()->detach(Permission::where('slug', 'sales_attendance.approve_leave')->sole());

        $this->assertFalse(Gate::forUser($coordinator)->allows('decide', $leave));
        $this->assertTrue(Gate::forUser($boss)->allows('decide', $leave));
    }

    public function test_wp262_graph_uses_current_team_then_reporting_assignment_not_legacy_projection(): void
    {
        config(['organization.graph_mode' => 'graph']);
        $branch = $this->branch();
        $this->enable($branch);
        $legacyBoss = $this->user('supervisor', $branch);
        $boss = $this->user('branch_manager', $branch);
        $owner = $this->user('sales', $branch, $legacyBoss);
        $legacy = $this->user('sales_coordinator', $branch);
        $current = $this->user('sales_coordinator', $branch);
        $this->assign($owner, $legacy);
        $leave = $this->leave($owner);
        $attributes = ['branch_id' => $branch->id, 'started_at' => today()->subDay()];
        $owner->organizationAssignments()->create($attributes + ['parent_user_id' => $boss->id]);
        $team = $owner->organizationAssignments()->create($attributes + [
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'parent_user_id' => $current->id,
        ]);
        $access = app(SalesAttendanceLeaveAccess::class);

        $this->assertFalse($access->canDecide($legacy, $leave));
        $this->assertTrue($access->canDecide($current, $leave));
        $this->assertFalse($access->canDecide($boss, $leave));
        $team->update(['ended_at' => today()]);
        $this->assertFalse($access->canDecide($current, $leave));
        $this->assertFalse($access->canDecide($legacyBoss, $leave));
        $this->assertSame([$leave->id], $access->pending($boss)->pluck('id')->all());
    }

    private function branch(): Branch
    {
        return Branch::create(['code' => fake()->unique()->bothify('IZ###'), 'name' => 'Cabang Izin', 'is_active' => true]);
    }

    private function enable(Branch ...$branches): void
    {
        AppSetting::updateOrCreate(['key' => 'sales_attendance_ojt'], [
            'value' => ['mode' => 'branches', 'branch_ids' => collect($branches)->pluck('id')->all()],
            'group' => 'feature_flags',
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
    }

    private function user(string $role, Branch $branch, ?User $boss = null): User
    {
        $primary = Role::firstOrCreate(['slug' => $role], ['name' => $role, 'is_superadmin' => $role === 'superadmin']);

        return User::factory()->create([
            'role_id' => $primary->id,
            'branch_id' => $branch->id,
            'account_status' => AccountStatus::Active,
            'password_changed_at' => now(),
            'supervisor_user_id' => $boss?->id,
            'sales_category' => $role === 'sales' ? SalesCategory::Ojt : null,
        ]);
    }

    private function assign(User $owner, User $coordinator): SalesCoordinatorSales
    {
        return $owner->salesCoordinatorAssignments()->create(['coordinator_user_id' => $coordinator->id]);
    }

    private function leave(User $owner): SalesAttendanceLeave
    {
        return SalesAttendanceLeave::create([
            'user_id' => $owner->id, 'branch_id' => $owner->branch_id, 'type' => 'sakit',
            'start_date' => '2026-12-28', 'end_date' => '2026-12-28', 'status' => 'pending',
            'reason' => 'Demam', 'photo_path' => 'bukti.webp',
        ]);
    }
}
