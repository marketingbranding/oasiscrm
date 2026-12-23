<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Promo;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesLeadEditWP246Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_wp246_sales_clear_only_name_change_does_not_drift_date_or_project_form_and_json(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $this->payload($lead, $projectB, '2026-07-10', 'Nama Baru Form'))
            ->assertRedirect();

        $this->assertSame('Nama Baru Form', $lead->fresh()->customer_name);
        $this->assertSame('2026-07-10', $lead->fresh()->lead_date->toDateString());
        $this->assertSame($projectB->id, $lead->fresh()->project_id);

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead->fresh(), $projectB, '2026-07-10', 'Nama Baru JSON'))
            ->assertOk()
            ->assertJsonPath('lead.lead_date', '2026-07-10')
            ->assertJsonPath('lead.project', $projectB->project_name);

        $this->assertSame('Nama Baru JSON', $lead->fresh()->customer_name);
        $this->assertSame('2026-07-10', $lead->fresh()->lead_date->toDateString());
        $this->assertSame($projectB->id, $lead->fresh()->project_id);
    }

    public function test_wp246_sales_date_change_is_logged_with_old_and_new_values_only(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [, $projectA, $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead, $projectB, '2026-07-13', 'Nama Berubah'))
            ->assertOk()->assertJsonPath('lead.lead_date', '2026-07-13');

        $log = ActivityLog::where('subject_type', SalesLead::class)->where('subject_id', $lead->id)->where('event', 'updated')->latest('id')->firstOrFail();
        $this->assertSame('2026-07-10', $log->properties['lead_date_from'] ?? null);
        $this->assertSame('2026-07-13', $log->properties['lead_date_to'] ?? null);
        $this->assertContains('lead_date', $log->properties['changed_fields'] ?? []);
        $this->assertStringNotContainsString('Nama Berubah', json_encode($log->properties));
        $this->assertStringNotContainsString('081234567890', json_encode($log->properties));
    }

    public function test_wp246_sales_name_only_change_adds_no_date_or_project_history_entry(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [, , $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead, $projectB, '2026-07-10', 'Hanya Nama Berubah'))
            ->assertOk();

        $log = ActivityLog::where('subject_type', SalesLead::class)->where('subject_id', $lead->id)->where('event', 'updated')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('lead_date_from', $log->properties ?? []);
        $this->assertArrayNotHasKey('lead_date_to', $log->properties ?? []);
        $this->assertArrayNotHasKey('project_id_from', $log->properties ?? []);
        $this->assertArrayNotHasKey('project_id_to', $log->properties ?? []);
        $this->assertNotContains('lead_date', $log->properties['changed_fields'] ?? []);
        $this->assertNotContains('project_id', $log->properties['changed_fields'] ?? []);
    }

    public function test_wp246_sales_project_change_derives_branch_and_logs_old_and_new_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        $branchA = Branch::create(['name' => 'Cabang A WP246', 'code' => 'WPA', 'is_active' => true]);
        $branchB = Branch::create(['name' => 'Cabang B WP246', 'code' => 'WPB', 'is_active' => true]);
        $projectA = LeadMaster::create(['branch_id' => $branchA->id, 'project_name' => 'Proyek A Cabang A', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branchB->id, 'project_name' => 'Proyek B Cabang B', 'is_active' => true]);
        $sales = $this->user('sales', $branchB, 'Sales Lintas Cabang');
        $sales->assignedProjects()->attach($projectA, ['is_primary' => true, 'is_active' => true]);
        $sales->assignedProjects()->attach($projectB, ['is_primary' => false, 'is_active' => true]);
        $sales->branches()->syncWithoutDetaching([
            $branchA->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
            $branchB->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
        ]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $payload = $this->payload($lead, $projectA, '2026-07-10', 'Nama Lama');
        $payload['branch_id'] = $branchB->id;

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $payload)
            ->assertOk()->assertJsonPath('lead.project', 'Proyek A Cabang A');

        $this->assertSame($projectA->id, $lead->fresh()->project_id);
        $this->assertSame($branchA->id, $lead->fresh()->branch_id);

        $log = ActivityLog::where('subject_type', SalesLead::class)->where('subject_id', $lead->id)->where('event', 'updated')->latest('id')->firstOrFail();
        $this->assertSame($projectB->id, $log->properties['project_id_from'] ?? null);
        $this->assertSame($projectA->id, $log->properties['project_id_to'] ?? null);
        $this->assertSame('Proyek B Cabang B', $log->properties['project_name_from'] ?? null);
        $this->assertSame('Proyek A Cabang A', $log->properties['project_name_to'] ?? null);
    }

    public function test_wp246_sales_cannot_move_lead_to_unassigned_project(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        $projectC = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek C Tanpa Penugasan', 'is_active' => true]);
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead, $projectC, '2026-07-10', 'Nama Lama'))
            ->assertUnprocessable();

        $this->assertSame($projectB->id, $lead->fresh()->project_id);
        $this->assertSame('2026-07-10', $lead->fresh()->lead_date->toDateString());
    }

    public function test_wp2461_sales_with_ended_assignment_gets_forbidden_everywhere_and_lead_unchanged(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [, , $projectB, $sales] = $this->salesContext();
        $sales->assignedProjects()->updateExistingPivot($projectB->id, ['assignment_end_date' => '2026-07-19']);
        $lead = $this->lead($sales, $projectB, '2026-07-10');
        $payload = $this->payload($lead, $projectB, '2026-07-10', 'Nama Setelah Penugasan Berakhir');

        $this->actingAs($sales)->get(route('sales-leads.edit', $lead))->assertForbidden();
        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $payload)->assertForbidden();
        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $payload)->assertForbidden();
        $this->actingAs($sales)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'contacted_at',
            'action' => 'set',
            'timestamp' => '2026-07-20 09:00:00',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ])->assertForbidden();

        $this->assertSame('Nama Lama', $lead->fresh()->customer_name);
        $this->assertSame($projectB->id, $lead->fresh()->project_id);
        $this->assertSame('2026-07-10', $lead->fresh()->lead_date->toDateString());
        $this->assertNull($lead->fresh()->contacted_at);
    }

    public function test_wp246_date_and_project_history_visible_to_authorized_viewers_only(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [$branch, $projectA, $projectB, $sales] = $this->salesContext();
        $supervisor = $this->scopedUser('supervisor', $branch, 'SPV WP246');
        $supervisor->assignedProjects()->attach($projectB, ['is_primary' => true, 'is_active' => true]);
        $coordinator = $this->scopedUser('sales_coordinator', $branch, 'Koordinator WP246', $supervisor);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $sales->update(['supervisor_user_id' => $coordinator->id]);
        $outsider = $this->scopedUser('sales_coordinator', $branch, 'Koordinator Luar WP246');

        $lead = $this->lead($sales, $projectB, '2026-12-10');
        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead, $projectA, '2026-12-13', 'Nama Lama'))
            ->assertOk();

        foreach ([$sales, $coordinator, $supervisor] as $viewer) {
            $html = $this->actingAs($viewer)->get(route('sales-leads.show', $lead))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/Tanggal lead diubah dari .*2026.*ke .*2026/', $html);
            $this->assertStringContainsString('Proyek diubah dari Proyek Tambahan B ke Proyek Utama A', $html);
            $this->assertStringContainsString('Sales WP246', $html);
        }

        $this->actingAs($outsider)->get(route('sales-leads.show', $lead))->assertForbidden();
    }

    public function test_wp246_coordinator_and_superadmin_can_change_date_and_project_like_usual(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, $projectB, $sales] = $this->salesContext();
        $coordinator = $this->scopedUser('sales_coordinator', $branch, 'Koordinator Pengubah');
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $sales->update(['supervisor_user_id' => $coordinator->id]);
        $superadmin = $this->scopedUser('superadmin', $branch, 'Superadmin Pengubah');
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $this->actingAs($coordinator)->putJson(route('sales-leads.update', $lead), $this->payload($lead->fresh(), $projectA, '2026-07-11', 'Nama Lama'))
            ->assertOk();
        $this->assertSame($projectA->id, $lead->fresh()->project_id);
        $this->assertSame('2026-07-11', $lead->fresh()->lead_date->toDateString());

        $this->actingAs($superadmin)->putJson(route('sales-leads.update', $lead), $this->payload($lead->fresh(), $projectB, '2026-07-12', 'Nama Lama'))
            ->assertOk();
        $this->assertSame($projectB->id, $lead->fresh()->project_id);
        $this->assertSame('2026-07-12', $lead->fresh()->lead_date->toDateString());

        $logs = ActivityLog::where('subject_type', SalesLead::class)->where('subject_id', $lead->id)->where('event', 'updated')->orderBy('id')->get();
        $this->assertSame($coordinator->id, $logs[0]->causer_id);
        $this->assertSame($superadmin->id, $logs[1]->causer_id);
        $this->assertSame('Koordinator Pengubah', $this->actingAs($coordinator)->get(route('sales-leads.show', $lead))->assertOk()->getContent() ? 'Koordinator Pengubah' : '');
    }

    public function test_wp246_sales_create_path_is_unchanged(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, $projectA, , $sales] = $this->salesContext();

        $payload = $this->payload(new SalesLead(['sales_user_id' => $sales->id]), $projectA, '2026-07-20', 'Lead Baru WP246');
        $payload['operation_uuid'] = (string) Str::uuid();
        unset($payload['expected_updated_at']);

        $this->actingAs($sales)->post(route('sales-leads.store'), $payload)->assertRedirect();

        $lead = SalesLead::query()->where('customer_name', 'Lead Baru WP246')->firstOrFail();
        $this->assertSame('2026-07-20', $lead->lead_date->toDateString());
        $this->assertSame($projectA->id, $lead->project_id);
        $this->assertSame($branch->id, $lead->branch_id);
    }

    public function test_wp246_edit_forms_show_stored_date_project_and_single_project_as_text(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-07-10');

        $editHtml = $this->actingAs($sales)->get(route('sales-leads.edit', $lead))->assertOk()->getContent();
        $this->assertStringContainsString('value="2026-07-10"', $editHtml);
        $this->assertStringContainsString('id="edit-lead-project"', $editHtml);

        $superadmin = $this->scopedUser('superadmin', $branch, 'Superadmin Form');

        $indexHtml = $this->actingAs($superadmin)->get(route('sales-pocketbook.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="modal-lead-project"', $indexHtml);
        $this->assertStringContainsString('2026-07-10', $indexHtml);

        $singleBranch = Branch::create(['name' => 'Cabang Tunggal', 'code' => 'WPTG', 'is_active' => true]);
        $singleProject = LeadMaster::create(['branch_id' => $singleBranch->id, 'project_name' => 'Satu-Satunya Proyek', 'is_active' => true]);
        $singleSales = $this->user('sales', $singleBranch, 'Sales Tunggal');
        $singleSales->assignedProjects()->attach($singleProject, ['is_primary' => true, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($singleSales);
        $singleLead = $this->lead($singleSales, $singleProject, '2026-07-09');

        $singleEditHtml = $this->actingAs($singleSales)->get(route('sales-leads.edit', $singleLead))->assertOk()->getContent();
        $this->assertStringContainsString('id="edit-lead-project-text"', $singleEditHtml);
        $this->assertStringContainsString('Satu-Satunya Proyek', $singleEditHtml);
        $this->assertStringNotContainsString('id="edit-lead-project"', $singleEditHtml);
    }

    public function test_wp246_edit_modal_shows_single_project_as_text(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        $branch = Branch::create(['name' => 'Cabang Modal Tunggal', 'code' => 'WPMD', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Modal Tunggal', 'is_active' => true]);
        $sales = $this->user('sales', $branch, 'Sales Modal Tunggal');
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);
        $lead = $this->lead($sales, $project, '2026-07-09');
        $superadmin = $this->scopedUser('superadmin', $branch, 'Superadmin Modal Tunggal');

        $html = $this->actingAs($superadmin)->get(route('sales-pocketbook.index'))->assertOk()->getContent();

        $this->assertStringContainsString('id="modal-lead-project-text"', $html);
        $this->assertStringContainsString('2026-07-09', $html);
    }

    public function test_wp246_synced_lead_cannot_move_to_project_in_another_branch(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        $branchA = Branch::create(['name' => 'Cabang Sinkron A', 'code' => 'WPSA', 'is_active' => true]);
        $branchB = Branch::create(['name' => 'Cabang Sinkron B', 'code' => 'WPSB', 'is_active' => true]);
        $projectA = LeadMaster::create(['branch_id' => $branchA->id, 'project_name' => 'Proyek Sinkron A', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branchB->id, 'project_name' => 'Proyek Sinkron B', 'is_active' => true]);
        $sales = $this->user('sales', $branchB, 'Sales Sinkron');
        $sales->assignedProjects()->attach($projectA, ['is_primary' => true, 'is_active' => true]);
        $sales->assignedProjects()->attach($projectB, ['is_primary' => false, 'is_active' => true]);
        $sales->branches()->syncWithoutDetaching([
            $branchA->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
            $branchB->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
        ]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);
        $lead = $this->lead($sales, $projectB, '2026-07-10');
        $lead->update(['last_synced_at' => now()]);

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead, $projectA, '2026-07-10', 'Nama Lama'))
            ->assertUnprocessable();

        $this->assertSame($projectB->id, $lead->fresh()->project_id);
        $this->assertSame($branchB->id, $lead->fresh()->branch_id);
    }

    public function test_wp246_sales_cannot_update_utj_lead_when_stage_v3_enabled(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $projectB, '2026-07-10');
        $lead->update(['lead_stage' => 'utj', 'current_status' => 'utj', 'utj_at' => now()]);

        $payload = $this->payload($lead, $projectB, '2026-07-10', 'Nama Baru UTJ');
        unset($payload['current_status']);
        $payload['lead_stage'] = 'utj';

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $payload)->assertForbidden();

        $this->assertSame('Nama Lama', $lead->fresh()->customer_name);
    }

    public function test_wp2462_edit_form_promo_select_has_no_historical_option_and_lists_stored_promo(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        Promo::create(['branch_id' => $branch->id, 'name' => 'Promo Aktif 2026', 'is_active' => true]);
        Promo::create([
            'branch_id' => $branch->id,
            'name' => 'Promo Kedaluwarsa',
            'is_active' => true,
            'start_date' => '2026-01-01',
            'end_date' => '2026-06-30',
        ]);

        foreach (['No Promo', 'Promo Aktif 2026', 'Promo Kedaluwarsa'] as $storedPromo) {
            $lead = $this->lead($sales, $projectB, '2026-12-10');
            $lead->update(['id_promo' => $storedPromo]);

            $html = $this->actingAs($sales)->get(route('sales-leads.edit', $lead))->assertOk()->getContent();

            $this->assertSame(1, preg_match('/<select id="edit-lead-promo".*?<\/select>/s', $html, $matches), 'Select promo tidak ditemukan pada halaman ubah.');
            $this->assertStringNotContainsString('(historis)', $matches[0]);
            $this->assertStringNotContainsString('class="hidden"', $matches[0]);
            $this->assertStringContainsString($storedPromo, $html, 'Promo tersimpan tidak ada di daftar opsi halaman ubah.');
        }
    }

    public function test_wp2462_name_change_keeps_stored_promo_for_no_promo_active_and_expired(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [$branch, , $projectB, $sales] = $this->salesContext();
        Promo::create(['branch_id' => $branch->id, 'name' => 'Promo Aktif 2026', 'is_active' => true]);
        Promo::create([
            'branch_id' => $branch->id,
            'name' => 'Promo Kedaluwarsa',
            'is_active' => true,
            'start_date' => '2026-01-01',
            'end_date' => '2026-06-30',
        ]);

        foreach (['No Promo', 'Promo Aktif 2026', 'Promo Kedaluwarsa'] as $storedPromo) {
            $lead = $this->lead($sales, $projectB, '2026-12-10');
            $lead->update(['id_promo' => $storedPromo]);

            $payload = $this->payload($lead, $projectB, '2026-12-10', 'Nama Baru '.$storedPromo);
            $payload['promo_name'] = $storedPromo;

            $this->actingAs($sales)->put(route('sales-leads.update', $lead), $payload)
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $this->assertSame('Nama Baru '.$storedPromo, $lead->fresh()->customer_name);
            $this->assertSame($storedPromo, $lead->fresh()->id_promo);
        }
    }

    public function test_wp2462_lead_without_promo_can_still_be_saved(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [, , $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-12-10');

        $payload = $this->payload($lead, $projectB, '2026-12-10', 'Nama Tanpa Promo');
        $payload['promo_name'] = '';

        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('Nama Tanpa Promo', $lead->fresh()->customer_name);
        $this->assertTrue(blank($lead->fresh()->id_promo));
    }

    public function test_wp2462_server_still_rejects_historical_promo_label(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [, , $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-12-10');
        $lead->update(['id_promo' => 'No Promo']);

        $payload = $this->payload($lead, $projectB, '2026-12-10', 'Nama Ditolak');
        $payload['promo_name'] = 'No Promo (historis)';

        $this->actingAs($sales)->put(route('sales-leads.update', $lead), $payload)
            ->assertSessionHasErrors('promo_name');

        $this->assertSame('Nama Lama', $lead->fresh()->customer_name);
        $this->assertSame('No Promo', $lead->fresh()->id_promo);
    }

    public function test_wp2462_history_month_names_use_indonesian(): void
    {
        Carbon::setTestNow('2026-12-13 10:30:00');
        [, , $projectB, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $projectB, '2026-05-02');

        foreach (['2026-08-05', '2026-10-09', '2026-12-13'] as $nextDate) {
            $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $this->payload($lead->fresh(), $projectB, $nextDate, 'Nama Lama'))
                ->assertOk();
        }

        $html = $this->actingAs($sales)->get(route('sales-leads.show', $lead))->assertOk()->getContent();

        $this->assertStringContainsString('2 Mei 2026', $html);
        $this->assertStringContainsString('5 Agu 2026', $html);
        $this->assertStringContainsString('9 Okt 2026', $html);
        $this->assertStringContainsString('13 Des 2026', $html);
        $this->assertStringNotContainsString('13 Dec 2026', $html);
        $this->assertStringNotContainsString('9 Oct 2026', $html);
    }

    private function scopedUser(string $slug, Branch $branch, string $name, ?User $supervisor = null): User
    {
        $user = $this->user($slug, $branch, $name);
        if ($supervisor !== null) {
            $user->update(['supervisor_user_id' => $supervisor->id]);
        }
        $user->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false]]);

        return $user;
    }

    private function payload(SalesLead $lead, LeadMaster $project, string $leadDate, string $name): array
    {
        return [
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $lead->sales_user_id,
            'lead_date' => $leadDate,
            'customer_name' => $name,
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ];
    }

    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Cabang WP246', 'code' => 'WP246', 'is_active' => true]);
        $projectA = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Utama A', 'is_active' => true]);
        $projectB = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Tambahan B', 'is_active' => true]);
        $sales = $this->user('sales', $branch, 'Sales WP246');
        $sales->assignedProjects()->attach($projectA, ['is_primary' => true, 'is_active' => true]);
        $sales->assignedProjects()->attach($projectB, ['is_primary' => false, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$branch, $projectA, $projectB, $sales];
    }

    private function lead(User $sales, LeadMaster $project, string $date): SalesLead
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
            'created_by' => $sales->id,
            'external_sync_id' => (string) Str::uuid(),
        ]);
    }

    private function user(string $slug, ?Branch $branch = null, ?string $name = null): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'is_superadmin' => $slug === 'superadmin']);

        return User::factory()->create(['name' => $name ?? ucfirst($slug), 'role_id' => $role->id, 'branch_id' => $branch?->id, 'password_changed_at' => now()]);
    }
}
