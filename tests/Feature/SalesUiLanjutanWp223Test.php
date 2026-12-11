<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\SalesLeadSiteVisit;
use App\Models\SalesLeadStageHistory;
use App\Models\User;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesUiLanjutanWp223Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_wp223_today_period_only_shows_todays_leads(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $this->lead($sales, $project, 'Lead Hari Ini Lanjutan', '2026-07-27');
        $this->lead($sales, $project, 'Lead Kemarin Lanjutan', '2026-07-26');

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_period' => 'today']))
            ->assertOk()
            ->assertSee('Lead Hari Ini Lanjutan')
            ->assertDontSee('Lead Kemarin Lanjutan')
            ->assertSee('Hari ini');
    }

    public function test_wp223_followup_chip_counts_only_stale_tatap_muka_and_survey_leads(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $tatapMuka = $this->lead($sales, $project, 'Lead Basi Tatap Muka', '2026-07-20');
        $tatapMuka->update(['current_status' => 'face_to_face', 'met_at' => '2026-07-20 10:00:00']);
        $this->lead($sales, $project, 'Lead Basi Baru', '2026-07-20');
        $this->lead($sales, $project, 'Lead Segar Lanjutan', '2026-07-27');

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('1 lead perlu tindak lanjut')
            ->assertSee('Perlu tindak lanjut (1)')
            ->getContent();
        $this->assertSame(1, substr_count($content, 'Belum ada tindak lanjut'));

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'needs_attention' => 1]))
            ->assertOk()
            ->assertSee('Lead Basi Tatap Muka')
            ->assertDontSee('Lead Basi Baru')
            ->assertDontSee('Lead Segar Lanjutan');
    }

    public function test_wp223_mobile_card_stage_trail_and_contacted_today_note(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        AppSetting::create(['key' => 'lead_stages_v3', 'value' => true, 'group' => 'feature_flags']);
        $lead = $this->lead($sales, $project, 'Lead Jejak Lanjutan', '2026-07-26');
        $lead->update(['lead_stage' => 'dihubungi']);
        SalesLeadStageHistory::create([
            'sales_lead_id' => $lead->id,
            'branch_id' => $lead->branch_id,
            'actor_id' => $sales->id,
            'from_stage' => 'lead_baru',
            'to_stage' => 'dihubungi',
            'source' => 'sales',
            'changed_at' => '2026-07-27 08:00:00',
        ]);

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('aria-label="Tahap 2 dari 5: Dihubungi"', $content);
        $this->assertStringContainsString('✓ Sudah dihubungi hari ini', $content);
        $this->assertStringContainsString('sales-lead-card-wa is-outline', $content);
        $this->assertStringContainsString('Chat lagi', $content);
        $this->assertStringContainsString('aria-label="Cara membaca kartu"', $content);
    }

    public function test_wp223_stage_filter_shows_only_matching_stage(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        AppSetting::create(['key' => 'lead_stages_v3', 'value' => true, 'group' => 'feature_flags']);
        $survey = $this->lead($sales, $project, 'Lead Survey Saring', '2026-07-27');
        $survey->update(['lead_stage' => 'survey']);
        $new = $this->lead($sales, $project, 'Lead Baru Saring', '2026-07-27');
        $new->update(['lead_stage' => 'lead_baru']);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_stage' => 'survey']))
            ->assertOk()
            ->assertSee('Lead Survey Saring')
            ->assertDontSee('Lead Baru Saring');
    }

    public function test_wp223_add_lead_has_no_fold_and_required_source_radios(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, , $sales] = $this->salesContext();

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('<summary>Sumber dan proses</summary>', $content);
        $this->assertStringContainsString('Calon konsumen', $content);
        $this->assertStringContainsString('Asal lead', $content);
        $this->assertMatchesRegularExpression('/<input type="radio" name="source"[^>]*required/', $content);
    }

    public function test_wp223_followup_mobile_shows_max_three_cards_with_lead_list_link(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        foreach (['Pengingat Satu', 'Pengingat Dua', 'Pengingat Tiga', 'Pengingat Empat'] as $name) {
            $lead = $this->lead($sales, $project, $name, '2026-07-25');
            SalesLeadSiteVisit::create([
                'sales_lead_id' => $lead->id,
                'branch_id' => $lead->branch_id,
                'actor_id' => $sales->id,
                'operation_uuid' => (string) Str::uuid(),
                'status' => 'completed',
                'is_completed' => true,
                'visit_date' => '2026-07-26',
                'visit_status' => 'follow up',
                'visited_at' => '2026-07-26 10:00:00',
            ]);
        }

        $content = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->getContent();

        $start = strpos($content, 'sales-followup-mobile-list');
        $this->assertNotFalse($start);
        $segment = substr($content, $start, 6000);
        $this->assertSame(3, substr_count($segment, 'sales-followup-mobile-wa'));
        $this->assertStringContainsString('Lihat semua di Lead Saya', $segment);
    }

    public function test_wp223_submitted_receipt_shows_stamps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Cap WP223', 480);
        $agenda->update(['end_time' => '17:00']);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-07-27',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 480,
            'is_weekend' => false,
            'is_free_day' => false,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('TERKIRIM 8 JAM')
            ->assertSee('Rencana terkirim,')
            ->assertDontSee('sales-submitted-meter', false)
            ->assertDontSee('TARGET TERCAPAI')
            ->assertSee('data-sales-receipt-stamp-host', false);
    }

    public function test_wp223_draft_receipt_shows_target_stamp_only_before_submission(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, '2026-07-27', 'planned', 'Agenda Draft Cap WP223', 480);
        $agenda->update(['end_time' => '17:00']);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('TARGET TERCAPAI')
            ->assertSee('data-receipt-stamp-hours="8"', false)
            ->assertDontSee('TERKIRIM 8 JAM');
    }

    public function test_wp223_weekly_contacted_count_includes_old_lead_contacted_this_week(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        $oldLead = $this->lead($sales, $project, 'Lead Lama Dihubungi Minggu Ini', '2026-06-15');
        $oldLead->update(['contacted_at' => '2026-07-27 08:00:00']);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('lead dihubungi')
            ->assertSee('<strong>1</strong><span>lead dihubungi</span>', false);
    }

    public function test_wp223_weekday_streak_continues_from_friday_to_monday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 09:00:00', config('app.timezone')));
        [, $project, $sales] = $this->salesContext();
        foreach (['2026-07-24', '2026-07-27'] as $date) {
            SalesAgendaDaySubmission::create([
                'owner_user_id' => $sales->id,
                'scheduled_date' => $date,
                'target_minutes' => 480,
                'normal_minutes_at_submission' => 480,
                'is_weekend' => false,
                'is_free_day' => false,
                'submitted_at' => $date.' 10:00:00',
            ]);
        }

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertSee('Rencana terkirim 2 hari berturut-turut')
            ->assertSee('data-week-day-submitted="true"', false);
    }

    public function test_wp223_no_times_new_roman_in_sales_pocketbook_views(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views/crm/sales-pocketbook')));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $this->assertStringNotContainsString('Times_New_Roman', file_get_contents($file->getPathname()), $file->getPathname());
            }
        }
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

    private function agenda(User $sales, LeadMaster $project, string $date, string $status, string $title, int $duration = 60): ContentItem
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
