<?php

namespace Tests\Feature;

use App\Http\Requests\Crm\StoreSalesLeadRequest;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesPocketbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_primary_sales_shared_url_keeps_agenda_form_and_lead_input_route_opens_same_workflow(): void
    {
        [$branch, $project, $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()
            ->assertSee('Buku Saku Saya')
            ->assertSee('Lead Saya')
            ->assertDontSee('name="sales_user_id"', false);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Tambah lead')
            ->assertDontSee('+ Tambah Lead')
            ->assertSee('Simpan')
            ->assertSee('Simpan & Tambah Lagi');

        $this->actingAs($sales)->get(route('sales-leads.create'))->assertRedirect(route('sales-agendas.index', ['tab' => 'leads']));
        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))->assertOk()
            ->assertSee('Tambah lead')
            ->assertSee('name="sales_user_id" value="'.$sales->id.'"', false)
            ->assertSee('value="'.$project->id.'"', false)
            ->assertSee('value="'.$branch->id.'"', false);
    }

    public function test_sales_lead_input_is_grouped_for_quick_scanning_and_mobile_summary(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Calon konsumen')
            ->assertSee('Asal lead')
            ->assertDontSee('Sumber dan proses')
            ->assertSee('Catatan')
            ->assertSee('sales-lead-mobile-list', false)
            ->assertSee('Tambah lead');
    }

    public function test_lead_list_marks_attention_as_data_incomplete_without_mobile_badge_collision(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Data Belum Lengkap');
        $lead->update(['current_status' => 'face_to_face', 'met_at' => '2026-07-10 10:00:00']);
        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'needs_attention' => 1]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Data belum lengkap', $content);
        $this->assertStringContainsString('sales-lead-mobile-card-note is-attention" data-lead-card-note>Belum ada tindak lanjut', $content);
        $this->assertStringContainsString('sales-lead-attention-badge">Data belum lengkap</span>', $content);
        $this->assertStringContainsString('sales-lead-mobile-card-top', $content);
        $this->assertStringContainsString('sales-lead-mobile-card-attention', $content);
    }

    public function test_br10_lead_list_and_detail_use_same_v3_stage_label_when_flag_is_enabled(): void
    {
        [, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $project, 'Lead UTJ Konsisten');
        $lead->update([
            'current_status' => 'akad',
            'utj_at' => now(),
            'completed_at' => now(),
        ]);

        $list = $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_status' => 'completed']))
            ->assertOk()
            ->getContent();
        $detail = $this->actingAs($sales)->get(route('sales-leads.show', $lead))->assertOk()->getContent();

        $this->assertStringContainsString('Lead UTJ Konsisten', $list);
        $this->assertStringContainsString('UTJ', $list);
        $this->assertStringContainsString('UTJ', $detail);
        $this->assertStringNotContainsString('AKAD</span>', $list);
    }

    /** BR-11: Legacy Lead progress remains visible on mobile without synthetic stage history. */
    public function test_br11_v3_mobile_lead_detail_shows_legacy_progress_without_synthetic_history(): void
    {
        [, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $project, 'Lead Lama Mobile');
        $lead->update(['contacted_at' => now()]);

        $content = $this->actingAs($sales)
            ->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dihubungi', $content);
        $this->assertStringContainsString('sales-lead-detail-history', $content);
        $this->assertStringNotContainsString('Belum ada riwayat hasil.', $content);
    }

    public function test_br10_create_persists_canonical_stage_and_legacy_status_when_flag_is_enabled(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);

        $this->actingAs($sales)->post(route('sales-leads.store'), $this->leadData($branch, $project, $sales) + [
            'lead_stage' => 'survey',
            'current_status' => 'site_visit',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $lead = SalesLead::query()->where('customer_name', 'Lead Test')->sole();
        $this->assertSame('survey', $lead->lead_stage);
        $this->assertSame('site_visit', $lead->current_status->value);
    }

    /** BR-04: Lead update without required acquisition metadata returns 422. */
    public function test_br04_lead_update_requires_all_acquisition_metadata(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Metadata Wajib');
        $payload = array_merge($this->leadData($branch, $project, $sales), [
            'customer_name' => $lead->customer_name,
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ]);

        foreach (['source', 'platform', 'campaign_name'] as $field) {
            $missing = $payload;
            unset($missing[$field]);

            $this->actingAs($sales)
                ->putJson(route('sales-leads.update', $lead), $missing)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    /** BR-04: Legacy Lead without metadata can be repaired by submitting all required metadata. */
    public function test_br04_legacy_lead_update_saves_complete_acquisition_metadata(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Metadata Lama');
        $payload = array_merge($this->leadData($branch, $project, $sales), [
            'customer_name' => $lead->customer_name,
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Follow Up Data Lama',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ]);

        $this->actingAs($sales)
            ->putJson(route('sales-leads.update', $lead), $payload)
            ->assertOk();

        $this->assertSame('Referral', $lead->fresh()->source);
        $this->assertSame('WhatsApp', $lead->fresh()->platform);
        $this->assertSame('Follow Up Data Lama', $lead->fresh()->campaign_name);
    }

    public function test_br10_v3_stage_controls_expose_audited_correction_action(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $project, 'Lead Koreksi Data');
        $lead->update(['lead_stage' => 'survey', 'current_status' => 'site_visit']);
        $manager = $this->user('manager', $branch);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator Koreksi');
        $coordinator->update(['supervisor_user_id' => $manager->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);

        $this->actingAs($manager)->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('Koreksi Data')
            ->assertSee('Alasan Koreksi Data')
            ->assertDontSee('@js(', false);
    }

    public function test_br10_inline_edit_cannot_mutate_canonical_stage_without_stage_action(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $project, 'Lead Edit Stage Guard');
        $lead->update(['lead_stage' => 'survey', 'current_status' => 'site_visit']);

        $payload = array_merge($this->leadData($branch, $project, $sales), [
            'customer_name' => $lead->customer_name,
            'lead_stage' => 'dihubungi',
            'current_status' => null,
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ]);

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lead_stage');
        $this->assertSame('survey', $lead->fresh()->lead_stage);
    }

    public function test_br10_inline_edit_v3_does_not_send_legacy_status_payload(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);
        $lead = $this->lead($sales, $project, 'Lead Edit V3 Data');
        $lead->update([
            'lead_stage' => 'survey',
            'lead_stage_changed_at' => '2026-08-01 09:00:00',
            'current_status' => 'site_visit',
        ]);
        $stageChangedAt = $lead->fresh()->lead_stage_changed_at;

        $payload = array_merge($this->leadData($branch, $project, $sales), [
            'customer_name' => 'Lead Edit V3 Data Updated',
            'lead_stage' => 'survey',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ]);
        unset($payload['current_status']);

        $this->actingAs($sales)->putJson(route('sales-leads.update', $lead), $payload)
            ->assertOk()
            ->assertJsonPath('lead.lead_stage', 'survey');
        $this->assertSame($stageChangedAt?->toDateTimeString(), $lead->fresh()->lead_stage_changed_at?->toDateTimeString());
    }

    public function test_br10_create_rejects_unknown_canonical_stage(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        AppSetting::create([
            'key' => 'lead_stages_v3',
            'value' => true,
            'group' => 'feature_flags',
        ]);

        $this->actingAs($sales)->postJson(route('sales-leads.store'), $this->leadData($branch, $project, $sales) + [
            'lead_stage' => 'akad',
        ])->assertUnprocessable()->assertJsonValidationErrors('lead_stage');
    }

    public function test_br10_create_keeps_stage_empty_when_flag_is_disabled(): void
    {
        [$branch, $project, $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-leads.store'), $this->leadData($branch, $project, $sales))->assertRedirect();

        $this->assertNull(SalesLead::query()->where('customer_name', 'Lead Test')->sole()->lead_stage);
    }

    public function test_br10_lead_stage_v3_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Tahap Lead v3 konsisten di Lead Saya';
        $migration = require database_path('migrations/2026_12_01_092115_add_lead_stage_v3_consistency_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_b_r_duplicate_phone_warning_is_available_in_lead_saya_form(): void
    {
        [, , $sales] = $this->salesContext();

        $html = $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('x-data="salesDuplicatePhone(', $html);
        $this->assertStringContainsString('duplicate-phone', $html);
        $this->assertStringContainsString('id="lead-saya-duplicate-status"', $html);
    }

    public function test_b_r_required_sales_lead_fields_use_indonesian_browser_message(): void
    {
        $script = file_get_contents(resource_path('js/sales-pocketbook.js'));

        $this->assertStringContainsString('Kolom ini wajib diisi.', $script);
        $this->assertStringContainsString("addEventListener('invalid'", $script);
    }

    public function test_b_r_sales_uat_fixes_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Perbaikan UAT Buku Saku Sales';
        $migration = require database_path('migrations/2026_12_01_091552_add_sales_uat_fixes_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_lead_saya_form_disables_both_submit_buttons_while_saving(): void
    {
        [, , $sales] = $this->salesContext();

        $html = $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('x-data="salesLeadSubmit()"', $html);
        $this->assertStringContainsString('@submit="beginSubmit($event)"', $html);
        $this->assertStringContainsString(':aria-busy="submitting"', $html);
        $this->assertSame(2, substr_count($html, 'x-bind:disabled="submitting"'));
        $this->assertStringContainsString('Menyimpan...', $html);

        $script = file_get_contents(resource_path('js/sales-pocketbook.js'));
        $this->assertStringContainsString('dataset.submitActionPreserved', $script);
        $this->assertStringContainsString('if (this.submitting)', $script);
        $this->assertStringContainsString('event.preventDefault()', $script);
    }

    public function test_sales_pocketbook_always_delegates_to_canonical_workspace(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()->assertSee('Buku Saku Saya');
        $this->actingAs($sales)->get(route('sales-pocketbook.index', ['input' => 1]))->assertOk()->assertSee('Buku Saku Saya')->assertSee('Lead Saya')->assertDontSee('<title>Buku Saku Sales - Oasis CRM</title>', false);
    }

    public function test_sales_agenda_uses_concise_personal_copy_and_date_navigation(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => '2026-10-26']))
            ->assertOk()
            ->assertSee('Buku Saku Saya')
            ->assertSee('data-agenda-week-navigation', false)
            ->assertSee('Minggu agenda')
            ->assertSee('Sen')
            ->assertSee('Min')
            ->assertSee('Belum ada agenda')
            ->assertDontSee('Catat dan selesaikan agenda sales Anda.')
            ->assertDontSee('Satu kertas untuk satu hari kerja.')
            ->assertDontSee('Hari kerja sebelumnya')
            ->assertDontSee('Hari kerja berikutnya');
    }

    public function test_sales_agenda_date_navigation_includes_weekends(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'agenda',
            'work_date' => '2026-10-24',
        ]))->assertOk()
            ->assertSee('data-agenda-week-navigation', false)
            ->assertSee('data-week-day="2026-10-24"', false);

        $this->assertSame('2026-10-24', $response->viewData('agendaDate')->toDateString());
    }

    #[DataProvider('salesAgendaDateProvider')]
    public function test_sales_can_create_and_reopen_agenda_on_weekday_or_weekend(string $scheduledDate): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => $scheduledDate,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Agenda '.$scheduledDate,
        ])->assertRedirect(route('sales-agendas.index', ['work_date' => $scheduledDate]))->assertSessionDoesntHaveErrors();

        $agenda = ContentItem::query()->where('title', 'Agenda '.$scheduledDate)->sole();

        $this->assertSame($scheduledDate, $agenda->scheduled_date->toDateString());
        $this->actingAs($sales)->get(route('sales-agendas.show', $agenda))
            ->assertOk()
            ->assertSee($agenda->title)
            ->assertSee($agenda->scheduled_date->locale('id')->translatedFormat('l, d F Y'));
    }

    public static function salesAgendaDateProvider(): array
    {
        return [
            'weekday' => ['2026-10-23'],
            'saturday' => ['2026-10-24'],
            'sunday' => ['2026-10-25'],
        ];
    }

    public function test_shared_sales_pocketbook_url_requires_sales_lead_view_permission(): void
    {
        [, , $sales] = $this->salesContext();
        $sales->role->permissions()->detach(Permission::query()->where('slug', 'sales_pocketbook.view_own')->firstOrFail());

        $this->actingAs($sales->fresh('role.permissions'))
            ->get(route('sales-pocketbook.index'))
            ->assertForbidden();
    }

    public function test_lead_saya_hardening_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Lead Saya menangani akses dan pengiriman ulang dengan aman';
        $migration = require database_path('migrations/2026_10_26_170000_add_lead_saya_hardening_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1,
            DB::table('changelogs')
                ->whereNull('version')
                ->where('title', $title)
                ->count(),
        );
        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Pengiriman ulang Lead Saya tidak menggandakan data dan aksesnya mengikuti permission.');
    }

    public function test_mobile_lead_reference_changelog_is_idempotent_visible_and_reversible(): void
    {
        $title = 'Perbaikan Tampilan Mobile Lead Saya';
        $migration = require database_path('migrations/2026_11_03_162507_add_sales_lead_mobile_reference_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1,
            DB::table('changelogs')
                ->whereNull('version')
                ->where('title', $title)
                ->where('category', 'changed')
                ->count(),
        );

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Kartu Lead Saya dan formulir tambah lead di layar mobile kini lebih ringkas');

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_mobile_lead_modal_actions_changelog_is_idempotent_visible_and_reversible(): void
    {
        $title = 'Aksi Simpan Lead Mobile Lebih Mudah Dijangkau';
        $migration = require database_path('migrations/2026_11_03_171015_add_sales_lead_modal_actions_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1,
            DB::table('changelogs')
                ->whereNull('version')
                ->where('title', $title)
                ->where('category', 'changed')
                ->count(),
        );

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Form Tambah Lead di mobile kini memiliki tombol tutup');

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_sales_lead_date_selection_changelog_is_idempotent_visible_and_reversible(): void
    {
        $title = 'Tanggal Lead Dapat Dipilih Saat Input';
        $migration = require database_path('migrations/2026_11_03_182546_add_sales_lead_date_selection_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1,
            DB::table('changelogs')
                ->whereNull('version')
                ->where('title', $title)
                ->where('category', 'changed')
                ->count(),
        );

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Tanggal lead kini dapat dipilih saat input cepat');

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_wp215_uat_revision_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Perbaikan UAT Agenda dan Lead Mobile';
        $migration = require database_path('migrations/2026_12_07_000003_add_wp215_uat_revision_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'fixed',
            'created_by' => null,
        ]);
        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_mobile_lead_spacing_changelog_is_idempotent_visible_and_reversible(): void
    {
        $title = 'Form Lead Mobile Lebih Ringkas dan Berjarak';
        $migration = require database_path('migrations/2026_11_03_202133_add_sales_lead_mobile_spacing_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1,
            DB::table('changelogs')
                ->whereNull('version')
                ->where('title', $title)
                ->where('category', 'changed')
                ->count(),
        );

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Form input cepat Lead Saya di mobile kini lebih ringkas');

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_mobile_lead_detail_redesign_changelog_is_idempotent_visible_and_reversible(): void
    {
        $title = 'Detail Lead Mobile Menampilkan Progres dan Riwayat';
        $migration = require database_path('migrations/2026_11_03_215544_add_sales_lead_detail_mobile_redesign_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->where('category', 'changed')->count());

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText($title)
            ->assertSeeText('Detail lead kini menampilkan progres status');

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_invalid_lead_date_with_promo_returns_validation_error(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $manager = $this->user('manager', $branch, 'Manager');
        $request = StoreSalesLeadRequest::create('/sales-leads', 'POST', [
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => "2026-01-01\0",
            'promo_name' => 'No Promo',
            'customer_name' => 'Lead Invalid Date',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'operation_uuid' => (string) Str::uuid(),
        ]);
        $request->setUserResolver(fn (): User => $manager);

        $validator = Validator::make($request->all(), $request->rules());

        $this->assertTrue($validator->fails());
        $this->assertNotEmpty($validator->errors()->toArray());
    }

    public function test_invalid_lead_date_without_promo_returns_validation_error(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $manager = $this->user('pusat', $branch, 'Tim Pusat');
        $request = StoreSalesLeadRequest::create('/sales-leads', 'POST', [
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => "2026-01-01\0",
            'customer_name' => 'Lead Invalid Date Without Promo',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'operation_uuid' => (string) Str::uuid(),
        ]);
        $request->setUserResolver(fn (): User => $manager);

        $validator = Validator::make($request->all(), $request->rules());

        $this->assertTrue($validator->fails());
        $this->assertNotEmpty($validator->errors()->toArray());
    }

    public function test_non_sales_assignment_validation_remains_based_on_today(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $manager = $this->user('pusat', $branch, 'Tim Pusat');
        $sales->assignedProjects()->updateExistingPivot($project->id, [
            'assignment_end_date' => today()->addDays(3)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('sales-leads.store'), [
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => today()->addDays(7)->toDateString(),
            'customer_name' => 'Lead Non Sales',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'operation_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(SalesLead::query()
            ->where('customer_name', 'Lead Non Sales')
            ->whereDate('lead_date', today()->addDays(7)->toDateString())
            ->exists());
    }

    public function test_primary_sales_creates_lead_for_self_and_cannot_spoof_sales_owner(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $otherSales = $this->user('sales', $branch);
        $otherSales->assignedProjects()->attach($project, ['is_primary' => false, 'is_active' => true]);

        $this->actingAs($sales)->post(route('sales-leads.store'), $this->leadData($branch, $project, $otherSales))->assertRedirect();

        $this->assertDatabaseHas('sales_leads', ['customer_name' => 'Lead Test', 'sales_user_id' => $sales->id]);
        $this->assertDatabaseMissing('sales_leads', ['customer_name' => 'Lead Test', 'sales_user_id' => $otherSales->id]);
    }

    public function test_repeated_lead_submit_with_same_operation_uuid_returns_one_lead(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $data = $this->leadData($branch, $project, $sales);
        $data['operation_uuid'] = (string) Str::uuid();

        $this->actingAs($sales)->post(route('sales-leads.store'), $data)->assertRedirect();

        $retry = $data;
        $retry['customer_name'] = 'Changed On Retry';
        $this->actingAs($sales)->post(route('sales-leads.store'), $retry)->assertRedirect();

        $this->assertDatabaseCount('sales_leads', 1);
        $this->assertDatabaseHas('sales_leads', ['customer_name' => 'Lead Test', 'external_sync_id' => $data['operation_uuid']]);
        $this->assertDatabaseMissing('sales_leads', ['customer_name' => 'Changed On Retry']);
        $this->assertDatabaseCount('sales_lead_status_histories', 1);
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_operation_uuid_cannot_be_reused_by_another_actor(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $otherSales = $this->sales($branch, $project, 'Other Sales');
        $data = $this->leadData($branch, $project, $sales);
        $data['operation_uuid'] = (string) Str::uuid();

        $this->actingAs($sales)->post(route('sales-leads.store'), $data)->assertRedirect();

        $this->actingAs($otherSales)->postJson(route('sales-leads.store'), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operation_uuid');

        $this->assertDatabaseCount('sales_leads', 1);
    }

    public function test_sales_workspace_has_exact_category_options_without_legacy_history_markup(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project);
        $historical = $this->agenda($sales, $project);
        $historical->update(['title' => 'Agenda Survey Lama', 'sales_activity_category' => 'Survey Lokasi']);

        $response = $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk();

        $response->assertSeeInOrder(array_map(
            static fn (string $category): string => 'value="'.$category.'"',
            ContentItem::SALES_ACTIVITY_CATEGORIES,
        ), false)->assertDontSee('value="Survey Lokasi"', false)
            ->assertSee('Buku Saku Saya')
            ->assertSee('sales-reference-shell', false)
            ->assertDontSee('Daily Planning');
    }

    public function test_sales_without_project_sees_exact_blocking_message_and_no_form(): void
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $sales = $this->user('sales', $branch);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()
            ->assertSee('Proyek utama belum tersedia')
            ->assertDontSee('name="scheduled_date"', false);
    }

    public function test_sales_creates_planned_agenda_without_result_then_completes_it(): void
    {
        Storage::fake('agenda_evidence');
        [$branch, $project, $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => '2026-07-10',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Follow-up Konsumen',
            'location' => 'Kantor pemasaran',
            'activity_result' => null,
        ])->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-07-10']))
            ->assertSessionHas('success', 'Agenda sales berhasil ditambahkan.');

        $agenda = ContentItem::sole();
        $this->assertSame($branch->id, $agenda->branch_id);
        $this->assertSame($project->id, $agenda->sales_project_id);
        $this->assertSame($sales->id, $agenda->owner_user_id);
        $this->assertSame('planned', $agenda->status);
        $this->assertNull($agenda->activity_result);
        $this->assertSame('Cek Lokasi', $agenda->sales_activity_category);
        $this->assertTrue($agenda->assignees->contains($sales));

        $this->actingAs($sales)->post(route('sales-agendas.evidence.store', $agenda), [
            'photo' => UploadedFile::fake()->image('follow-up.jpg'),
        ])->assertRedirect();

        $this->actingAs($sales)->patch(route('sales-agendas.update', $agenda), [
            'activity_result' => 'Konsumen tertarik.',
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ])->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-07-10']));

        $this->assertSame('done', $agenda->fresh()->status);
        $this->assertSame('Konsumen tertarik.', $agenda->fresh()->activity_result);
    }

    #[DataProvider('salesActivityCategoryProvider')]
    public function test_sales_can_store_every_exact_activity_category(string $category): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => '2026-07-10',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'sales_activity_category' => $category,
            'title' => 'Agenda '.$category,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($category, ContentItem::sole()->sales_activity_category);
    }

    public static function salesActivityCategoryProvider(): array
    {
        return array_combine(ContentItem::SALES_ACTIVITY_CATEGORIES, array_map(
            static fn (string $category): array => [$category],
            ContentItem::SALES_ACTIVITY_CATEGORIES,
        ));
    }

    #[DataProvider('invalidSalesActivityCategoryProvider')]
    public function test_sales_rejects_invalid_activity_category(?string $category): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => '2026-07-10',
            'sales_activity_category' => $category,
            'title' => 'Agenda Tidak Valid',
        ])->assertSessionHasErrors('sales_activity_category');

        $this->assertDatabaseCount('content_items', 0);
    }

    public static function invalidSalesActivityCategoryProvider(): array
    {
        return [
            'null' => [null],
            'blank' => [''],
            'placeholder' => ['Pilih kategori'],
            'legacy Survey Lokasi' => ['Survey Lokasi'],
            'random activity' => ['Random Activity'],
            'misspelled Canvassing' => ['Canvassinggg'],
        ];
    }

    public function test_sales_agenda_requires_only_simplified_operational_fields(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => '2026-07-10',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Kunjungan lokasi',
            'location' => '',
            'activity_result' => '',
        ])->assertSessionDoesntHaveErrors();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [])->assertSessionHasErrors([
            'scheduled_date', 'sales_activity_category', 'title',
        ]);
    }

    public function test_sales_can_complete_own_agenda_but_not_another_sales_agenda(): void
    {
        Storage::fake('agenda_evidence');
        [$branch, $project, $sales] = $this->salesContext();
        $other = $this->sales($branch, $project, 'Sales Lain');
        $own = $this->agenda($sales, $project);
        $foreign = $this->agenda($other, $project);

        $this->actingAs($sales)->post(route('sales-agendas.evidence.store', $own), [
            'photo' => UploadedFile::fake()->image('own-agenda.jpg'),
        ])->assertRedirect();

        $this->actingAs($sales)->patch(route('sales-agendas.update', $own), [
            'activity_result' => 'Selesai.',
            'expected_updated_at' => app(OptimisticLockService::class)->token($own),
        ])->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-07-10']));
        $this->assertSame('done', $own->fresh()->status);

        $this->actingAs($sales)->patch(route('sales-agendas.update', $foreign), [
            'activity_result' => 'Tidak boleh.',
            'expected_updated_at' => app(OptimisticLockService::class)->token($foreign),
        ])->assertForbidden();
    }

    public function test_coordinator_lead_workspace_contains_only_assigned_team_leads(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $other = $this->sales($branch, $project, 'Sales Lain');
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator');
        $sales->update(['supervisor_user_id' => $coordinator->id]);
        $coordinator->currentCoordinatorSales()->attach($sales, ['is_active' => true]);
        $visible = $this->lead($sales, $project, 'Lead Tim');
        $this->lead($other, $project, 'Lead Bukan Tim');

        $response = $this->actingAs($coordinator)->get(route('sales-pocketbook.index', [
            'period' => 'custom',
            'date_from' => '2026-07-10',
            'date_to' => '2026-07-10',
        ]))->assertOk();
        $this->assertContains($visible->id, $response->viewData('leads')->pluck('id'));
        $this->assertNotContains('Lead Bukan Tim', $response->viewData('leads')->pluck('customer_name'));
    }

    public function test_br_search_matches_a_word_after_a_hyphen_in_customer_name(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $this->lead($sales, $project, 'Siti Nur-Aini');

        $response = $this->actingAs($sales)->get(route('sales-pocketbook.index', ['tab' => 'leads', 'q' => 'Nur']));

        $response->assertOk()->assertSee('Siti Nur-Aini');
    }

    public function test_br_search_does_not_match_inside_a_name_or_treat_percent_as_a_wildcard(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $this->lead($sales, $project, 'Nurul');
        $this->lead($sales, $project, 'Siti Nur-Aini');

        $insideName = $this->actingAs($sales)->get(route('sales-pocketbook.index', ['tab' => 'leads', 'q' => 'ur']));
        $insideName->assertOk()->assertDontSee('Nurul')->assertDontSee('Siti Nur-Aini');

        $wildcard = $this->actingAs($sales)->get(route('sales-pocketbook.index', ['tab' => 'leads', 'q' => '%']));
        $wildcard->assertOk()->assertDontSee('Nurul')->assertDontSee('Siti Nur-Aini');
    }

    public function test_brief_target_lead_follows_active_branch_project_and_sales_filters(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $otherProject = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Other Project', 'is_active' => true]);
        $otherSales = $this->sales($branch, $otherProject, 'Other Sales');
        SalesLeadTarget::create([
            'sales_user_id' => $sales->id,
            'target_month' => '2026-07-01',
            'period_year' => 2026,
            'period_month' => 7,
            'target_leads' => 3,
            'lead_target' => 3,
        ]);
        SalesLeadTarget::create([
            'sales_user_id' => $otherSales->id,
            'target_month' => '2026-07-01',
            'period_year' => 2026,
            'period_month' => 7,
            'target_leads' => 9,
            'lead_target' => 9,
        ]);
        $this->lead($sales, $project, 'Lead Filtered');
        $this->lead($otherSales, $otherProject, 'Lead Outside Filter');
        $manager = $this->user('manager', $branch, 'Manager');
        $sales->update(['supervisor_user_id' => $manager->id]);

        $response = $this->actingAs($manager)->get(route('sales-pocketbook.index', [
            'target_month' => '2026-07',
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
        ]))->assertOk();

        $summaries = $response->viewData('targetSummaries');
        $this->assertSame([3], $summaries->pluck('target')->all());
        $this->assertSame([1], $summaries->pluck('actual')->all());
    }

    public function test_manager_keeps_branch_monitoring_and_outside_branch_is_denied(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Cabang');
        $manager = $this->user('manager', $branch);
        $coordinator = $this->user('sales_coordinator', $branch, 'Koordinator Manager');
        $coordinator->update(['supervisor_user_id' => $manager->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $otherBranch = Branch::create(['name' => 'Pati', 'code' => 'PTI', 'is_active' => true]);
        $filters = ['period' => 'custom', 'period_type' => 'custom', 'date_from' => '2026-07-10', 'date_to' => '2026-07-10'];
        $this->actingAs($manager)->get(route('sales-pocketbook.index', $filters))->assertOk();
        $this->actingAs($manager)
            ->get(route('sales-pocketbook.index', array_merge($filters, ['branch_id' => $otherBranch->id])))
            ->assertForbidden();
    }

    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Solo Project', 'is_active' => true]);

        $sales = $this->sales($branch, $project, 'Solo Sales');
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$branch, $project, $sales];
    }

    private function sales(Branch $branch, LeadMaster $project, string $name): User
    {
        $sales = $this->user('sales', $branch, $name);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);

        return $sales;
    }

    private function user(string $slug, ?Branch $branch = null, ?string $name = null): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'is_superadmin' => $slug === 'superadmin']);

        return User::factory()->create(['name' => $name ?? ucfirst($slug), 'role_id' => $role->id, 'branch_id' => $branch?->id, 'password_changed_at' => now()]);
    }

    private function agenda(User $sales, LeadMaster $project): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda Test',
            'scheduled_date' => '2026-07-10',
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }

    private function leadData(Branch $branch, LeadMaster $project, User $sales): array
    {
        return [
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-07-10',
            'customer_name' => 'Lead Test',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'current_status' => 'no_response',
            'operation_uuid' => (string) Str::uuid(),
        ];
    }

    private function lead(User $sales, LeadMaster $project, string $name): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-07-10',
            'customer_name' => $name,
            'created_by' => $sales->id,
        ]);
    }
}
