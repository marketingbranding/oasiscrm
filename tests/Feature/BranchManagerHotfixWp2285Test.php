<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchManagerHotfixWp2285Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private LeadMaster $project;

    private LeadMaster $secondProject;

    private User $branchManager;

    private User $sales;

    private User $secondSales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->secondProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Kedua', 'is_active' => true]);

        $this->branchManager = $this->user('branch_manager', 'Branch Manager Solo', $this->branch);
        $supervisor = $this->user('supervisor', 'SPV Solo', $this->branch, $this->branchManager);
        $coordinator = $this->user('sales_coordinator', 'Koordinator Solo', $this->branch, $supervisor);
        $this->sales = $this->salesUser('Sales Solo', $coordinator, $this->project);
        $this->secondSales = $this->salesUser('Sales Kedua', $coordinator, $this->secondProject);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp2285_panel_request_returns_partial_in_today_and_report_tabs(): void
    {
        foreach (['today', 'report'] as $tab) {
            $this->actingAs($this->branchManager)
                ->get(route('sales-pocketbook.index', ['tab' => $tab, 'detail_sales_id' => $this->sales->id]), ['X-Spv-Panel' => '1'])
                ->assertOk()
                ->assertDontSee('Buku Saku Cabang')
                ->assertSee('Sales Solo');
        }
    }

    public function test_wp2285_panel_links_carry_bm_tab_and_project_parameters(): void
    {
        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', [
                'tab' => 'report',
                'project_id' => $this->project->id,
                'detail_sales_id' => $this->sales->id,
                'detail_tab' => 'lead',
            ]), ['X-Spv-Panel' => '1'])
            ->assertOk();

        $response->assertSee('tab=report', false);
        $response->assertSee('project_id='.$this->project->id, false);
    }

    public function test_wp2285_performance_cells_link_to_report_panel_filtered_by_stage(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'report']))
            ->assertOk()
            ->assertSee('tab=report', false)
            ->assertSee('detail_sales_id='.$this->sales->id, false)
            ->assertSee('detail_tab=ringkasan', false)
            ->assertSee('detail_tab=lead', false)
            ->assertSee('lead_stage=utj', false)
            ->assertSee('lead_stage=tanpa_kabar', false);
    }

    public function test_wp2285_legacy_view_parameter_maps_to_bm_tabs(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['view' => 'kinerja']))
            ->assertOk()
            ->assertViewHas('tab', 'report')
            ->assertSee('Total tim');

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['view' => 'harian']))
            ->assertOk()
            ->assertViewHas('tab', 'today');
    }

    public function test_wp2285_map_vertical_line_only_with_at_least_two_projects(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'summary']))
            ->assertOk()
            ->assertSee('bm-tangkai-vertical', false);

        $this->secondProject->forceFill(['is_active' => false])->saveQuietly();

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'summary']))
            ->assertOk()
            ->assertDontSee('bm-tangkai-vertical', false);
    }

    public function test_wp2286_single_project_note_sits_outside_the_centered_project_column(): void
    {
        $this->secondSales->assignedProjects()->detach($this->secondProject);

        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'summary']))
            ->assertOk()
            ->assertSee('bm-map is-single', false)
            ->assertSee('Proyek tanpa sales aktif: Proyek Kedua');

        $html = $response->getContent();
        $columnStart = strpos($html, 'bm-project-column');
        $sectionEnd = strpos($html, '</section>', $columnStart);
        $this->assertNotFalse($columnStart);
        $this->assertNotFalse($sectionEnd);
        $this->assertStringNotContainsString('Proyek tanpa sales aktif:', substr($html, $columnStart, $sectionEnd - $columnStart));
    }

    private function user(string $role, string $name, Branch $branch, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role_id' => Role::where('slug', $role)->firstOrFail()->id,
            'branch_id' => $branch->id,
            'supervisor_user_id' => $supervisor?->id,
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => false, 'can_sync' => false]]);

        return $user;
    }

    private function salesUser(string $name, User $coordinator, LeadMaster $project): User
    {
        $sales = $this->user('sales', $name, $this->branch);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);

        return $sales;
    }
}
