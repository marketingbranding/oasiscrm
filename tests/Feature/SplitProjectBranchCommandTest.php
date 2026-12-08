<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\User;
use App\Services\ProjectBranchSplitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SplitProjectBranchCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_br04_dry_run_does_not_change_project_or_branch(): void
    {
        [$source, $project] = $this->projectFixture();

        $this->artisan('oasis:split-project-branch', ['--project' => $project, '--name' => 'KC TEGAL', '--code' => 'TGL'])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();

        $this->assertDatabaseHas('lead_master', ['id' => $project, 'branch_id' => $source]);
        $this->assertDatabaseMissing('branches', ['code' => 'TGL']);
    }

    public function test_br04_execute_is_idempotent_and_rollback_restores_branch_ids(): void
    {
        Storage::fake('local');
        [$source, $project] = $this->projectFixture();
        $salesUser = User::factory()->create(['branch_id' => $source]);
        $salesLead = DB::table('sales_leads')->insertGetId([
            'branch_id' => $source, 'project_id' => $project, 'sales_user_id' => $salesUser->id, 'lead_date' => '2026-01-01', 'customer_name' => 'Tegal',
            'phone' => '0812', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sales_lead_stage_histories')->insert(['sales_lead_id' => $salesLead, 'branch_id' => $source, 'from_stage' => 'lead_baru', 'to_stage' => 'dihubungi', 'source' => 'test', 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $service = app(ProjectBranchSplitService::class);
        $result = $service->execute($project, 'KC TEGAL', 'TGL', true);

        $destination = Branch::query()->where('code', 'TGL')->value('id');
        $this->assertDatabaseHas('lead_master', ['id' => $project, 'branch_id' => $destination]);
        $this->assertDatabaseHas('sales_lead_stage_histories', ['sales_lead_id' => $salesLead, 'branch_id' => $destination]);
        $this->assertTrue(Storage::disk('local')->exists($result['path']));

        $second = $service->execute($project, 'KC TEGAL', 'TGL', true);
        $this->assertTrue($second['summary']['already_split']);

        $service->rollback($result['path']);
        $this->assertDatabaseHas('lead_master', ['id' => $project, 'branch_id' => $source]);
        $this->assertDatabaseHas('sales_lead_stage_histories', ['sales_lead_id' => $salesLead, 'branch_id' => $source]);
    }

    public function test_br04_execute_copies_scoped_flag_without_touching_users_or_other_projects(): void
    {
        [$source, $project] = $this->projectFixture();
        $otherProject = DB::table('lead_master')->insertGetId(['branch_id' => $source, 'project_name' => 'Batang Lain', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        AppSetting::query()->create(['key' => 'lead_stages_v3', 'group' => 'feature_flags', 'value' => ['mode' => 'branches', 'branch_ids' => [$source]]]);

        app(ProjectBranchSplitService::class)->execute($project, 'KC TEGAL', 'TGL', true);
        $destination = Branch::query()->where('code', 'TGL')->value('id');

        $this->assertDatabaseHas('lead_master', ['id' => $project, 'branch_id' => $destination]);
        $this->assertDatabaseHas('lead_master', ['id' => $otherProject, 'branch_id' => $source]);
        $this->assertContains($destination, AppSetting::query()->where('key', 'lead_stages_v3')->value('value')['branch_ids']);
        $this->assertDatabaseCount('branch_user', 0);
    }

    /** @return array{0:int,1:int} */
    private function projectFixture(): array
    {
        $source = DB::table('branches')->insertGetId(['name' => 'KC BATANG', 'code' => 'BTG', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $project = DB::table('lead_master')->insertGetId(['branch_id' => $source, 'project_name' => 'Marison Tegal', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return [$source, $project];
    }
}
