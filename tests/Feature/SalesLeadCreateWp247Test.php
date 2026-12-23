<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadStageHistory;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesLeadCreateWp247Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_wp247_sales_creates_lead_for_the_additional_assigned_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, $projectB, $sales] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-leads.store'), $this->createPayload($branch, $projectB, $sales, '2026-07-20', [
                'customer_name' => 'Lead Proyek Tambahan',
            ]))
            ->assertRedirect();

        $lead = SalesLead::sole();
        $this->assertSame($projectB->id, $lead->project_id);
        $this->assertSame($branch->id, $lead->branch_id);
    }

    public function test_wp247_project_in_another_branch_derives_branch_and_stage_rules_from_the_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , , $sales] = $this->salesContext();
        $branchB = Branch::create(['name' => 'Cabang WP247 B', 'code' => 'WP247B', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branchB->id, 'project_name' => 'Proyek Cabang B', 'is_active' => true]);
        $sales->assignedProjects()->attach($projectB, ['is_primary' => false, 'is_active' => true]);
        $sales->branches()->syncWithoutDetaching([$branchB->id => ['can_view' => true, 'can_edit' => false, 'can_sync' => false]]);
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => ['mode' => 'branches', 'branch_ids' => [$branchB->id]],
            'group' => 'feature_flags',
        ]);

        $this->actingAs($sales)
            ->post(route('sales-leads.store'), $this->createPayload($branch, $projectB, $sales, '2026-07-20', [
                'branch_id' => $branch->id,
                'customer_name' => 'Lead Lintas Cabang',
            ]))
            ->assertRedirect();

        $lead = SalesLead::sole();
        $this->assertSame($projectB->id, $lead->project_id);
        $this->assertSame($branchB->id, $lead->branch_id);
        $this->assertSame('lead_baru', $lead->lead_stage);
        $this->assertSame(
            $branchB->id,
            SalesLeadStageHistory::query()->where('sales_lead_id', $lead->id)->sole()->branch_id,
        );
    }

    public function test_wp247_project_outside_the_assignment_is_rejected_and_not_replaced_with_the_primary_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , , $sales] = $this->salesContext();
        $outsideProject = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Luar Penugasan', 'is_active' => true]);

        $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), $this->createPayload($branch, $outsideProject, $sales, '2026-07-20'))
            ->assertRedirect(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertSessionHasErrors('project_id');

        $this->assertSame(0, SalesLead::query()->count());
    }

    public function test_wp247_inactive_project_is_rejected_instead_of_being_replaced(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        $projectB->update(['is_active' => false]);

        $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), $this->createPayload($branch, $projectB, $sales, '2026-07-20'))
            ->assertRedirect(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertSessionHasErrors('project_id');

        $this->assertSame(0, SalesLead::query()->count());
    }

    public function test_wp247_missing_project_id_still_falls_back_to_the_primary_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, , $sales] = $this->salesContext();
        $payload = $this->createPayload($branch, $projectA, $sales, '2026-07-20');
        unset($payload['project_id']);

        $this->actingAs($sales)->post(route('sales-leads.store'), $payload)->assertRedirect();

        $this->assertSame($projectA->id, SalesLead::sole()->project_id);
    }

    public function test_wp247_without_a_clear_primary_project_the_sales_must_choose(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, $projectB, $sales] = $this->salesContext();
        $sales->assignedProjects()->updateExistingPivot($projectA->id, ['is_primary' => false]);

        $html = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))->assertOk()->getContent();
        $this->assertStringContainsString('Lead ini untuk proyek mana?', $html);
        $this->assertStringContainsString('value="'.$projectA->id.'" required', $html);
        $this->assertStringContainsString('value="'.$projectB->id.'" required', $html);
        $this->assertStringNotContainsString('required checked', $html);
        $this->assertStringNotContainsString('<em>Proyek utama</em>', $html);

        $payload = $this->createPayload($branch, $projectA, $sales, '2026-07-20');
        unset($payload['project_id']);

        $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), $payload)
            ->assertRedirect(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertSessionHasErrors('project_id');

        $this->assertSame(0, SalesLead::query()->count());
    }

    public function test_wp247_two_projects_render_radio_choices_primary_badge_and_targeted_save_button(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [, $projectA, $projectB, $sales] = $this->salesContext();

        $html = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))->assertOk()->getContent();

        $this->assertStringContainsString('Lead ini untuk proyek mana?', $html);
        $this->assertStringContainsString('role="radiogroup"', $html);
        $this->assertStringContainsString('value="'.$projectA->id.'" required checked', $html);
        $this->assertStringNotContainsString('value="'.$projectB->id.'" required checked', $html);
        $this->assertStringContainsString('Proyek utama', $html);
        $this->assertStringContainsString('Simpan ke '.$projectA->project_name, $html);
        $this->assertStringContainsString('x-bind:aria-label="projectName ? `Simpan ke ${projectName}`', $html);
        $this->assertStringContainsString(':selected="option === promo"', $html);
        $this->assertStringContainsString('aria-live="polite">Memuat daftar promo...', $html);
        $this->assertSame(2, substr_count($html, 'name="project_id"'));
    }

    public function test_wp247_single_project_is_shown_as_visible_text_and_keeps_the_plain_save_button(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA] = $this->salesContext();
        $singleProjectSales = $this->user('sales', $branch, 'Sales Satu Proyek');
        $singleProjectSales->assignedProjects()->attach($projectA, ['is_primary' => true, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($singleProjectSales);

        $html = $this->actingAs($singleProjectSales)->get(route('sales-agendas.index', ['tab' => 'leads']))->assertOk()->getContent();

        $this->assertStringNotContainsString('Lead ini untuk proyek mana?', $html);
        $this->assertStringContainsString('sales-lead-project-note', $html);
        $this->assertStringContainsString($projectA->project_name, $html);
        $this->assertStringContainsString('name="project_id" value="'.$projectA->id.'"', $html);
        $this->assertStringContainsString('x-bind:aria-label="projectName ? `Simpan ke ${projectName}`', $html);
        $this->assertStringContainsString('>Simpan</span>', $html);
        $this->assertStringNotContainsString('Simpan ke '.$projectA->project_name.'</span>', $html);
    }

    public function test_wp247_add_another_returns_with_the_project_just_used_selected(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();

        $response = $this->actingAs($sales)->post(route('sales-leads.store'), $this->createPayload($branch, $projectB, $sales, '2026-07-20', [
            'submit_action' => 'add_another',
        ]))->assertRedirect();

        $location = $response->headers->get('Location');
        $this->assertStringContainsString('project_id='.$projectB->id, $location);
        $this->assertStringContainsString('lead_date=2026-07-20', $location);

        $html = $this->actingAs($sales)->get($location)->assertOk()->getContent();
        $this->assertStringContainsString('value="'.$projectB->id.'" required checked', $html);
        $this->assertStringContainsString('Simpan ke '.$projectB->project_name, $html);
    }

    public function test_wp247_failed_validation_keeps_the_last_project_choice(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        $payload = $this->createPayload($branch, $projectB, $sales, '2026-07-20');
        unset($payload['customer_name']);

        $response = $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), $payload)
            ->assertSessionHasErrors('customer_name');

        $html = $this->followRedirects($response)->assertOk()->getContent();
        $this->assertStringContainsString('value="'.$projectB->id.'" required checked', $html);
        $this->assertStringContainsString('Simpan ke '.$projectB->project_name, $html);
    }

    public function test_wp247_lead_date_after_today_is_rejected_for_add_and_update_in_form_and_json(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, , $sales] = $this->salesContext();
        $coordinator = $this->coordinator($branch, $sales);
        $superadmin = $this->user('superadmin', $branch, 'Superadmin WP247');
        $lead = $this->lead($sales, $projectA, '2026-07-20');
        $tomorrow = '2026-07-21';

        $actors = ['sales' => $sales, 'koordinator' => $coordinator, 'superadmin' => $superadmin];
        foreach ($actors as $label => $actor) {
            $this->actingAs($actor)
                ->from(route('sales-agendas.index', ['tab' => 'leads']))
                ->post(route('sales-leads.store'), $this->createPayload($branch, $projectA, $sales, $tomorrow))
                ->assertSessionHasErrors('lead_date');
            $this->assertSame(
                'Tanggal lead tidak boleh lebih dari hari ini.',
                session('errors')->first('lead_date'),
                "Pesan tanggal tambah untuk {$label} tidak sesuai.",
            );

            $this->actingAs($actor)
                ->postJson(route('sales-leads.store'), $this->createPayload($branch, $projectA, $sales, $tomorrow))
                ->assertStatus(422)
                ->assertJsonPath('errors.lead_date.0', 'Tanggal lead tidak boleh lebih dari hari ini.');

            $this->actingAs($actor)
                ->from(route('sales-leads.edit', $lead))
                ->put(route('sales-leads.update', $lead), $this->updatePayload($lead->fresh(), $projectA, $tomorrow))
                ->assertSessionHasErrors('lead_date');

            $this->actingAs($actor)
                ->putJson(route('sales-leads.update', $lead), $this->updatePayload($lead->fresh(), $projectA, $tomorrow))
                ->assertStatus(422)
                ->assertJsonPath('errors.lead_date.0', 'Tanggal lead tidak boleh lebih dari hari ini.');
        }

        $this->assertSame(0, SalesLead::query()->whereDate('lead_date', '>', '2026-07-20')->count());
        $this->assertSame('2026-07-20', $lead->fresh()->lead_date->toDateString());
    }

    public function test_wp247_today_and_past_lead_dates_are_still_accepted(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, , $sales] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-leads.store'), $this->createPayload($branch, $projectA, $sales, '2026-07-20', [
                'customer_name' => 'Lead Hari Ini',
            ]))
            ->assertSessionHasNoErrors();

        $lead = $this->lead($sales, $projectA, '2026-07-20');
        $this->actingAs($sales)
            ->put(route('sales-leads.update', $lead), $this->updatePayload($lead, $projectA, '2026-07-19'))
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-07-19', $lead->fresh()->lead_date->toDateString());
    }

    public function test_wp247_operation_uuid_idempotency_is_unchanged(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        $payload = $this->createPayload($branch, $projectB, $sales, '2026-07-20', [
            'operation_uuid' => (string) Str::uuid(),
        ]);

        $this->actingAs($sales)->post(route('sales-leads.store'), $payload)->assertRedirect();
        $this->actingAs($sales)->post(route('sales-leads.store'), $payload)->assertRedirect();

        $this->assertSame(1, SalesLead::query()->count());
        $this->assertSame($projectB->id, SalesLead::sole()->project_id);
    }

    public function test_wp247_lead_date_pickers_do_not_offer_dates_after_today(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, , $sales] = $this->salesContext();
        $coordinator = $this->coordinator($branch, $sales);
        $superadmin = $this->user('superadmin', $branch, 'Superadmin WP247');
        $lead = $this->lead($sales, $projectA, '2026-07-20');

        $salesHtml = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="lead_date"[^>]*max="2026-07-20"/', $salesHtml);

        $coordinatorHtml = $this->actingAs($coordinator)->get(route('sales-pocketbook.index', ['tab' => 'lead']))->assertOk()->getContent();
        $this->assertStringContainsString('id="coordinator-lead-date"', $coordinatorHtml);
        $this->assertStringContainsString('max="2026-07-20"', $coordinatorHtml);

        $editHtml = $this->actingAs($sales)->get(route('sales-leads.edit', $lead))->assertOk()->getContent();
        $this->assertStringContainsString('id="edit-lead-date"', $editHtml);
        $this->assertStringContainsString('max="2026-07-20"', $editHtml);

        $indexHtml = $this->actingAs($superadmin)->get(route('sales-pocketbook.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="modal-lead-date"', $indexHtml);
        $this->assertStringContainsString('max="2026-07-20"', $indexHtml);
    }

    /**
     * @return array{0: Branch, 1: LeadMaster, 2: LeadMaster, 3: User}
     */
    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Cabang WP247', 'code' => 'WP247', 'is_active' => true]);
        $projectA = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Utama A', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Tambahan B', 'is_active' => true]);
        $sales = $this->user('sales', $branch, 'Sales WP247');
        $sales->assignedProjects()->attach($projectA, ['is_primary' => true, 'is_active' => true]);
        $sales->assignedProjects()->attach($projectB, ['is_primary' => false, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$branch, $projectA, $projectB, $sales];
    }

    private function coordinator(Branch $branch, User $sales): User
    {
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator WP247');
        $coordinator->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false]]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $sales->update(['supervisor_user_id' => $coordinator->id]);

        return $coordinator;
    }

    private function lead(User $sales, LeadMaster $project, string $date): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => 'Lead WP247',
            'phone' => '081234567890',
            'normalized_phone' => '6281234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'created_by' => $sales->id,
            'external_sync_id' => (string) Str::uuid(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function createPayload(Branch $branch, LeadMaster $project, User $sales, string $leadDate, array $attributes = []): array
    {
        return array_merge([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $leadDate,
            'customer_name' => 'Lead WP247',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'operation_uuid' => (string) Str::uuid(),
        ], $attributes);
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(SalesLead $lead, LeadMaster $project, string $leadDate): array
    {
        return [
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $lead->sales_user_id,
            'lead_date' => $leadDate,
            'customer_name' => $lead->customer_name,
            'phone' => $lead->phone,
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ];
    }

    private function user(string $slug, ?Branch $branch = null, ?string $name = null): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'is_superadmin' => $slug === 'superadmin']);

        return User::factory()->create([
            'name' => $name ?? ucfirst($slug),
            'role_id' => $role->id,
            'branch_id' => $branch?->id,
            'password_changed_at' => now(),
        ]);
    }
}
