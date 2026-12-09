<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\OrganizationAssignment;
use App\Models\Role;
use App\Models\User;
use App\Services\OrganizationBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrganizationRemediationCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_br33_dry_run_does_not_write(): void
    {
        [$sales, $coordinator] = $this->salesMapping();
        $this->fakeBackfill($sales, $coordinator);

        $this->artisan('organization:remediate', ['--reason' => 'Fixture remediation'])
            ->assertExitCode(0)
            ->expectsOutputToContain('mode: dry-run')
            ->expectsOutputToContain('IDs: '.$sales->id);

        $this->assertDatabaseMissing('organization_assignments', [
            'user_id' => $sales->id,
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
        ]);
    }

    public function test_br33_apply_creates_assignment_equivalent_to_legacy(): void
    {
        [$sales, $coordinator] = $this->salesMapping();
        $this->fakeBackfill($sales, $coordinator);

        $this->artisan('organization:remediate', [
            '--apply' => true,
            '--reason' => 'Fixture remediation',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('organization_assignments', [
            'user_id' => $sales->id,
            'parent_user_id' => $coordinator->id,
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'source' => 'wp33b_remediation',
        ]);
    }

    public function test_br33_stale_legacy_state_is_skipped_without_mutation(): void
    {
        [$sales, $coordinator] = $this->salesMapping();
        $this->fakeBackfill($sales, $coordinator);
        DB::table('sales_coordinator_sales')
            ->where('sales_user_id', $sales->id)
            ->update(['coordinator_user_id' => $this->user('sales_coordinator', $sales->branch)->id]);

        $this->artisan('organization:remediate', [
            '--apply' => true,
            '--reason' => 'Fixture remediation',
        ])->assertExitCode(0)->expectsOutputToContain('berubah sejak dry-run');

        $this->assertDatabaseMissing('organization_assignments', [
            'user_id' => $sales->id,
            'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
        ]);
    }

    public function test_br33_superadmin_reporting_mapping_is_skipped(): void
    {
        $branch = $this->branch('RMSA');
        $parent = $this->user('superadmin', $branch);
        $child = $this->user('superadmin', $branch);
        $child->forceFill(['supervisor_user_id' => $parent->id])->saveQuietly();
        $this->fakeBackfillProposal($child, $parent, OrganizationAssignment::REPORTS_TO);

        $this->artisan('organization:remediate', ['--reason' => 'Fixture remediation'])
            ->assertExitCode(0)
            ->expectsOutputToContain('dilewati')
            ->expectsOutputToContain('superadmin-superadmin');

        $this->assertDatabaseMissing('organization_assignments', ['user_id' => $child->id]);
    }

    public function test_br33_unhandled_sales_detail_is_reported_as_skipped(): void
    {
        [$sales, $coordinator] = $this->salesMapping();
        $service = $this->createMock(OrganizationBackfillService::class);
        $service->method('run')->with(true)->willReturn([
            'proposals' => [],
            'details' => [[
                'user_id' => $sales->id,
                'parent_user_id' => $coordinator->id,
                'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
                'reason' => 'Anomali lain.',
            ]],
        ]);
        $this->app->instance(OrganizationBackfillService::class, $service);

        $this->artisan('organization:remediate', ['--reason' => 'Fixture remediation'])
            ->assertExitCode(0)
            ->expectsOutputToContain('detail Anomali lain. / sales_team_member_of tidak ditangani');
    }

    public function test_br33_reporting_inactive_detail_is_reported_as_skipped(): void
    {
        [$sales, $supervisor] = $this->salesMapping();
        $service = $this->createMock(OrganizationBackfillService::class);
        $service->method('run')->with(true)->willReturn([
            'proposals' => [],
            'details' => [[
                'user_id' => $sales->id,
                'parent_user_id' => $supervisor->id,
                'relationship_type' => OrganizationAssignment::REPORTS_TO,
                'reason' => 'Pengguna yang dipindahkan harus aktif.',
            ]],
        ]);
        $this->app->instance(OrganizationBackfillService::class, $service);

        $this->artisan('organization:remediate', ['--reason' => 'Fixture remediation'])
            ->assertExitCode(0)
            ->expectsOutputToContain('detail Pengguna yang dipindahkan harus aktif. / reports_to tidak ditangani');
    }

    public function test_br33_inactive_sales_mapping_requires_close_inactive(): void
    {
        [$sales, $coordinator] = $this->salesMapping(false);
        $this->fakeBackfillDetail($sales, $coordinator);

        $this->artisan('organization:remediate', ['--reason' => 'Fixture remediation'])
            ->assertExitCode(0)
            ->expectsOutputToContain('close-inactive');
        $this->assertDatabaseHas('sales_coordinator_sales', [
            'sales_user_id' => $sales->id,
            'is_active' => true,
        ]);

        $this->artisan('organization:remediate', [
            '--apply' => true,
            '--close-inactive' => true,
            '--reason' => 'Fixture remediation',
        ])->assertExitCode(0);
        $this->assertDatabaseHas('sales_coordinator_sales', [
            'sales_user_id' => $sales->id,
            'is_active' => false,
            'ended_at' => today()->startOfDay()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $sales->id,
            'event' => 'organization_sales_team_assignment_closed',
        ]);
    }

    public function test_br33_apply_is_idempotent(): void
    {
        [$sales, $coordinator] = $this->salesMapping();
        $this->fakeBackfill($sales, $coordinator);

        $arguments = ['--apply' => true, '--reason' => 'Fixture remediation'];
        $this->artisan('organization:remediate', $arguments)->assertExitCode(0);
        $this->artisan('organization:remediate', $arguments)->assertExitCode(0);

        $this->assertSame(1, OrganizationAssignment::query()
            ->where('user_id', $sales->id)
            ->where('relationship_type', OrganizationAssignment::SALES_TEAM_MEMBER_OF)
            ->currentSalesTeam()
            ->count());
    }

    private function fakeBackfill(User $user, User $parent): void
    {
        $this->fakeBackfillProposal($user, $parent, OrganizationAssignment::SALES_TEAM_MEMBER_OF);
    }

    private function fakeBackfillProposal(User $user, User $parent, string $relationshipType): void
    {
        $service = $this->createMock(OrganizationBackfillService::class);
        $service->method('run')->with(true)->willReturn([
            'proposals' => [[
                'user_id' => $user->id,
                'parent_user_id' => $parent->id,
                'relationship_type' => $relationshipType,
                'classification' => 'MISSING_GRAPH_ASSIGNMENT',
                'confidence' => 'HIGH',
                'role' => $user->role->slug,
                'parent_role' => $parent->role->slug,
                'legacy_relationship_active' => true,
                'canonical_assignment_active' => false,
                'canonical_graph_parent_user_id' => null,
            ]],
            'details' => [],
        ]);
        $this->app->instance(OrganizationBackfillService::class, $service);
    }

    private function fakeBackfillDetail(User $user, User $parent): void
    {
        $service = $this->createMock(OrganizationBackfillService::class);
        $service->method('run')->with(true)->willReturn([
            'proposals' => [],
            'details' => [[
                'user_id' => $user->id,
                'parent_user_id' => $parent->id,
                'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
                'reason' => 'Pengguna yang dipindahkan harus aktif.',
                'role' => 'sales',
                'parent_role' => 'sales_coordinator',
                'legacy_relationship_active' => true,
            ]],
        ]);
        $this->app->instance(OrganizationBackfillService::class, $service);
    }

    /** @return array{0:User, 1:User} */
    private function salesMapping(bool $active = true): array
    {
        $branch = $this->branch('RMD'.($active ? 'A' : 'I'));
        $coordinator = $this->user('sales_coordinator', $branch);
        $sales = $this->user('sales', $branch);
        if (! $active) {
            $sales->forceFill(['is_active' => false])->saveQuietly();
        }
        DB::table('sales_coordinator_sales')->insert([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
            'is_active' => true,
            'started_at' => today()->toDateString(),
            'ended_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$sales->fresh(['role']), $coordinator->fresh(['role'])];
    }

    private function branch(string $code): Branch
    {
        return Branch::query()->create(['name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function user(string $roleSlug, Branch $branch): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $roleSlug)->firstOrFail()->id,
            'branch_id' => $branch->id,
        ]);
    }
}
