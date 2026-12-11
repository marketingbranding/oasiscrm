<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\SalesDailyReminderService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesUiCleanupWp223Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_wp223_daily_reminder_not_shown_when_today_has_agenda_and_lead(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Hari Ini WP223');
        $this->lead($sales, $project, 'Lead Hari Ini WP223', '2026-07-27');

        $this->assertFalse(app(SalesDailyReminderService::class)->state($sales)['shouldShow']);
    }

    public function test_wp223_hide_today_checkbox_is_not_checked_by_default(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()
            ->assertSee('<input id="sales-daily-reminder-hide-today" type="checkbox" x-model="hideToday">', false)
            ->assertDontSee('<input id="sales-daily-reminder-hide-today" type="checkbox" x-model="hideToday" checked', false);
    }

    public function test_wp223_incomplete_yesterday_agendas_link_to_all_agendas(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->agenda($sales, $project, '2026-07-26', 'planned', 'Agenda Kemarin WP223');

        $this->actingAs($sales)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSee('1 rencana kemarin belum lengkap')
            ->assertSee('1 kegiatan belum ada bukti foto. Lengkapi sekarang')
            ->assertSee('view=all', false)
            ->assertSee('work_date=2026-07-26', false)
            ->assertDontSee('kegiatan belum ada bukti foto · lengkapi sekarang');
    }

    public function test_wp223_past_planned_agenda_shows_belum_selesai_in_all_agendas(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $past = $this->agenda($sales, $project, '2026-07-26', 'planned', 'Agenda Lewat WP223');

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda', 'view' => 'all']))
            ->assertOk()
            ->assertSee('crm-status-badge--warning">Belum selesai</span>', false)
            ->assertDontSee('crm-status-badge--pending">Menunggu</span>', false);
        $this->assertSame('planned', $past->fresh()->status);
    }

    public function test_wp223_lead_saya_banner_uses_new_text_without_cutoff_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 11:00:00', config('app.timezone')));
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Rencana hari ini belum dikirim ke koordinator.')
            ->assertSee('Buka Rencana Harian')
            ->assertDontSee('Kirim Struk Agenda Harian')
            ->assertDontSee('untuk 10:00');
    }

    public function test_wp223_lead_saya_mobile_card_has_wa_detail_without_tel_or_edit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Kartu WP223', '2026-07-20');
        $lead->update(['current_status' => 'face_to_face', 'met_at' => '2026-07-20 10:00:00', 'lead_stage' => 'tatap_muka']);
        AppSetting::create(['key' => 'lead_stages_v3', 'value' => true, 'group' => 'feature_flags']);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Solo Project · 20/07/2026')
            ->assertSee('href="https://wa.me/6281234567890"', false)
            ->assertSee('Catat tahap', false)
            ->assertDontSee('href="tel:', false)
            ->assertDontSee('>Edit lead</a>', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/sales-lead-mobile-card-top.*Lead Kartu WP223.*crm-status-badge/s', $content);
        $this->assertStringContainsString(route('sales-leads.show', $lead), $content);
        $this->assertStringContainsString('Belum ada tindak lanjut 7 hari', $content);
        $this->assertStringContainsString('aria-label="Cara membaca kartu"', $content);
    }

    public function test_wp223_sales_css_has_no_times_new_roman_in_sales_rules(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('--oasis-font-data: Archivo, Helvetica, Arial, sans-serif;', $css);
        $this->assertDoesNotMatchRegularExpression('/\.sales-[^{]*\{[^}]*Times New Roman/s', $css);
        $this->assertDoesNotMatchRegularExpression('/\.sales-mobile-detail-page[^{]*\{[^}]*Times New Roman/s', $css);
        $this->assertDoesNotMatchRegularExpression('/\.sales-lead-detail-[^{]*\{[^}]*Times New Roman/s', $css);
        $this->assertStringNotContainsString('Times New Roman', file_get_contents(resource_path('views/components/crm/date-field.blade.php')));
        $this->assertMatchesRegularExpression('/body\.sales-personal-page,\s*body\.sales-mobile-detail-page\s*\{[^}]*--oasis-font-data: Archivo/s', $css);
    }

    public function test_wp223_lead_detail_has_contact_actions_edit_link_and_secondary_complete_button(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $lead = $this->lead($sales, $project, 'Lead Detail WP223', '2026-07-20');

        $this->actingAs($sales)->get(route('sales-leads.show', $lead))
            ->assertOk()
            ->assertSee('href="tel:081234567890"', false)
            ->assertSee('href="https://wa.me/6281234567890"', false)
            ->assertSee('Edit lead')
            ->assertSee('crm-button--secondary crm-button--sm')
            ->assertSee('Tandai selesai');
    }

    public function test_wp223_agenda_detail_result_help_text(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Hasil WP223');

        $this->actingAs($sales)->get(route('sales-agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Tulis hasil singkat kegiatan, mis. dapat 2 calon konsumen.')
            ->assertDontSee('Tulis hasil sebelum agenda dikirim ke Koordinator Sales.');
    }

    public function test_wp223_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Rapikan tampilan Sales di ponsel';
        $migration = require database_path('migrations/2026_12_11_180000_add_wp223_sales_ui_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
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

    private function agenda(User $sales, LeadMaster $project, string $date, string $status, string $title): ContentItem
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
            'start_time' => '09:00',
            'end_time' => '10:00',
            'duration_minutes' => 60,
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
