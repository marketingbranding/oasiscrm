<?php

namespace Tests\Feature;

use App\Enums\SalesLeadStatus;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadSiteVisit;
use App\Models\SalesLeadStatusHistory;
use App\Models\User;
use App\Services\GoogleSheetsApiService;
use App\Services\SalesLeadSpreadsheetWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesLeadSiteVisitResultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lead_detail_renders_mobile_reference_sections_and_empty_history(): void
    {
        [$sales, $lead, $project] = $this->context();
        $lead->update([
            'customer_name' => 'Konsumen Detail Mobile',
            'phone' => '081299900007',
            'source' => 'Referensi',
        ]);

        $response = $this->actingAs($sales)->get(route('sales-leads.show', $lead));

        $response->assertOk()
            ->assertSeeText('‹ Lead Saya')
            ->assertSeeText('Konsumen Detail Mobile')
            ->assertSeeText($project->project_name)
            ->assertSeeText($lead->branch->name)
            ->assertSeeText('Informasi')
            ->assertSeeText('Riwayat hasil')
            ->assertSeeText('081299900007')
            ->assertSeeText('Referensi')
            ->assertSeeText('13/08/2026')
            ->assertSee('data-current-step="1"', false)
            ->assertSeeText('Belum ada riwayat hasil.');
    }

    public function test_br12_follow_up_visit_appears_in_perlu_dihubungi_list_without_new_lead_stage(): void
    {
        [$sales, $lead] = $this->context();
        SalesLeadSiteVisit::create([
            'sales_lead_id' => $lead->id,
            'branch_id' => $lead->branch_id,
            'actor_id' => $sales->id,
            'operation_uuid' => (string) Str::uuid(),
            'status' => 'completed',
            'is_completed' => true,
            'visit_date' => '2026-08-13',
            'visit_status' => 'follow up',
            'visited_at' => '2026-08-13 14:00:00',
        ]);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSeeText('Perlu dihubungi')
            ->assertSeeText($lead->customer_name);
        $this->assertNull($lead->fresh()->lead_stage);
    }

    public function test_br14_lead_detail_stage_control_is_visible_to_owned_sales_and_forwards_stage(): void
    {
        [$sales, $lead] = $this->context();
        $this->enableLeadStagesV3();
        $lead->update(['lead_stage' => 'lead_baru']);

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSee('sales-lead-stage-controls--progress', false)
            ->assertSee('data-stage="dihubungi"', false)
            ->assertDontSee('sales-lead-stage-step', false)
            ->assertSee('Ubah tahap ke <strong x-text="stageEdit.label"></strong>?', false);

        $this->actingAs($sales)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'dihubungi',
            'action' => 'set',
            'expected_updated_at' => $lead->fresh()->updated_at->toISOString(),
            'operation_uuid' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('lead_stage', 'dihubungi');
    }

    public function test_br14_utj_lead_detail_keeps_stage_controls_terminal(): void
    {
        [$sales, $lead] = $this->context();
        $this->enableLeadStagesV3();
        $lead->update(['lead_stage' => 'utj']);

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertDontSee('sales-lead-stage-controls--progress', false)
            ->assertSeeText('UTJ');
    }

    public function test_br14_v3_viewer_without_stage_permission_sees_static_progress_only(): void
    {
        [$sales, $lead] = $this->context();
        $this->enableLeadStagesV3();
        $lead->update(['lead_stage' => 'lead_baru']);
        $viewer = $this->user('supervisor', $lead->branch);
        $coordinator = $this->user('sales_coordinator', $lead->branch);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id, 'is_active' => true]);
        $coordinator->update(['supervisor_user_id' => $viewer->id]);
        $viewer->assignedProjects()->attach($lead->project_id, ['is_primary' => true, 'is_active' => true]);

        $this->actingAs($viewer)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertDontSee('sales-lead-stage-controls--progress', false)
            ->assertSeeText('PROGRES LEAD');
    }

    public function test_br14_lead_detail_stage_control_is_visible_to_coordinator_only_for_current_team(): void
    {
        [$sales, $lead, $project] = $this->context();
        $this->enableLeadStagesV3();
        $lead->update(['lead_stage' => 'lead_baru']);
        $coordinator = $this->user('sales_coordinator', $lead->branch);
        $coordinator->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id, 'is_active' => true]);
        $outsideCoordinator = $this->user('sales_coordinator', $lead->branch);
        $outsideCoordinator->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);

        $this->actingAs($coordinator)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSee('sales-lead-stage-controls--progress', false)
            ->assertSee('data-stage="dihubungi"', false);
        $this->actingAs($coordinator)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'dihubungi',
            'action' => 'set',
            'expected_updated_at' => $lead->fresh()->updated_at->toISOString(),
            'operation_uuid' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('lead_stage', 'dihubungi');
        $this->actingAs($outsideCoordinator)->get(route('sales-leads.show', $lead))
            ->assertForbidden();
        $this->actingAs($outsideCoordinator)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'survey',
            'action' => 'set',
            'expected_updated_at' => $lead->fresh()->updated_at->toISOString(),
            'operation_uuid' => (string) Str::uuid(),
        ])->assertForbidden();
    }

    public function test_br10_reverse_stage_without_reason_is_rejected_from_lead_detail_contract(): void
    {
        [$sales, $lead] = $this->context();
        $this->enableLeadStagesV3();
        $lead->update(['lead_stage' => 'survey']);

        $this->actingAs($sales)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'dihubungi',
            'action' => 'reverse',
            'reversal_confirmed' => true,
            'expected_updated_at' => $lead->fresh()->updated_at->toISOString(),
            'operation_uuid' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_lead_detail_maps_lifecycle_statuses_to_the_five_reference_steps(): void
    {
        [$sales, $lead] = $this->context();
        $steps = [
            SalesLeadStatus::NoResponse->value => [1, 'No Respon'],
            SalesLeadStatus::Discussion->value => [2, 'Diskusi'],
            SalesLeadStatus::FaceToFace->value => [2, 'Tatap Muka'],
            SalesLeadStatus::SiteVisit->value => [3, 'Cek Lokasi'],
            SalesLeadStatus::Utj->value => [3, 'UTJ'],
            SalesLeadStatus::SlikCheck->value => [4, 'Cek Slik'],
            SalesLeadStatus::SlikRejected->value => [4, 'Tidak Lolos BI Checking'],
            SalesLeadStatus::Akad->value => [5, 'Akad'],
        ];

        foreach ($steps as $status => [$step, $label]) {
            $lead->update(['current_status' => $status]);

            $this->actingAs($sales)->get(route('sales-leads.show', $lead))
                ->assertOk()
                ->assertSee('data-current-step="'.$step.'"', false)
                ->assertSeeText($label);
        }
    }

    /** BR-10/BR-11: lead legacy tanpa histori tetap menampilkan progres dari fakta kolom lama, tanpa membuat riwayat. */
    public function test_br10_legacy_lead_without_history_uses_legacy_progress_fallback(): void
    {
        [$sales, $lead] = $this->context();
        $lead->update(['current_status' => SalesLeadStatus::FaceToFace, 'met_at' => '2026-08-12 10:00:00']);

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSee('data-current-step="2"', false)
            ->assertSeeText('Tatap Muka')
            ->assertSeeText('TATAP MUKA');
        $this->assertSame(0, $lead->statusHistories()->count());
    }

    public function test_lead_detail_history_merges_status_changes_and_visit_results_newest_first(): void
    {
        [$sales, $lead] = $this->context();
        SalesLeadStatusHistory::create([
            'sales_lead_id' => $lead->id,
            'branch_id' => $lead->branch_id,
            'actor_id' => $sales->id,
            'operation_uuid' => (string) Str::uuid(),
            'status' => SalesLeadStatus::NoResponse,
            'source' => 'test',
            'changed_at' => '2026-08-10 09:00:00',
        ]);
        SalesLeadStatusHistory::create([
            'sales_lead_id' => $lead->id,
            'branch_id' => $lead->branch_id,
            'actor_id' => $sales->id,
            'operation_uuid' => (string) Str::uuid(),
            'status' => SalesLeadStatus::FaceToFace,
            'source' => 'test',
            'changed_at' => '2026-08-12 10:00:00',
        ]);
        SalesLeadSiteVisit::create([
            'sales_lead_id' => $lead->id,
            'branch_id' => $lead->branch_id,
            'actor_id' => $sales->id,
            'operation_uuid' => (string) Str::uuid(),
            'status' => 'completed',
            'is_completed' => true,
            'visit_date' => '2026-08-13',
            'visit_time' => 'siang',
            'visit_status' => 'follow up',
            'notes' => 'Kunjungan selesai, konsumen tertarik unit tipe 36.',
            'visited_at' => '2026-08-13 14:00:00',
        ]);

        $response = $this->actingAs($sales)->get(route('sales-leads.show', $lead))->assertOk();
        preg_match('/data-lead-history-list[^>]*>(.*?)<\/ol>/s', $response->getContent(), $historyList);

        $this->assertArrayHasKey(1, $historyList);
        $historyText = strip_tags($historyList[1]);
        $this->assertStringContainsString('Kunjungan selesai, konsumen tertarik unit tipe 36.', $historyText);
        $this->assertStringContainsString('Tatap Muka', $historyText);
        $this->assertStringContainsString('No Respon', $historyText);
        $this->assertLessThan(strpos($historyText, 'Tatap Muka'), strpos($historyText, 'Kunjungan selesai'));
        $this->assertLessThan(strpos($historyText, 'No Respon'), strpos($historyText, 'Tatap Muka'));
    }

    public function test_lead_detail_completion_action_is_visible_only_to_the_authorized_owner(): void
    {
        [$sales, $lead] = $this->context();

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSeeText('Update hasil')
            ->assertSee(route('sales-leads.lifecycle-status.update', $lead), false)
            ->assertSeeText('Ya, Ubah Status')
            ->assertSeeText('Ya, Tandai UTJ')
            ->assertSee(route('sales-leads.complete', $lead), false);

        $superadmin = $this->user('superadmin', $lead->branch);
        $this->actingAs($superadmin)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertDontSee('sales-leads.lifecycle-status.update', false);

        $lead->update(['current_status' => SalesLeadStatus::FaceToFace, 'completed_at' => now(), 'completed_by_user_id' => $sales->id]);
        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSeeText('Tatap Muka')
            ->assertSeeText('Selesai')
            ->assertDontSee('sales-leads.lifecycle-status.update', false);
    }

    public function test_results_visibility_uses_exact_or_evidence_and_survives_later_statuses(): void
    {
        [$sales, $lead] = $this->context();
        $this->assertFalse($lead->shouldShowSiteVisitResults());

        $lead->update(['current_status' => SalesLeadStatus::Utj]);
        $this->assertFalse($lead->fresh()->shouldShowSiteVisitResults());

        $lead->update(['current_status' => SalesLeadStatus::SiteVisit]);
        $this->assertTrue($lead->fresh()->shouldShowSiteVisitResults());

        $lead->update(['current_status' => SalesLeadStatus::Utj]);
        $this->history($lead, SalesLeadStatus::SiteVisit);
        $this->assertTrue($lead->fresh()->shouldShowSiteVisitResults());
        $this->assertTrue($lead->fresh()->load('statusHistories')->shouldShowSiteVisitResults());

        SalesLeadStatusHistory::query()->delete();
        $this->incompleteVisit($lead, $sales);
        $this->assertTrue($lead->fresh()->shouldShowSiteVisitResults());
        $this->assertTrue($lead->fresh()->load('siteVisits')->shouldShowSiteVisitResults());
    }

    public function test_request_validates_every_value_notes_and_rejects_forged_identity_fields(): void
    {
        [$sales, $lead] = $this->context();
        config()->set('services.google_sheets.sales_lead_sync_enabled', false);

        foreach (['pagi', 'siang', 'sore', 'malam'] as $time) {
            [$valueSales, $valueLead] = $this->context();
            $this->actingAs($valueSales)->postJson(route('sales-leads.site-visits.store', $valueLead), $this->complete($time))->assertOk();
        }
        foreach (['follow up', 'non ok', 'utj'] as $status) {
            [$valueSales, $valueLead] = $this->context();
            $payload = $this->complete('pagi', $status, $status === 'non ok' ? 'Tidak sesuai' : 'Catatan');
            $this->actingAs($valueSales)->postJson(route('sales-leads.site-visits.store', $valueLead), $payload)->assertOk();
        }

        [$invalidSales, $invalidLead] = $this->context();
        $this->actingAs($invalidSales)->from(route('sales-leads.show', $invalidLead))
            ->post(route('sales-leads.site-visits.store', $invalidLead), $this->complete('pagi', 'non ok', null))
            ->assertSessionHasErrors('keterangan');

        foreach (['customer_name', 'sales_lead_id', 'project_id', 'branch_id'] as $field) {
            [$invalidSales, $invalidLead] = $this->context();
            $this->actingAs($invalidSales)->from(route('sales-leads.show', $invalidLead))
                ->post(route('sales-leads.site-visits.store', $invalidLead), $this->complete() + [$field => '1'])
                ->assertSessionHasErrors($field);
        }
    }

    public function test_complete_create_stores_exact_fields_advances_utj_and_does_not_regress_slik_or_akad(): void
    {
        [$sales, $lead] = $this->context();
        config()->set('services.google_sheets.sales_lead_sync_enabled', false);
        $payload = $this->complete('malam', 'utj', 'Catatan tepat');

        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), $payload)->assertOk();
        $visit = $lead->siteVisits()->firstOrFail();
        $this->assertSame('2026-08-13', $visit->visit_date->toDateString());
        $this->assertSame('malam', $visit->visit_time);
        $this->assertSame('utj', $visit->visit_status);
        $this->assertSame('Catatan tepat', $visit->notes);
        $this->assertSame('2026-08-13 19:00:00', $visit->visited_at->format('Y-m-d H:i:s'));
        $this->assertSame(SalesLeadStatus::Utj, $lead->fresh()->current_status);
        $this->assertDatabaseHas('sales_lead_status_histories', ['sales_lead_id' => $lead->id, 'status' => 'utj', 'source' => 'site_visit']);

        foreach ([SalesLeadStatus::SlikCheck, SalesLeadStatus::Akad] as $status) {
            $lead->update(['current_status' => $status]);
            $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), $this->complete('siang', 'follow up'))->assertOk();
            $this->assertSame($status, $lead->fresh()->current_status);
            $visit = $lead->siteVisits()->latest('id')->firstOrFail();
            $this->actingAs($sales)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete('sore', 'non ok', 'Tetap'))
                ->assertOk();
            $this->assertSame($status, $lead->fresh()->current_status);
        }
    }

    public function test_multiple_posts_uuid_retry_incomplete_completion_and_completed_edit_keep_rows(): void
    {
        [$sales, $lead] = $this->context();
        config()->set('services.google_sheets.sales_lead_sync_enabled', false);
        $uuid = (string) Str::uuid();

        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti', 'operation_uuid' => $uuid])->assertOk();
        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti', 'operation_uuid' => $uuid])->assertOk();
        $visit = $lead->siteVisits()->sole();
        $this->assertFalse($visit->is_completed);
        $this->assertNull($visit->visit_date);

        $this->actingAs($sales)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete())->assertOk();
        $this->assertSame(1, $lead->siteVisits()->count());
        $this->assertTrue($visit->fresh()->is_completed);

        $this->actingAs($sales)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete('sore', 'follow up', 'Diubah'))->assertOk();
        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), $this->complete('malam', 'follow up'))->assertOk();
        $this->assertSame(2, $lead->siteVisits()->count());
        $this->assertSame('malam', $lead->fresh()->siteVisits()->latest('id')->firstOrFail()->visit_time);
    }

    public function test_forged_lead_visit_pair_is_not_found(): void
    {
        [$sales, $lead] = $this->context();
        [, $otherLead] = $this->context();
        $visit = $this->incompleteVisit($otherLead, $sales);

        $this->actingAs($sales)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete())->assertNotFound();
    }

    public function test_sales_owner_can_read_and_write_but_non_owner_and_standalone_sales_cannot(): void
    {
        [$sales, $lead, $project] = $this->context();
        $other = $this->user('sales', $lead->branch);
        $other->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        $standalone = $this->user('sales', $lead->branch);

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))->assertOk();
        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertOk();
        $this->actingAs($other)->get(route('sales-leads.show', $lead))->assertForbidden();
        $this->actingAs($other)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertForbidden();
        $this->actingAs($standalone)->get(route('sales-leads.show', $lead))->assertForbidden();
    }

    public function test_coordinator_uses_same_site_visit_workflow_for_current_team_sales(): void
    {
        [$sales, $lead, $project] = $this->context();
        $lead->update(['current_status' => SalesLeadStatus::SiteVisit]);
        $coordinator = $this->user('sales_coordinator', $lead->branch);
        $coordinator->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id, 'is_active' => true]);

        $this->actingAs($coordinator)->get(route('sales-leads.show', $lead))->assertOk()->assertSee('Isi Hasil Cek Lokasi');
        $this->actingAs($coordinator)->postJson(route('sales-leads.site-visits.store', $lead), $this->complete())->assertOk();
        $visit = $lead->siteVisits()->sole();
        $this->assertSame($sales->id, $lead->fresh()->sales_user_id);
        $this->assertSame($lead->id, $visit->sales_lead_id);
        $this->actingAs($coordinator)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete('siang'))->assertOk();
    }

    public function test_coordinator_cannot_record_site_visit_for_inactive_or_unrelated_sales(): void
    {
        [$sales, $lead, $project] = $this->context();
        $coordinator = $this->user('sales_coordinator', $lead->branch);
        $coordinator->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id, 'is_active' => false]);
        $this->actingAs($coordinator)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertForbidden();
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $this->user('sales', $lead->branch)->id, 'is_active' => true]);
        $this->actingAs($coordinator)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertForbidden();
    }

    public function test_scoped_management_roles_can_record_site_visits_while_supervisor_remains_read_only(): void
    {
        [$sales, $lead] = $this->context();
        [, $foreignLead] = $this->context();
        $coordinator = $this->user('sales_coordinator', $lead->branch);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $historical = $this->user('sales_coordinator', $lead->branch);
        $supervisor = $this->user('supervisor', $lead->branch);
        $coordinator->update(['supervisor_user_id' => $supervisor->id]);
        $management = collect(['manager', 'pusat', 'superadmin'])
            ->map(fn (string $role) => $this->user($role, $lead->branch));
        foreach (collect([$coordinator, $supervisor])->merge($management) as $viewer) {
            $viewer->assignedProjects()->attach($lead->project_id, ['is_primary' => true, 'is_active' => true]);
        }

        foreach (collect([$coordinator])->merge($management) as $viewer) {
            $this->actingAs($viewer)->get(route('sales-leads.show', $lead))->assertOk();
            $this->actingAs($viewer)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertOk();
        }
        $this->actingAs($supervisor)->get(route('sales-leads.show', $lead))->assertOk();
        $this->actingAs($supervisor)->postJson(route('sales-leads.site-visits.store', $lead), ['completion' => 'isi_nanti'])->assertForbidden();
        $branchScoped = $management->reject(fn (User $viewer) => $viewer->hasPrimaryRole(['pusat', 'superadmin']));
        foreach (collect([$coordinator, $supervisor])->merge($branchScoped) as $viewer) {
            $this->actingAs($viewer)->get(route('sales-leads.show', $foreignLead))->assertForbidden();
            $this->actingAs($viewer)->postJson(route('sales-leads.site-visits.store', $foreignLead), ['completion' => 'isi_nanti'])->assertForbidden();
        }
        $this->actingAs($historical)->get(route('sales-leads.show', $lead))->assertForbidden();
    }

    public function test_local_mode_never_resolves_writer_or_google_and_audit_is_safe_once_per_write(): void
    {
        [$sales, $lead] = $this->context();
        config()->set('services.google_sheets.sales_lead_sync_enabled', false);
        $this->app->bind(SalesLeadSpreadsheetWriter::class, fn () => throw new \RuntimeException('writer resolved'));
        $this->app->bind(GoogleSheetsApiService::class, fn () => throw new \RuntimeException('google resolved'));
        $userBefore = $sales->fresh()->getAttributes();

        $this->actingAs($sales)->postJson(route('sales-leads.site-visits.store', $lead), $this->complete())->assertOk();
        $visit = $lead->siteVisits()->sole();
        $this->actingAs($sales)->patchJson(route('sales-leads.site-visits.update', [$lead, $visit]), $this->complete('siang'))->assertOk();

        $logs = ActivityLog::where('subject_type', SalesLeadSiteVisit::class)->where('subject_id', $visit->id)->get();
        $this->assertSame(['sales_lead_site_visit_created', 'sales_lead_site_visit_updated'], $logs->pluck('event')->all());
        $this->assertFalse($logs->contains(fn (ActivityLog $log) => array_key_exists('notes', $log->properties) || str_contains($log->description, 'Catatan')));
        $this->assertSame($userBefore, $sales->fresh()->getAttributes());
    }

    private function enableLeadStagesV3(): void
    {
        AppSetting::create(['key' => 'lead_stages_v3', 'value' => true, 'group' => 'feature_flags']);
    }

    private function context(): array
    {
        $branch = Branch::create(['name' => 'Branch '.Str::random(5), 'code' => strtoupper(Str::random(5)), 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Project '.Str::random(5), 'is_active' => true]);
        $sales = $this->user('sales', $branch);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        $lead = SalesLead::create(['branch_id' => $branch->id, 'project_id' => $project->id, 'sales_user_id' => $sales->id, 'lead_date' => '2026-08-13', 'customer_name' => 'Customer', 'created_by' => $sales->id, 'updated_by' => $sales->id]);

        return [$sales, $lead, $project];
    }

    private function user(string $role, Branch $branch): User
    {
        $user = User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        $user->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => true]]);

        return $user;
    }

    private function complete(string $time = 'pagi', string $status = 'follow up', ?string $notes = 'Catatan'): array
    {
        return ['completion' => 'complete', 'tanggal' => '2026-08-13', 'waktu' => $time, 'status' => $status, 'keterangan' => $notes];
    }

    private function incompleteVisit(SalesLead $lead, User $actor): SalesLeadSiteVisit
    {
        return SalesLeadSiteVisit::create(['sales_lead_id' => $lead->id, 'branch_id' => $lead->branch_id, 'actor_id' => $actor->id, 'operation_uuid' => (string) Str::uuid(), 'status' => 'incomplete', 'is_completed' => false]);
    }

    private function history(SalesLead $lead, SalesLeadStatus $status): void
    {
        SalesLeadStatusHistory::create(['sales_lead_id' => $lead->id, 'branch_id' => $lead->branch_id, 'actor_id' => $lead->sales_user_id, 'operation_uuid' => (string) Str::uuid(), 'status' => $status, 'source' => 'test', 'changed_at' => now()]);
    }
}
