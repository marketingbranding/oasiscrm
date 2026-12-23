<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\ProjectPromo;
use App\Models\ProjectSpreadsheet;
use App\Models\Promo;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\PromoOptionService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeadPromoOptionsWp250Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_connected_project_lists_only_its_own_promos(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $projectA = $this->connectedProject($branch, 'Proyek A');
        $projectB = $this->connectedProject($branch, 'Proyek B');
        $projectC = $this->project($branch, 'Proyek C');
        $this->promo($projectA, 'Promo A', 1);
        $this->promo($projectB, 'Promo B', 1);
        $this->branchPromo($branch, 'Promo Cabang');
        $sales = $this->sales($branch, [$projectA, $projectB, $projectC]);

        $this->actingAs($sales)->getJson($this->endpoint($projectA))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo A']);
        $this->actingAs($sales)->getJson($this->endpoint($projectB))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo B']);
        $this->actingAs($sales)->getJson($this->endpoint($projectC))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Cabang']);
    }

    public function test_connected_project_without_applicable_promo_does_not_fall_back_to_branch(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $projectA = $this->connectedProject($branch, 'Proyek A');
        $projectB = $this->connectedProject($branch, 'Proyek B');
        $this->promo($projectA, 'Promo Kedaluwarsa', 1, '2026-01-01', '2026-06-30');
        $this->branchPromo($branch, 'Promo Cabang');
        $sales = $this->sales($branch, [$projectB]);

        $this->actingAs($sales)->getJson($this->endpoint($projectB))->assertOk()
            ->assertJsonPath('options', ['No Promo']);

        $older = $this->actingAs($sales)->getJson($this->endpoint($projectA, '2026-03-01'));
        $older->assertForbidden();

        $sales->assignedProjects()->attach($projectA->id, ['is_active' => true]);
        $this->actingAs($sales)->getJson($this->endpoint($projectA, '2026-03-01'))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Kedaluwarsa']);
    }

    public function test_past_lead_date_uses_promos_valid_on_that_date_and_details_are_returned(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->connectedProject($branch, 'Proyek A');
        $this->promo($project, 'Promo Maret', 1, '2026-03-01', '2026-03-31', 'Keterangan Maret');
        $this->promo($project, 'Promo Tanpa Batas', 2);
        $sales = $this->sales($branch, [$project]);

        $response = $this->actingAs($sales)->getJson($this->endpoint($project, '2026-03-15'))->assertOk();

        $response->assertJsonPath('options', ['No Promo', 'Promo Maret', 'Promo Tanpa Batas']);
        $response->assertJsonPath('details.Promo Maret.description', 'Keterangan Maret');
        $response->assertJsonPath('details.Promo Maret.end_date', '2026-03-31');
        $response->assertJsonPath('details.Promo Tanpa Batas.end_date', null);
    }

    public function test_create_rejects_other_project_and_expired_promos(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $projectA = $this->connectedProject($branch, 'Proyek A');
        $projectB = $this->connectedProject($branch, 'Proyek B');
        $this->promo($projectA, 'Promo A', 1);
        $this->promo($projectB, 'Promo B', 1, '2026-01-01', '2026-06-30');
        $sales = $this->sales($branch, [$projectA]);

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->createPayload($projectB, $sales, 'Promo B'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('project_id');

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->createPayload($projectA, $sales, 'Promo B'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promo_name');

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->createPayload($projectA, $sales, 'Promo A'))
            ->assertRedirect();
        $this->assertSame('Promo A', SalesLead::query()->sole()->id_promo);
    }

    public function test_blank_promo_is_saved_as_no_promo(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->connectedProject($branch, 'Proyek A');
        $this->promo($project, 'Promo A', 1);
        $sales = $this->sales($branch, [$project]);

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->createPayload($project, $sales, 'No Promo'))
            ->assertRedirect();
        $this->assertNull(SalesLead::query()->sole()->id_promo);

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->createPayload($project, $sales, ''))
            ->assertRedirect();
        $this->assertSame(2, SalesLead::query()->count());
    }

    public function test_stored_promo_survives_name_change_but_project_change_rejects_it(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $projectA = $this->connectedProject($branch, 'Proyek A');
        $projectB = $this->connectedProject($branch, 'Proyek B');
        $this->promo($projectA, 'Promo Lama', 1, '2026-01-01', '2026-03-31');
        $this->promo($projectB, 'Promo Baru', 1);
        $sales = $this->sales($branch, [$projectA, $projectB]);
        $lead = $this->lead($sales, $projectA, '2026-02-10', 'Promo Lama');

        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $this->updatePayload($lead, $projectA, 'Nama Baru', 'Promo Lama'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('Promo Lama', $lead->fresh()->id_promo);

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->updatePayload($lead->fresh(), $projectB, 'Pindah Proyek', 'Promo Lama'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promo_name');
        $this->assertSame((int) $projectA->id, (int) $lead->fresh()->project_id);
        $this->assertSame('Promo Lama', $lead->fresh()->id_promo);
    }

    public function test_stored_promo_preserves_original_case_and_spacing_when_project_promo_is_canonicalized(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->connectedProject($branch, 'Proyek A');
        $this->promo($project, 'Promo Lama', 1, null, null, 'Keterangan Lama');
        $sales = $this->sales($branch, [$project]);
        $lead = $this->lead($sales, $project, '2026-12-20', ' promo  lama ');
        $this->assertSame(' promo  lama ', $lead->id_promo);

        $this->actingAs($sales)->getJson($this->endpoint($project, '2026-12-20', $lead))
            ->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Lama', ' promo  lama '])
            ->assertJsonPath('details. promo  lama .description', 'Keterangan Lama');

        $this->assertTrue(app(PromoOptionService::class)->acceptsProject($project, '2026-12-20', ' promo  lama ', $lead));

        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $this->updatePayload($lead, $project, 'Nama Baru', ' promo  lama '))
            ->assertRedirect();
        $this->assertSame(' promo  lama ', $lead->fresh()->id_promo);
    }

    public function test_endpoint_with_lead_from_another_project_returns_new_project_options(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $projectA = $this->connectedProject($branch, 'Proyek A');
        $projectB = $this->connectedProject($branch, 'Proyek B');
        $this->promo($projectA, 'Promo Lama', 1, '2026-01-01', '2026-03-31');
        $this->promo($projectB, 'Promo Baru', 1);
        $sales = $this->sales($branch, [$projectA, $projectB]);
        $lead = $this->lead($sales, $projectA, '2026-02-10', 'Promo Lama');

        $this->actingAs($sales)->getJson($this->endpoint($projectB, '2026-02-10', $lead))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Baru']);
    }

    public function test_endpoint_respects_sales_assignment_and_coordinator_team_scope(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->connectedProject($branch, 'Proyek A');
        $otherProject = $this->connectedProject($branch, 'Proyek Lain');
        $this->promo($project, 'Promo A', 1);
        $sales = $this->sales($branch, [$project]);
        $outsider = $this->sales($branch, [$otherProject]);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator Luar');

        $this->actingAs($outsider)->getJson($this->endpoint($project))->assertForbidden();
        $this->actingAs($coordinator)->getJson($this->endpoint($project))->assertForbidden();

        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $this->actingAs($coordinator)->getJson($this->endpoint($project))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo A']);
    }

    public function test_sales_cannot_request_lead_id_owned_by_another_sales(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->connectedProject($branch, 'Proyek A');
        $this->promo($project, 'Promo A', 1);
        $owner = $this->sales($branch, [$project]);
        $other = $this->sales($branch, [$project]);
        $lead = $this->lead($owner, $project, '2026-12-20', 'Promo A');

        $this->actingAs($other)->getJson($this->endpoint($project, '2026-12-20', $lead))->assertForbidden();
    }

    public function test_branch_promos_still_use_lead_date_and_include_no_promo_first(): void
    {
        Carbon::setTestNow('2026-12-23 09:00:00');
        $branch = $this->branch();
        $project = $this->project($branch, 'Proyek Tanpa Spreadsheet');
        $this->branchPromo($branch, 'Promo Berlaku');
        $this->branchPromo($branch, 'Promo Kedaluwarsa', '2026-01-01', '2026-06-30');
        $sales = $this->sales($branch, [$project]);

        $this->actingAs($sales)->getJson($this->endpoint($project))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Berlaku']);
        $this->actingAs($sales)->getJson($this->endpoint($project, '2026-03-01'))->assertOk()
            ->assertJsonPath('options', ['No Promo', 'Promo Berlaku', 'Promo Kedaluwarsa']);
    }

    private function endpoint(LeadMaster $project, string $date = '2026-12-23', ?SalesLead $lead = null): string
    {
        return route('sales-leads.promo-options', array_filter([
            'project' => $project->id,
            'date' => $date,
            'lead_id' => $lead?->id,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(LeadMaster $project, User $sales, string $promo): array
    {
        return [
            'operation_uuid' => (string) Str::uuid(),
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-12-20',
            'customer_name' => 'Konsumen Promo',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'promo_name' => $promo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(SalesLead $lead, LeadMaster $project, string $name, string $promo): array
    {
        return [
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $lead->sales_user_id,
            'lead_date' => $lead->lead_date->toDateString(),
            'customer_name' => $name,
            'phone' => $lead->phone,
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'promo_name' => $promo,
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ];
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Cabang WP250', 'code' => 'WP250', 'is_active' => true]);
    }

    private function project(Branch $branch, string $name): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }

    private function connectedProject(Branch $branch, string $name): LeadMaster
    {
        $project = $this->project($branch, $name);
        ProjectSpreadsheet::create([
            'lead_master_id' => $project->id,
            'spreadsheet_id' => 'SHEET-'.strtoupper(Str::slug($name)),
            'is_active' => true,
            'promo_synced_at' => now(),
        ]);

        return $project;
    }

    private function promo(LeadMaster $project, string $name, int $row, ?string $start = null, ?string $end = null, ?string $description = null): ProjectPromo
    {
        return ProjectPromo::create([
            'lead_master_id' => $project->id,
            'code' => 'A-'.$row,
            'name' => $name,
            'name_normalized' => mb_strtolower(trim($name)),
            'start_date' => $start,
            'end_date' => $end,
            'description' => $description,
            'row_number' => $row,
        ]);
    }

    private function branchPromo(Branch $branch, string $name, ?string $start = null, ?string $end = null): Promo
    {
        return Promo::create([
            'branch_id' => $branch->id,
            'code' => 'B-'.md5($name),
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<int, LeadMaster>  $projects
     */
    private function sales(Branch $branch, array $projects): User
    {
        $sales = $this->user('sales', $branch, 'Sales '.$branch->code);
        foreach ($projects as $project) {
            $sales->assignedProjects()->attach($project->id, ['is_primary' => false, 'is_active' => true]);
        }
        $sales->branches()->syncWithoutDetaching([$branch->id => ['membership_role' => 'primary', 'can_view' => true, 'can_edit' => true]]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return $sales;
    }

    private function user(string $slug, Branch $branch, string $name): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'is_superadmin' => false]);

        $user = User::factory()->create([
            'name' => $name,
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$branch->id => ['membership_role' => 'primary', 'can_view' => true, 'can_edit' => true]]);

        return $user;
    }

    private function lead(User $sales, LeadMaster $project, string $date, ?string $promo): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => 'Nama Lama',
            'phone' => '081234567890',
            'normalized_phone' => '6281234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'id_promo' => $promo,
            'created_by' => $sales->id,
            'external_sync_id' => (string) Str::uuid(),
        ]);
    }
}
