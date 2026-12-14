<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesUiWp224Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_wp224_lead_card_offers_stage_recording_and_name_link_to_detail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->enableV3();
        $lead = $this->lead($sales, $project, 'Lead Catat WP224', '2026-07-27');
        $lead->update(['lead_stage' => 'dihubungi']);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Catat tahap', $content);
        $this->assertStringContainsString('data-can-utj="1"', $content);
        $this->assertStringContainsString(route('sales-leads.show', $lead), $content);
        $this->assertStringNotContainsString('sales-lead-card-detail', $content);
        $this->assertStringContainsString('Catat tahap', $content);
        $this->assertStringContainsString('Salah catat? Koreksi dari detail lead.', $content);
        $this->assertStringContainsString('Sudah ada balasan atau obrolan', file_get_contents(resource_path('js/sales-pocketbook.js')));
    }

    public function test_wp224_recording_next_stage_from_list_uses_existing_stage_endpoint(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->enableV3();
        $lead = $this->lead($sales, $project, 'Lead Maju WP224', '2026-07-27');
        $lead->update(['lead_stage' => 'lead_baru']);

        $this->actingAs($sales)->patchJson(route('sales-leads.stage.update', $lead), [
            'stage' => 'dihubungi',
            'action' => 'set',
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead),
        ])->assertOk()->assertJsonPath('lead_stage', 'dihubungi');

        $this->assertSame('dihubungi', $lead->fresh()->lead_stage);
    }

    public function test_wp224_lead_detail_is_a_view_page_without_stage_buttons(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->enableV3();
        $lead = $this->lead($sales, $project, 'Lead Detail WP224', '2026-07-26');
        $lead->update(['lead_stage' => 'dihubungi', 'contacted_at' => '2026-07-27 08:00:00']);

        $content = $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('stage-button', $content);
        $this->assertStringContainsString('Perjalanan lead', $content);
        $this->assertStringContainsString('(sekarang)', $content);
        $this->assertStringContainsString('Tahap dicatat dari daftar Lead Saya.', $content);
        $this->assertStringContainsString('Data lead', $content);
        $this->assertStringContainsString('Ubah data lead', $content);
        $this->assertStringContainsString('Tandai lead ini selesai', $content);
        $this->assertStringNotContainsString('Riwayat alih lead', $content);
        $this->assertStringContainsString('Koreksi tahap', $content);
    }

    public function test_wp224_draft_row_has_no_delete_button_but_edit_sheet_does(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Draft WP224', '08:00', '12:00', 240);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->getContent();

        $draftStart = strpos($content, 'sales-reference-draft-list');
        $this->assertNotFalse($draftStart);
        $draftSegment = substr($content, $draftStart, 5000);
        $this->assertStringContainsString('08.00–12.00 · 4 jam', $draftSegment);
        $this->assertStringNotContainsString('>Hapus</button>', $draftSegment);
        $this->assertStringContainsString('Hapus agenda', $content);
        $this->assertStringContainsString('Tambah 4 jam lagi supaya bisa dikirim.', $content);
        $this->assertStringContainsString('sales-receipt-submit-disabled', $content);
    }

    public function test_wp224_inline_receipt_shows_when_target_reached(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Target WP224', '08:00', '16:00', 480);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('sales-receipt-inline-paper', false)
            ->assertSee('Rencana hari ini')
            ->assertSee('kegiatan, total 8 jam')
            ->assertSee('Sobek dan kirim ke koordinator')
            ->assertDontSee('sales-receipt-submit-disabled', false);
    }

    public function test_wp224_week_strip_has_no_alert_mark_on_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Hari Ini WP224', '09:00', '10:00', 60);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertDontSee('sales-week-navigation-alert', false)
            ->assertSee('is-today', false);
    }

    public function test_wp224_empty_gap_of_at_least_15_minutes_shows_fill_block(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Pagi WP224', '08:00', '10:00', 120);
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Siang WP224', '12:00', '13:00', 60);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('Jam kosong 10.00–12.00 · 2 jam')
            ->assertSee('data-gap-start="10:00"', false)
            ->assertSee('data-gap-end="12:00"', false)
            ->assertSee('+ Isi');
    }

    public function test_wp224_gap_under_15_minutes_is_not_shown(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Rapat WP224', '08:00', '10:00', 120);
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Lanjut WP224', '10:10', '11:00', 50);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertDontSee('Jam kosong');
    }

    public function test_wp224_exact_break_gap_stays_a_break_row(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Sebelum Istirahat WP224', '08:00', '12:00', 240);
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Sesudah Istirahat WP224', '13:00', '15:00', 120);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('Istirahat 12.00–13.00')
            ->assertDontSee('Jam kosong 12.00–13.00');
    }

    public function test_wp2241_all_done_below_target_still_offers_add_agenda(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'done', 'Agenda Selesai WP2241', '08:00', '08:30', 30);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Semua kegiatan sudah selesai. Kirim ke koordinator bila target tercapai.', $content);
        $this->assertSame(1, substr_count($content, '<span>+ Tambah agenda</span>'));
        $this->assertStringContainsString('sales-draft-add-trigger', $content);
        $this->assertStringContainsString('Tambah 7,5 jam lagi supaya bisa dikirim.', $content);
    }

    public function test_wp2241_all_done_at_target_offers_add_agenda_and_active_submit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'done', 'Agenda Penuh WP2241', '08:00', '16:00', 480);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($content, '<span>+ Tambah agenda</span>'));
        $this->assertStringContainsString('Sobek dan kirim ke koordinator', $content);
        $this->assertStringNotContainsString('sales-receipt-submit-disabled', $content);
    }

    public function test_wp2241_empty_draft_and_mixed_states_have_exactly_one_add_agenda_button(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();

        $empty = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($empty, '<span>+ Tambah agenda</span>'));

        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Draft WP2241', '08:00', '09:00', 60);
        $draft = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($draft, '<span>+ Tambah agenda</span>'));

        $this->agenda($sales, $project, '2026-07-27', 'done', 'Agenda Campuran WP2241', '09:00', '10:00', 60);
        $mixed = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($mixed, '<span>+ Tambah agenda</span>'));
    }

    public function test_wp2241_submitted_day_keeps_additional_agenda_button(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'done', 'Agenda Terkirim WP2241', '08:00', '16:00', 480);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-07-27',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 480,
            'is_weekend' => false,
            'is_free_day' => false,
            'submitted_at' => now(),
        ]);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('+ Tambah agenda tambahan', $content);
        $this->assertStringNotContainsString('<span>+ Tambah agenda</span>', $content);
    }

    public function test_wp2241_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Perbaiki tombol tambah agenda yang hilang';
        $migration = require database_path('migrations/2026_12_14_090000_add_wp2241_tambah_agenda_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertSame(0, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
    }

    public function test_wp224_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Catat tahap dari daftar lead dan rapikan Rencana Harian';
        $migration = require database_path('migrations/2026_12_11_190000_add_wp224_lead_flow_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertSame(0, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
    }

    private function enableV3(): void
    {
        AppSetting::create(['key' => 'lead_stages_v3', 'value' => true, 'group' => 'feature_flags']);
    }

    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Solo Project', 'is_active' => true]);
        $sales = $this->user('sales', $branch, 'Solo Sales');
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$branch, $project, $sales];
    }

    private function user(string $slug, ?Branch $branch = null, ?string $name = null): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'is_superadmin' => $slug === 'superadmin']);

        return User::factory()->create(['name' => $name ?? ucfirst($slug), 'role_id' => $role->id, 'branch_id' => $branch?->id, 'password_changed_at' => now()]);
    }

    private function agenda(User $sales, LeadMaster $project, string $date, string $status, string $title, string $start, string $end, int $duration): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => $title,
            'scheduled_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => $duration,
            'status' => $status,
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }

    private function lead(User $sales, LeadMaster $project, string $name, string $date): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => $name,
            'phone' => '081234567890',
            'created_by' => $sales->id,
        ]);
    }
}
