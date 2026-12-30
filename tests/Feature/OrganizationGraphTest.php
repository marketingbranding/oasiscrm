<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Exceptions\OrganizationAssignmentConflictException;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\OrganizationAssignment;
use App\Models\OrganizationUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use App\Models\UserImportBatch;
use App\Models\UserImportRow;
use App\Policies\SalesLeadPolicy;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\OrganizationBackfillService;
use App\Services\OrganizationGraphService;
use App\Services\OrganizationScopeService;
use App\Services\ReportingHierarchyService;
use App\Services\SalesCoordinatorAssignmentService;
use App\Services\SalesTeamScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrganizationGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_move_retains_history_and_updates_legacy_projection_without_changing_role(): void
    {
        $branch = $this->branch('MGL');
        $actor = $this->user('superadmin', $branch);
        $supervisor = $this->user('supervisor', $branch);
        $firstCoordinator = $this->user('sales_coordinator', $branch);
        $secondCoordinator = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $graph = app(OrganizationGraphService::class);

        $graph->assign($firstCoordinator, $supervisor);
        $graph->assign($secondCoordinator, $supervisor);
        $initial = $graph->assign($sales, $firstCoordinator);

        $graph->move($actor, $sales, $secondCoordinator, expectedAssignmentId: $initial->id, expectedVersion: 1);
        app(SalesCoordinatorAssignmentService::class)->assign($sales, $secondCoordinator);

        $this->assertSame('sales', $sales->fresh()->role->slug);
        $this->assertSame($secondCoordinator->id, $graph->currentParent($sales)?->id);
        $this->assertSame(2, $graph->historicalAssignments($sales)->count());
        $this->assertSame($firstCoordinator->id, $graph->historicalAssignments($sales)->last()->parent_user_id);
        $this->assertContains($sales->id, $graph->descendantIds($supervisor));
        $this->assertDatabaseHas('sales_coordinator_sales', [
            'coordinator_user_id' => $secondCoordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $sales->id,
            'event' => 'organization_assignment_changed',
        ]);
    }

    public function test_graph_rejects_cycles_self_parent_and_invalid_role_relationships(): void
    {
        $branch = $this->branch('SLO');
        $actor = $this->user('superadmin', $branch);
        $first = $this->user('supervisor', $branch);
        $second = $this->user('supervisor', $branch);
        $third = $this->user('supervisor', $branch);
        $graph = app(OrganizationGraphService::class);

        $graph->assign($second, $first);
        $graph->assign($third, $second);

        $this->expectException(ValidationException::class);
        $graph->move($actor, $first, $third);
    }

    public function test_graph_rejects_self_parent_and_lower_authority_parent(): void
    {
        $branch = $this->branch('BDG');
        $actor = $this->user('superadmin', $branch);
        $sales = $this->user('sales', $branch);
        $coordinator = $this->user('sales_coordinator', $branch);
        $graph = app(OrganizationGraphService::class);

        try {
            $graph->move($actor, $sales, $sales);
            $this->fail('Self-parent assignment should fail.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ValidationException::class);
        $graph->move($actor, $coordinator, $sales);
    }

    public function test_onboarding_supervisor_creates_canonical_assignment_for_pending_users(): void
    {
        $branch = $this->branch('ONB');
        $actor = $this->user('superadmin', $branch);
        $parent = $this->user('supervisor', $branch);
        $child = $this->user('sales', $branch);
        $parent->forceFill(['account_status' => AccountStatus::PendingInvitation])->save();
        $child->forceFill(['account_status' => AccountStatus::PendingInvitation])->save();
        $batch = UserImportBatch::create([
            'original_filename' => 'onboarding.xlsx',
            'uploaded_by' => $actor->id,
            'status' => UserImportBatch::STATUS_PROCESSING,
        ]);
        $parentRow = UserImportRow::create([
            'batch_id' => $batch->id,
            'row_number' => 1,
            'raw_data' => [],
            'normalized_data' => [],
            'validation_status' => UserImportRow::VALIDATION_VALID,
            'created_user_id' => $parent->id,
        ]);
        UserImportRow::create([
            'batch_id' => $batch->id,
            'row_number' => 2,
            'raw_data' => [],
            'normalized_data' => [],
            'validation_status' => UserImportRow::VALIDATION_VALID,
            'created_user_id' => $child->id,
        ]);

        app(ReportingHierarchyService::class)->assignOnboardingSupervisor($child, $parent, $batch, $actor, $parentRow->id);

        $this->assertSame($parent->id, $child->fresh()->supervisor_user_id);
        $this->assertDatabaseHas('organization_assignments', [
            'user_id' => $child->id,
            'parent_user_id' => $parent->id,
            'organization_unit_id' => $child->fresh()->organization_unit_id,
            'is_active' => true,
        ]);
    }

    public function test_central_user_can_parent_a_branch_user_without_moving_the_branch_tree(): void
    {
        $branch = $this->branch('CTR');
        $actor = $this->user('superadmin', $branch);
        $central = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'pusat')->value('id'),
            'branch_id' => null,
            'is_active' => true,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
        ]);
        $branchUser = $this->user('sales', $branch);

        app(OrganizationGraphService::class)->move($actor, $branchUser, $central);

        $this->assertSame($central->id, app(OrganizationGraphService::class)->currentParent($branchUser)?->id);
        $this->assertSame($branch->id, $branchUser->fresh()->branch_id);
        $this->assertSame($branchUser->fresh()->organization_unit_id, OrganizationAssignment::query()->where('user_id', $branchUser->id)->current()->value('organization_unit_id'));
    }

    public function test_moving_user_to_branch_unit_adds_membership_and_makes_it_primary(): void
    {
        $firstBranch = $this->branch('U1A');
        $targetBranch = $this->branch('U1B');
        $actor = $this->user('superadmin', $firstBranch);
        $user = $this->user('staff', $firstBranch);
        $targetUnit = OrganizationUnit::query()->where('branch_id', $targetBranch->id)->firstOrFail();

        app(OrganizationGraphService::class)->moveToUnit($actor, $user, $targetUnit->id, $user->organization_unit_id);

        $user->refresh();
        $this->assertSame($targetBranch->id, $user->branch_id);
        $this->assertSame($targetUnit->id, $user->organization_unit_id);
        $this->assertTrue($user->branches()->whereKey($targetBranch->id)->exists());
        $this->assertDatabaseHas('activity_log', ['subject_id' => $user->id, 'event' => 'organization_unit_changed']);
    }

    public function test_wp261_chart_returns_to_an_old_branch_without_reviving_other_history(): void
    {
        $first = $this->branch('RET');
        $second = $this->branch('NEW');
        $other = $this->branch('HIS');
        $actor = $this->user('superadmin', $first);
        $user = $this->user('sales', $first);
        $user->branches()->attach($other->id, ['is_current' => false, 'can_view' => false]);
        $firstUnit = OrganizationUnit::where('branch_id', $first->id)->firstOrFail();
        $secondUnit = OrganizationUnit::where('branch_id', $second->id)->firstOrFail();
        $graph = app(OrganizationGraphService::class);

        $user = $graph->moveToUnit($actor, $user, $secondUnit->id, $user->organization_unit_id);
        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $first->id, 'is_current' => false]);
        $user = $graph->moveToUnit($actor, $user, $firstUnit->id, $secondUnit->id);

        $this->assertSame($first->id, $user->branch_id);
        $this->assertDatabaseHas('branch_user', [
            'user_id' => $user->id, 'branch_id' => $first->id, 'is_current' => true,
            'can_view' => true, 'can_edit' => true, 'can_sync' => false, 'can_manage_members' => false,
        ]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $second->id, 'is_current' => false]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $other->id, 'is_current' => false, 'can_view' => false]);
    }

    public function test_wp261_chart_move_within_operational_branch_keeps_active_extras_and_ignores_inactive_history(): void
    {
        $branch = $this->branch('CUR');
        $extra = $this->branch('EXT');
        $history = $this->branch('HIS');
        $actor = $this->user('superadmin', $branch);
        $user = $this->user('staff', $branch);
        $user->branches()->attach($extra->id, ['is_current' => true, 'can_sync' => true]);
        $user->branches()->attach($history->id, ['is_current' => false]);
        $history->update(['is_active' => false]);
        $central = OrganizationUnit::where('unit_type', 'central')->firstOrFail();
        $branchUnit = OrganizationUnit::where('branch_id', $branch->id)->firstOrFail();
        $graph = app(OrganizationGraphService::class);

        $user = $graph->moveToUnit($actor, $user, $central->id, $user->organization_unit_id);
        $graph->moveToUnit($actor, $user, $branchUnit->id, $central->id);

        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $extra->id, 'is_current' => true, 'can_sync' => true]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $user->id, 'branch_id' => $history->id, 'is_current' => false]);
    }

    public function test_moving_user_to_pusat_preserves_operational_branch_access(): void
    {
        $branch = $this->branch('U2A');
        $actor = $this->user('superadmin', $branch);
        $user = $this->user('staff', $branch);
        $centralUnit = OrganizationUnit::query()->where('unit_type', 'central')->firstOrFail();

        app(OrganizationGraphService::class)->moveToUnit($actor, $user, $centralUnit->id, $user->organization_unit_id);

        $user->refresh();
        $this->assertSame($branch->id, $user->branch_id);
        $this->assertSame($centralUnit->id, $user->organization_unit_id);
        $this->assertTrue($user->branches()->whereKey($branch->id)->exists());
    }

    public function test_explicit_null_unit_precondition_is_checked_for_unassigned_users(): void
    {
        $branch = $this->branch('U2B');
        $targetBranch = $this->branch('U2C');
        $actor = $this->user('superadmin', $branch);
        $user = $this->user('staff', $branch);
        $targetUnit = OrganizationUnit::query()->where('branch_id', $targetBranch->id)->firstOrFail();
        $user->forceFill(['organization_unit_id' => $targetUnit->id])->saveQuietly();

        $this->expectException(OrganizationAssignmentConflictException::class);

        app(OrganizationGraphService::class)->moveToUnit(
            $actor,
            $user,
            OrganizationUnit::query()->where('unit_type', 'central')->firstOrFail()->id,
            null,
            null,
            true,
        );
    }

    public function test_removing_user_from_structure_keeps_account_access_and_closes_assignment(): void
    {
        $branch = $this->branch('U3A');
        $actor = $this->user('superadmin', $branch);
        $parent = $this->user('supervisor', $branch);
        $user = $this->user('staff', $branch);
        $graph = app(OrganizationGraphService::class);
        $assignment = $graph->assign($user, $parent);

        $result = $graph->removeFromStructure($actor, $user, $user->organization_unit_id, $assignment->id, $assignment->lock_version);

        $user->refresh();
        $this->assertNull($user->organization_unit_id);
        $this->assertNull($user->supervisor_user_id);
        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->branches()->whereKey($branch->id)->exists());
        $this->assertFalse(OrganizationAssignment::query()->current()->where('user_id', $user->id)->exists());
        $this->assertSame($user->id, $result->id);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $user->id, 'event' => 'organization_user_removed']);
    }

    public function test_graph_rejects_stale_moves_with_conflict_and_no_duplicate_active_assignment(): void
    {
        $branch = $this->branch('RVA');
        $actor = $this->user('superadmin', $branch);
        $first = $this->user('sales_coordinator', $branch);
        $second = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $graph = app(OrganizationGraphService::class);
        $current = $graph->assign($sales, $first);

        $graph->move($actor, $sales, $second, expectedAssignmentId: $current->id, expectedVersion: 1);

        $this->expectException(OrganizationAssignmentConflictException::class);
        $graph->move($actor, $sales, $first, expectedAssignmentId: $current->id, expectedVersion: 1);
    }

    public function test_backfill_is_dry_run_then_idempotent_and_preserves_legacy_rows(): void
    {
        $branch = $this->branch('PLB');
        $coordinator = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);
        $service = app(OrganizationBackfillService::class);

        $dryRun = $service->run();
        $this->assertSame(1, $dryRun['assignments_proposed']);
        $this->assertSame(0, $dryRun['created']);
        $this->assertDatabaseCount('organization_assignments', 0);

        config(['organization.backfill_isolated' => true]);
        $result = $service->runControlled([$sales->id], true, true);
        $this->assertSame(1, $result['created']);
        $this->assertDatabaseCount('organization_assignments', 1);
        $this->assertDatabaseCount('sales_coordinator_sales', 1);

        $again = $service->runControlled([$sales->id], true, true);
        $this->assertSame(1, $again['already_migrated']);
        $this->assertSame(0, $again['created']);
        $this->assertDatabaseCount('organization_assignments', 1);
    }

    public function test_backfill_migrates_legacy_hierarchy_without_writes_in_dry_run_and_is_idempotent(): void
    {
        $branch = $this->branch('LGC');
        $supervisor = $this->user('supervisor', $branch);
        $coordinatorOne = $this->user('sales_coordinator', $branch);
        $coordinatorTwo = $this->user('sales_coordinator', $branch);
        $salesA = $this->user('sales', $branch);
        $salesB = $this->user('sales', $branch);
        $salesC = $this->user('sales', $branch);

        $coordinatorOne->forceFill(['supervisor_user_id' => $supervisor->id])->saveQuietly();
        $coordinatorTwo->forceFill(['supervisor_user_id' => $supervisor->id])->saveQuietly();
        $this->legacySalesMapping($coordinatorOne, $salesA);
        $this->legacySalesMapping($coordinatorOne, $salesB);
        $this->legacySalesMapping($coordinatorTwo, $salesC);

        $service = app(OrganizationBackfillService::class);
        $dryRun = $service->run();

        $this->assertSame(5, $dryRun['assignments_proposed']);
        $this->assertSame(0, $dryRun['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
        $this->assertDatabaseCount('sales_coordinator_sales', 3);

        config(['organization.backfill_isolated' => true]);
        $actual = $service->runControlled([$coordinatorOne->id, $coordinatorTwo->id, $salesA->id, $salesB->id, $salesC->id], true, true);

        $this->assertSame(5, $actual['created']);
        $this->assertSame(5, $actual['assignments_proposed']);
        $this->assertSame(2, OrganizationAssignment::query()->current()->count());
        $this->assertSame($supervisor->id, app(OrganizationGraphService::class)->currentParent($coordinatorOne)?->id);
        $this->assertSame($supervisor->id, app(OrganizationGraphService::class)->currentParent($coordinatorTwo)?->id);
        $this->assertNull(app(OrganizationGraphService::class)->currentParent($salesA));
        $this->assertNull(app(OrganizationGraphService::class)->currentParent($salesB));
        $this->assertNull(app(OrganizationGraphService::class)->currentParent($salesC));
        $this->assertSame($coordinatorOne->id, app(OrganizationGraphService::class)->currentSalesTeamCoordinator($salesA)?->id);
        $this->assertSame($coordinatorOne->id, app(OrganizationGraphService::class)->currentSalesTeamCoordinator($salesB)?->id);
        $this->assertSame($coordinatorTwo->id, app(OrganizationGraphService::class)->currentSalesTeamCoordinator($salesC)?->id);

        $again = $service->runControlled([$coordinatorOne->id, $coordinatorTwo->id, $salesA->id, $salesB->id, $salesC->id], true, true);

        $this->assertSame(0, $again['assignments_proposed']);
        $this->assertSame(0, $again['created']);
        $this->assertSame(5, $again['already_migrated']);
        $this->assertSame(2, OrganizationAssignment::query()->current()->count());
        $this->assertSame(3, OrganizationAssignment::query()->currentSalesTeam()->count());
        $this->assertDatabaseCount('sales_coordinator_sales', 3);
    }

    public function test_backfill_command_runs_dry_run_actual_and_second_pass_on_legacy_fixture(): void
    {
        $branch = $this->branch('CMD');
        $supervisor = $this->user('supervisor', $branch);
        $coordinator = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $coordinator->forceFill(['supervisor_user_id' => $supervisor->id])->saveQuietly();
        $this->legacySalesMapping($coordinator, $sales);

        $this->artisan('organization:backfill', ['--dry-run' => true])->assertExitCode(0);
        $this->assertDatabaseCount('organization_assignments', 0);

        config(['organization.backfill_isolated' => true]);
        $this->artisan('organization:backfill', [
            '--write' => true,
            '--confirm-isolated' => true,
            '--user' => [$coordinator->id, $sales->id],
        ])->assertExitCode(0);
        $this->assertDatabaseCount('organization_assignments', 2);

        $this->artisan('organization:backfill', [
            '--write' => true,
            '--confirm-isolated' => true,
            '--user' => [$coordinator->id, $sales->id],
        ])->assertExitCode(0);
        $this->assertDatabaseCount('organization_assignments', 2);
        $this->assertSame(1, OrganizationAssignment::query()->current()->count());
    }

    public function test_backfill_preserves_distinct_coordinator_and_supervisor_relationships(): void
    {
        $branch = $this->branch('AMB');
        $coordinatorOne = $this->user('sales_coordinator', $branch);
        $coordinatorTwo = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $sales->forceFill(['supervisor_user_id' => $coordinatorTwo->id])->saveQuietly();
        $mapping = $this->legacySalesMapping($coordinatorOne, $sales);

        config(['organization.backfill_isolated' => true]);
        $report = app(OrganizationBackfillService::class)->runControlled([$sales->id], true, true);

        $this->assertSame(0, $report['conflicts']);
        $this->assertSame(2, $report['created']);
        $this->assertDatabaseHas('organization_assignments', [
            'user_id' => $sales->id,
            'parent_user_id' => $coordinatorTwo->id,
            'relationship_type' => OrganizationAssignment::REPORTS_TO,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('organization_assignments', [
            'user_id' => $sales->id,
            'parent_user_id' => $coordinatorOne->id,
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('sales_coordinator_sales', ['id' => $mapping->id, 'is_active' => true]);
        $this->assertSame($coordinatorTwo->id, $sales->fresh()->supervisor_user_id);
    }

    public function test_backfill_reports_multiple_active_coordinators_without_mutation(): void
    {
        $branch = $this->branch('MLT');
        $coordinatorOne = $this->user('sales_coordinator', $branch);
        $coordinatorTwo = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $first = $this->legacySalesMapping($coordinatorOne, $sales);
        $second = $this->legacySalesMapping($coordinatorTwo, $sales);

        $report = app(OrganizationBackfillService::class)->run(true);

        $this->assertSame(1, $report['multiple_active_coordinator_assignments']);
        $this->assertSame(0, $report['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
        $this->assertDatabaseHas('sales_coordinator_sales', ['id' => $first->id, 'is_active' => true]);
        $this->assertDatabaseHas('sales_coordinator_sales', ['id' => $second->id, 'is_active' => true]);
    }

    public function test_backfill_reports_legacy_cycle_without_partial_writes(): void
    {
        $branch = $this->branch('CYC');
        $first = $this->user('supervisor', $branch);
        $second = $this->user('supervisor', $branch);
        $first->forceFill(['supervisor_user_id' => $second->id])->saveQuietly();
        $second->forceFill(['supervisor_user_id' => $first->id])->saveQuietly();

        $report = app(OrganizationBackfillService::class)->run(true);

        $this->assertSame(2, $report['cycles']);
        $this->assertSame(0, $report['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
        $this->assertSame($second->id, $first->fresh()->supervisor_user_id);
        $this->assertSame($first->id, $second->fresh()->supervisor_user_id);
    }

    public function test_backfill_reports_inactive_parent_without_mutation(): void
    {
        $branch = $this->branch('INA');
        $parent = $this->user('supervisor', $branch);
        $child = $this->user('sales_coordinator', $branch);
        $parent->forceFill(['is_active' => false, 'account_status' => AccountStatus::Inactive])->saveQuietly();
        $child->forceFill(['supervisor_user_id' => $parent->id])->saveQuietly();

        $report = app(OrganizationBackfillService::class)->run(true);

        $this->assertSame(1, $report['inactive_parents']);
        $this->assertSame(0, $report['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
    }

    public function test_backfill_reports_missing_legacy_parent_without_mutation(): void
    {
        $branch = $this->branch('MIS');
        $child = $this->user('sales_coordinator', $branch);
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $child->forceFill(['supervisor_user_id' => 999999])->saveQuietly();

        $report = app(OrganizationBackfillService::class)->run(true);

        $this->assertSame(1, $report['missing_users']);
        $this->assertSame(0, $report['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
    }

    public function test_backfill_reports_invalid_legacy_reporting_role_without_mutation(): void
    {
        $branch = $this->branch('ROL');
        $parent = $this->user('sales', $branch);
        $child = $this->user('sales_coordinator', $branch);
        $child->forceFill(['supervisor_user_id' => $parent->id])->saveQuietly();

        $report = app(OrganizationBackfillService::class)->run(true);

        $this->assertSame(1, $report['invalid_role_relationships']);
        $this->assertSame(0, $report['created']);
        $this->assertDatabaseCount('organization_assignments', 0);
    }

    public function test_supplemental_role_cannot_move_a_user_without_primary_permission(): void
    {
        $branch = $this->branch('KDI');
        $actor = $this->user('sales', $branch);
        $actor->roles()->attach(Role::query()->where('slug', 'pusat')->firstOrFail());
        $target = $this->user('sales', $branch);
        $parent = $this->user('sales_coordinator', $branch);

        $this->assertFalse(app(OrganizationGraphService::class)->canMove($actor, $target, $parent));
    }

    public function test_canonical_mode_routes_reporting_and_sales_team_reads_through_graph(): void
    {
        config(['organization.graph_mode' => 'canonical']);
        $branch = $this->branch('JPR');
        $supervisor = $this->user('supervisor', $branch);
        $coordinator = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        $graph = app(OrganizationGraphService::class);

        $graph->assign($coordinator, $supervisor);
        $graph->assign($sales, $coordinator);
        $graph->assignSalesTeamMember($sales, $coordinator);

        $this->assertContains($sales->id, app(OrganizationScopeService::class)->teamIds($supervisor));
        $this->assertTrue(app(SalesTeamScopeService::class)->contains($coordinator, $sales));
    }

    public function test_canonical_manager_scope_excludes_sales_with_inactive_account_status(): void
    {
        config(['organization.graph_mode' => 'canonical']);
        $branch = $this->branch('JPA');
        $manager = $this->user('manager', $branch);
        $activeSales = $this->user('sales', $branch);
        $inactiveSales = $this->user('sales', $branch);
        $graph = app(OrganizationGraphService::class);

        $graph->assign($activeSales, $manager);
        $graph->assign($inactiveSales, $manager);
        $inactiveSales->forceFill(['account_status' => AccountStatus::Inactive])->saveQuietly();

        $salesIds = app(SalesTeamScopeService::class)->for($manager)['sales']->pluck('id')->all();

        $this->assertContains($activeSales->id, $salesIds);
        $this->assertNotContains($inactiveSales->id, $salesIds);
    }

    public function test_canonical_hierarchy_scope_does_not_read_legacy_supervisor_chain(): void
    {
        config(['organization.graph_mode' => 'canonical']);
        $branch = $this->branch('TGR');
        $supervisor = $this->user('supervisor', $branch);
        $coordinator = $this->user('sales_coordinator', $branch);
        $graph = app(OrganizationGraphService::class);

        $graph->assign($coordinator, $supervisor);
        $coordinator->forceFill(['supervisor_user_id' => null])->saveQuietly();

        $this->assertContains($supervisor->id, app(OrganizationScopeService::class)->hierarchyIds($coordinator));
    }

    public function test_shadow_parity_has_zero_mismatch_for_parent_children_descendants_and_scopes(): void
    {
        $branch = $this->branch('PAR');
        $supervisor = $this->user('supervisor', $branch);
        $coordinatorOne = $this->user('sales_coordinator', $branch);
        $coordinatorTwo = $this->user('sales_coordinator', $branch);
        $salesA = $this->user('sales', $branch);
        $salesB = $this->user('sales', $branch);
        $salesC = $this->user('sales', $branch);
        $coordinatorOne->forceFill(['supervisor_user_id' => $supervisor->id])->saveQuietly();
        $coordinatorTwo->forceFill(['supervisor_user_id' => $supervisor->id])->saveQuietly();
        $this->legacySalesMapping($coordinatorOne, $salesA);
        $this->legacySalesMapping($coordinatorOne, $salesB);
        $this->legacySalesMapping($coordinatorTwo, $salesC);
        $graph = app(OrganizationGraphService::class);
        $graph->assign($coordinatorOne, $supervisor);
        $graph->assign($coordinatorTwo, $supervisor);
        $salesCoordinatorAssignments = app(SalesCoordinatorAssignmentService::class);
        $salesCoordinatorAssignments->assign($salesA, $coordinatorOne);
        $salesCoordinatorAssignments->assign($salesB, $coordinatorOne);
        $salesCoordinatorAssignments->assign($salesC, $coordinatorTwo);

        config(['organization.graph_mode' => 'legacy']);
        app()->forgetScopedInstances();
        $legacyHierarchy = app(ReportingHierarchyService::class);
        $legacyScope = app(OrganizationScopeService::class);
        $legacySalesTeam = app(SalesTeamScopeService::class);
        $legacyDirectChildren = User::query()->where('supervisor_user_id', $supervisor->id)->pluck('id')->sort()->values()->all();
        $legacyCoordinatorChildren = User::query()->where('supervisor_user_id', $coordinatorOne->id)->pluck('id')->sort()->values()->all();
        $legacyDescendants = collect($legacyHierarchy->descendantIds($supervisor))->sort()->values()->all();
        $legacyCoordinatorSales = $legacySalesTeam->currentSales($coordinatorOne)->pluck('id')->sort()->values()->all();
        $legacyTeamIds = collect($legacyScope->teamIds($supervisor))->sort()->values()->all();
        $legacyHierarchyIds = collect($legacyScope->hierarchyIds($coordinatorOne))->sort()->values()->all();

        config(['organization.graph_mode' => 'canonical']);
        app()->forgetScopedInstances();
        $canonicalScope = app(OrganizationScopeService::class);
        $canonicalSalesTeam = app(SalesTeamScopeService::class);
        $canonicalDirectChildren = app(OrganizationGraphService::class)->directChildren($supervisor)->pluck('id')->sort()->values()->all();
        $canonicalCoordinatorChildren = app(OrganizationGraphService::class)->directChildren($coordinatorOne)->pluck('id')->sort()->values()->all();
        $canonicalDescendants = collect(app(OrganizationGraphService::class)->descendantIds($supervisor))->sort()->values()->all();
        $canonicalCoordinatorSales = $canonicalSalesTeam->currentSales($coordinatorOne)->pluck('id')->sort()->values()->all();
        $canonicalTeamIds = collect($canonicalScope->teamIds($supervisor))->sort()->values()->all();
        $canonicalHierarchyIds = collect($canonicalScope->hierarchyIds($coordinatorOne))->sort()->values()->all();

        $this->assertSame($legacyDirectChildren, $canonicalDirectChildren);
        $this->assertSame($legacyCoordinatorChildren, $canonicalCoordinatorChildren);
        $this->assertSame($legacyDescendants, $canonicalDescendants);
        $this->assertSame($legacyCoordinatorSales, $canonicalCoordinatorSales);
        $this->assertSame($legacyTeamIds, $canonicalTeamIds);
        $this->assertSame($legacyHierarchyIds, $canonicalHierarchyIds);
    }

    public function test_sales_move_updates_team_lead_access_and_preserves_role_permissions_and_history(): void
    {
        $branch = $this->branch('MOV');
        $supervisor = $this->user('supervisor', $branch);
        $coordinatorOne = $this->user('sales_coordinator', $branch);
        $coordinatorTwo = $this->user('sales_coordinator', $branch);
        $salesA = $this->user('sales', $branch);
        $salesB = $this->user('sales', $branch);
        $salesC = $this->user('sales', $branch);
        $salesD = $this->user('sales', $branch);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Move Project', 'is_active' => true]);
        foreach ([$salesA, $salesB, $salesC, $salesD] as $sales) {
            $sales->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true]]);
            $sales->assignedProjects()->syncWithoutDetaching([$project->id => ['is_active' => true, 'is_primary' => true]]);
        }
        $coordinatorOne->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true]]);
        $coordinatorTwo->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true]]);

        $graph = app(OrganizationGraphService::class);
        $graph->assign($coordinatorOne, $supervisor);
        $graph->assign($coordinatorTwo, $supervisor);
        $initial = $graph->assign($salesA, $coordinatorOne);
        $graph->assign($salesB, $coordinatorOne);
        $graph->assign($salesC, $coordinatorOne);
        $graph->assign($salesD, $coordinatorTwo);
        $salesCoordinatorAssignments = app(SalesCoordinatorAssignmentService::class);
        $salesCoordinatorAssignments->assign($salesA, $coordinatorOne);
        $salesCoordinatorAssignments->assign($salesB, $coordinatorOne);
        $salesCoordinatorAssignments->assign($salesC, $coordinatorOne);
        $salesCoordinatorAssignments->assign($salesD, $coordinatorTwo);
        $leadA = SalesLead::create(['branch_id' => $branch->id, 'project_id' => $project->id, 'sales_user_id' => $salesA->id, 'lead_date' => today(), 'customer_name' => 'Sales A', 'created_by' => $salesA->id]);
        $leadB = SalesLead::create(['branch_id' => $branch->id, 'project_id' => $project->id, 'sales_user_id' => $salesB->id, 'lead_date' => today(), 'customer_name' => 'Sales B', 'created_by' => $salesB->id]);
        $agendaA = ContentItem::create(['branch_id' => $branch->id, 'sales_project_id' => $project->id, 'item_type' => 'agenda', 'agenda_type' => ContentItem::SALES_AGENDA_TYPE, 'visibility' => 'team', 'title' => 'Agenda Sales A', 'scheduled_date' => today(), 'status' => 'planned', 'owner_user_id' => $salesA->id, 'created_by' => $salesA->id]);
        $agendaB = ContentItem::create(['branch_id' => $branch->id, 'sales_project_id' => $project->id, 'item_type' => 'agenda', 'agenda_type' => ContentItem::SALES_AGENDA_TYPE, 'visibility' => 'team', 'title' => 'Agenda Sales B', 'scheduled_date' => today(), 'status' => 'planned', 'owner_user_id' => $salesB->id, 'created_by' => $salesB->id]);
        $consumerTeamPermissions = Permission::query()->whereIn('slug', ['consumer_progress.view', 'consumer_progress.view_team'])->pluck('id', 'slug');
        $this->assertCount(2, $consumerTeamPermissions);
        $coordinatorOne->role->permissions()->syncWithoutDetaching($consumerTeamPermissions->values()->all());
        $coordinatorTwo->role->permissions()->syncWithoutDetaching($consumerTeamPermissions->values()->all());
        $this->assertDatabaseHas('role_permission', ['role_id' => $coordinatorOne->role_id, 'permission_id' => $consumerTeamPermissions['consumer_progress.view_team']]);
        $coordinatorOne->unsetRelation('role');
        $coordinatorTwo->unsetRelation('role');
        $roleId = $salesA->role_id;
        $permissionSlugs = $salesA->role->permissions()->pluck('slug')->sort()->values()->all();

        $graph->move($this->user('superadmin', $branch), $salesA, $coordinatorTwo, expectedAssignmentId: $initial->id, expectedVersion: 1);
        $salesCoordinatorAssignments->assign($salesA, $coordinatorTwo);

        config(['organization.graph_mode' => 'legacy']);
        app()->forgetScopedInstances();
        $legacyTeams = app(SalesTeamScopeService::class);
        $legacyScope = app(OrganizationScopeService::class);
        $this->assertSame([$salesB->id, $salesC->id], $legacyTeams->currentSales($coordinatorOne)->pluck('id')->sort()->values()->all());
        $this->assertSame([$salesA->id, $salesD->id], $legacyTeams->currentSales($coordinatorTwo)->pluck('id')->sort()->values()->all());
        $this->assertEqualsCanonicalizing([$coordinatorOne->id, $coordinatorTwo->id, $salesA->id, $salesB->id, $salesC->id, $salesD->id], $legacyScope->teamIds($supervisor));

        config(['organization.graph_mode' => 'canonical']);
        app()->forgetScopedInstances();
        $canonicalTeams = app(SalesTeamScopeService::class);
        $canonicalScope = app(OrganizationScopeService::class);
        $this->assertSame([$salesB->id, $salesC->id], $canonicalTeams->currentSales($coordinatorOne)->pluck('id')->sort()->values()->all());
        $this->assertSame([$salesA->id, $salesD->id], $canonicalTeams->currentSales($coordinatorTwo)->pluck('id')->sort()->values()->all());
        $this->assertEqualsCanonicalizing([$coordinatorOne->id, $coordinatorTwo->id, $salesA->id, $salesB->id, $salesC->id, $salesD->id], $canonicalScope->teamIds($supervisor));
        $this->assertTrue(app(SalesLeadPolicy::class)->update($coordinatorOne, $leadB));
        $this->assertFalse(app(SalesLeadPolicy::class)->update($coordinatorOne, $leadA));
        $this->assertTrue(app(SalesLeadPolicy::class)->update($coordinatorTwo, $leadA));
        $agendaScope = app(CoordinatorSalesMonitoringService::class);
        $this->assertTrue($agendaScope->canViewAgenda($coordinatorOne, $agendaB));
        $this->assertFalse($agendaScope->canViewAgenda($coordinatorOne, $agendaA));
        $this->assertTrue($agendaScope->canViewAgenda($coordinatorTwo, $agendaA));
        $this->assertTrue($coordinatorOne->hasPermission('consumer_progress.view_team'));
        $this->assertContains($salesB->id, $canonicalScope->teamIds($coordinatorOne));
        $this->assertEqualsCanonicalizing([$salesB->id, $salesC->id], app(OrganizationScopeService::class)->visibleUserIds($coordinatorOne, 'consumer_progress'));
        $this->assertEqualsCanonicalizing([$salesA->id, $salesD->id], app(OrganizationScopeService::class)->visibleUserIds($coordinatorTwo, 'consumer_progress'));

        $this->assertSame($roleId, $salesA->fresh()->role_id);
        $this->assertSame($permissionSlugs, $salesA->fresh()->role->permissions()->pluck('slug')->sort()->values()->all());
        $this->assertSame(1, OrganizationAssignment::query()->current()->where('user_id', $salesA->id)->count());
        $this->assertSame(4, OrganizationAssignment::query()->where('user_id', $salesA->id)->count());
        $this->assertDatabaseHas('organization_assignments', ['id' => $initial->id, 'is_active' => false]);
        $this->assertDatabaseHas('organization_assignments', [
            'user_id' => $salesA->id,
            'parent_user_id' => $coordinatorOne->id,
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $salesA->id, 'event' => 'organization_assignment_changed']);
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function user(string $role, Branch $branch): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'branch_id' => $branch->id,
            'is_active' => true,
            'account_status' => AccountStatus::Active,
        ]);
    }

    private function legacySalesMapping(User $coordinator, User $sales): SalesCoordinatorSales
    {
        return SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today(),
        ]);
    }
}
