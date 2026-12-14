<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\ProjectSpreadsheet;
use App\Models\Role;
use App\Models\User;
use App\Services\ProjectSpreadsheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectSpreadsheetWp30aTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp30a_url_is_accepted_and_only_the_id_is_stored(): void
    {
        $project = $this->project($this->branch());
        $actor = $this->user('superadmin');

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'https://docs.google.com/spreadsheets/d/1AbC_def-123XYZ/edit?usp=sharing#gid=0',
        ])->assertRedirect(route('projects.edit', $project));

        $this->assertDatabaseHas('project_spreadsheets', [
            'lead_master_id' => $project->id,
            'spreadsheet_id' => '1AbC_def-123XYZ',
            'is_active' => true,
        ]);
        $this->assertSame(
            '1AbC_def-123XYZ',
            app(ProjectSpreadsheetService::class)->extractSpreadsheetId('1AbC_def-123XYZ')
        );
        $this->assertGreaterThanOrEqual(1, ActivityLog::query()
            ->where('subject_type', ProjectSpreadsheet::class)
            ->where('subject_id', ProjectSpreadsheet::query()->value('id'))
            ->count());
    }

    public function test_wp30a_clearing_the_field_removes_the_mapping_and_invalid_input_is_rejected(): void
    {
        $project = $this->project($this->branch());
        $actor = $this->user('superadmin');
        ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILE1']);

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'bukan url spreadsheet',
        ])->assertSessionHasErrors('spreadsheet_input');
        $this->assertDatabaseHas('project_spreadsheets', ['spreadsheet_id' => 'FILE1']);

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => '',
        ])->assertRedirect(route('projects.edit', $project));
        $this->assertDatabaseCount('project_spreadsheets', 0);
    }

    public function test_wp30a_non_superadmin_cannot_set_project_spreadsheet(): void
    {
        $project = $this->project($this->branch());

        $this->actingAs($this->user('sales'))->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'FILE1',
        ])->assertForbidden();

        $this->assertDatabaseCount('project_spreadsheets', 0);
    }

    public function test_wp30a_project_edit_page_shows_spreadsheet_field(): void
    {
        $project = $this->project($this->branch());

        $this->actingAs($this->user('superadmin'))
            ->get(route('projects.edit', $project))
            ->assertOk()
            ->assertSee('ID spreadsheet proyek')
            ->assertSee('name="spreadsheet_input"', false);
    }

    private function branch(): Branch
    {
        return Branch::query()->create([
            'name' => 'Solo',
            'code' => 'SLO30',
            'sheet_id' => 'BRANCH-OLD-FILE',
            'is_active' => true,
        ]);
    }

    private function project(Branch $branch): LeadMaster
    {
        return LeadMaster::query()->create([
            'branch_id' => $branch->id,
            'project_name' => 'Proyek Tiga Puluh',
            'is_active' => true,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'password_changed_at' => now(),
            'account_status' => 'active',
        ]);
    }
}
