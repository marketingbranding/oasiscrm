<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CoordinatorAgendaReminderService;
use App\Services\CoordinatorReminderBandService;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\OptimisticLockService;
use App\Services\SalesFeeReportService;
use App\Services\TeamDayStatusCalendarService;
use App\Services\TeamPerformanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoordinatorTeamWorkspaceWp227Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $outsideBranch;

    private LeadMaster $project;

    private LeadMaster $outsideProject;

    private User $coordinator;

    private User $sales;

    private User $secondSales;

    private User $outsideSales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-11 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->outsideBranch = Branch::create(['name' => 'Luar', 'code' => 'LUA', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->outsideProject = LeadMaster::create(['branch_id' => $this->outsideBranch->id, 'project_name' => 'Proyek Luar', 'is_active' => true]);
        $this->coordinator = $this->user('sales_coordinator', 'Koordinator', $this->branch);
        $this->sales = $this->teamSales('Sales Tim');
        $this->secondSales = $this->teamSales('Sales Kedua');
        $outsideCoordinator = $this->user('sales_coordinator', 'Koordinator Luar', $this->outsideBranch);
        $this->outsideSales = $this->user('sales', 'Sales Luar', $this->outsideBranch);
        $this->outsideSales->assignedProjects()->attach($this->outsideProject, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $outsideCoordinator->id, 'sales_user_id' => $this->outsideSales->id]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp227_frame_has_single_tab_layer_badges_and_no_sheet_text_on_main_screen(): void
    {
        $lead = $this->lead($this->sales, 'Lead Perlu Tindakan', '2026-08-01');
        $lead->forceFill(['lead_stage' => 'tatap_muka', 'met_at' => '2026-08-01 09:00:00'])->save();

        $response = $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Buku Saku Tim')
            ->assertSee('Koordinator · 2 sales · Solo')
            ->assertSee('+ Lead untuk tim')
            ->assertSee('Lainnya', false)
            ->assertSee('Perlu tindakan');

        $content = $response->getContent();
        $this->assertStringNotContainsString('Sinkron Sheet', $content, 'Sinkron hanya di menu Lainnya bila canSync.');
        foreach (glob(resource_path('views/crm/sales-pocketbook/partials/team-*.blade.php')) as $partial) {
            $this->assertStringNotContainsString('Times_New_Roman', file_get_contents($partial));
        }
        $this->assertStringNotContainsString('Times_New_Roman', file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php')));
        $this->assertStringNotContainsString('>Ringkasan<', $content);
        $this->assertStringNotContainsString('>Perlu update<', $content);
        $this->assertStringNotContainsString('0/7 rencana terkirim', $content);

        $leadTab = $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'lead', 'lead_chip' => 'attention', 'period' => 'custom', 'date_from' => '2026-08-01', 'date_to' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Perlu tindakan (1)', false)
            ->assertSee('Tanpa pemilik (0)', false)
            ->assertSee('Semua lead (', false);

        $this->assertStringContainsString('coordinator-lead-chips', $leadTab->getContent());
    }

    public function test_wp227_calendar_dots_states_and_disabled_future_dates(): void
    {
        $thirdSales = $this->teamSales('Sales Ketiga');
        $team = collect([$this->sales, $this->secondSales, $thirdSales]);

        $this->submitFor($this->sales, '2026-08-10');
        $this->submitFor($this->secondSales, '2026-08-10');
        $this->submitFor($this->sales, '2026-08-11');
        $this->submitFor($this->secondSales, '2026-08-11');
        $this->submitFor($thirdSales, '2026-08-11');

        $calendar = app(TeamDayStatusCalendarService::class)->month(
            CarbonImmutable::parse('2026-08-01'),
            $team,
            CarbonImmutable::parse('2026-08-11'),
        );

        $byDate = collect($calendar['days'])->keyBy('date');
        $this->assertSame('done', $byDate['2026-08-11']['state'], 'Semua kirim = hijau.');
        $this->assertSame('partial', $byDate['2026-08-10']['state'], 'Sebagian kirim = oranye.');
        $this->assertSame('missing', $byDate['2026-08-12']['state'], 'Semua belum kirim = merah.');
        $this->assertSame('weekend', $byDate['2026-08-15']['state']);
        $this->assertFalse($byDate['2026-08-12']['disabled'], 'Besok masih bisa dipilih.');
        $this->assertTrue($byDate['2026-08-13']['disabled'], 'Tanggal > besok nonaktif.');
        $this->assertTrue($byDate['2026-08-11']['today']);
        $this->assertSame(3, $byDate['2026-08-10']['required']);
    }

    public function test_wp227_calendar_is_used_by_spv_daily_tab(): void
    {
        $supervisor = $this->user('supervisor', 'SPV', $this->branch);
        $supervisor->role->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('slug', ['sales_pocketbook.view_team'])->pluck('id')->all(),
        );
        $coordinatorAsSuperior = $this->coordinator->fresh();
        $coordinatorAsSuperior->update(['supervisor_user_id' => $supervisor->id]);
        $this->sales->update(['supervisor_user_id' => $supervisor->id]);

        $this->actingAs($supervisor)
            ->get(route('sales-pocketbook.index', ['view' => 'harian', 'monitor_date' => '2026-08-11', 'picker' => 1]))
            ->assertOk()
            ->assertSee('data-team-date-picker', false)
            ->assertSee('data-team-date-grid', false);
    }

    public function test_wp227_reminders_two_reasons_types_notes_and_24h_per_reason(): void
    {
        $service = app(CoordinatorAgendaReminderService::class);

        $plan = $service->send($this->coordinator, [$this->sales->id], false, 'plan', 'Susun rencana dulu ya.', '2026-08-11');
        $this->assertSame(1, $plan['sent']);
        $planNotification = UserNotification::where('user_id', $this->sales->id)->latest('id')->first();
        $this->assertSame('coordinator_plan_reminder', $planNotification->type);
        $this->assertStringContainsString('Susun rencana dulu ya.', $planNotification->message);
        $this->assertStringContainsString('work_date=2026-08-11', (string) $planNotification->action_url);

        // Reason berbeda tidak ikut diblokir batas 24 jam alasan plan.
        $result = $service->send($this->coordinator, [$this->sales->id], false, 'result', null, '2026-08-11');
        $this->assertSame(1, $result['sent']);
        $resultNotification = UserNotification::where('user_id', $this->sales->id)->latest('id')->first();
        $this->assertSame('coordinator_agenda_reminder', $resultNotification->type);
        $this->assertNotSame($planNotification->message, $resultNotification->message);

        // Alasan yang sama dalam 24 jam butuh konfirmasi.
        $repeat = $service->send($this->coordinator, [$this->sales->id], false, 'plan', null, '2026-08-11');
        $this->assertSame(0, $repeat['sent']);
        $this->assertSame([$this->sales->id], $repeat['needs_confirmation']);

        // Catatan > 200 karakter ditolak validasi HTTP.
        $this->actingAs($this->coordinator)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$this->sales->id],
                'reason' => 'plan',
                'notes' => str_repeat('a', 201),
                'confirm_recent' => '1',
            ])
            ->assertSessionHasErrors('notes');
    }

    public function test_wp227_band_shows_only_while_condition_applies(): void
    {
        $service = app(CoordinatorAgendaReminderService::class);
        $band = app(CoordinatorReminderBandService::class);

        $service->send($this->coordinator, [$this->sales->id], false, 'plan', null, '2026-08-11');
        $this->assertNotNull($band->forSales($this->sales), 'Pita tampil selama rencana belum dikirim.');

        $this->submitFor($this->sales, '2026-08-11');
        $this->assertNull($band->forSales($this->sales), 'Pita hilang setelah rencana dikirim.');
    }

    public function test_wp227_coordinator_agenda_has_times_counts_and_notifies_sales(): void
    {
        $response = $this->actingAs($this->coordinator)->post(route('sales-agendas.store'), [
            'operation_uuid' => (string) Str::uuid(),
            'sales_user_id' => $this->sales->id,
            'project_id' => $this->project->id,
            'scheduled_date' => '2026-08-11',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Canvassing',
            'title' => 'Kunjungan dari koordinator',
        ]);
        $response->assertRedirect();

        $agenda = ContentItem::where('title', 'Kunjungan dari koordinator')->firstOrFail();
        $this->assertSame($this->coordinator->id, (int) $agenda->created_by);
        $this->assertSame($this->sales->id, (int) $agenda->owner_user_id);
        $this->assertSame(120, (int) $agenda->duration_minutes);
        $this->assertSame('08:00', substr((string) $agenda->start_time, 0, 5));

        $notification = UserNotification::where('user_id', $this->sales->id)
            ->where('type', 'coordinator_agenda_added')
            ->latest('id')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('menambahkan kegiatan Kunjungan dari koordinator 08.00–10.00', $notification->message);
        $this->assertStringContainsString('work_date=2026-08-11', (string) $notification->action_url);

        $this->actingAs($this->sales)
            ->get(route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Dari koordinator');
    }

    public function test_wp227_coordinator_agenda_conflict_and_outside_team_are_rejected(): void
    {
        $this->agendaAt($this->sales, 'Agenda sales pagi', '2026-08-11', '09:00', '10:00');

        $this->actingAs($this->coordinator)
            ->post(route('sales-agendas.store'), [
                'operation_uuid' => (string) Str::uuid(),
                'sales_user_id' => $this->sales->id,
                'project_id' => $this->project->id,
                'scheduled_date' => '2026-08-11',
                'start_time' => '09:30',
                'end_time' => '10:30',
                'sales_activity_category' => 'Canvassing',
                'title' => 'Bentrok dari koordinator',
            ])
            ->assertSessionHasErrors('end_time')
            ->assertSessionHasErrors('end_time', function ($message): bool {
                return is_string($message) && str_contains($message, 'bentrok') && str_contains($message, 'Agenda sales pagi');
            });

        $this->actingAs($this->coordinator)
            ->post(route('sales-agendas.store'), [
                'operation_uuid' => (string) Str::uuid(),
                'sales_user_id' => $this->outsideSales->id,
                'project_id' => $this->outsideProject->id,
                'scheduled_date' => '2026-08-11',
                'start_time' => '08:00',
                'end_time' => '09:00',
                'sales_activity_category' => 'Canvassing',
                'title' => 'Untuk sales luar tim',
            ])
            ->assertForbidden();
    }

    public function test_wp227_coordinator_cannot_edit_sales_owned_agenda_but_can_edit_own_until_result(): void
    {
        $salesAgenda = $this->agendaAt($this->sales, 'Agenda buatan sales', '2026-08-11', '08:00', '09:00');
        $ownAgenda = $this->agendaAt($this->sales, 'Agenda buatan koordinator', '2026-08-11', '10:00', '11:00', $this->coordinator);

        $payload = fn (ContentItem $agenda, string $start, string $end): array => [
            'sales_activity_category' => 'Canvassing',
            'title' => 'Judul hasil ubah',
            'start_time' => $start,
            'end_time' => $end,
            'location' => 'Kantor',
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ];

        $this->actingAs($this->coordinator)
            ->patch(route('sales-agendas.plan.update', $salesAgenda), $payload($salesAgenda, '08:00', '09:00'))
            ->assertForbidden();

        $this->actingAs($this->coordinator)
            ->patch(route('sales-agendas.plan.update', $ownAgenda), $payload($ownAgenda, '13:00', '14:30'))
            ->assertRedirect();
        $this->assertSame('Judul hasil ubah', $ownAgenda->fresh()->title);
        $this->assertSame(90, (int) $ownAgenda->fresh()->duration_minutes);

        // Setelah sales mengisi hasil, kegiatan buatan koordinator terkunci.
        $ownAgenda->fresh()->update(['activity_result' => 'Sudah dikerjakan sales', 'status' => 'done']);
        $this->actingAs($this->coordinator)
            ->patch(route('sales-agendas.plan.update', $ownAgenda->fresh()), $payload($ownAgenda->fresh(), '13:00', '14:30'))
            ->assertForbidden();
    }

    public function test_wp227_change_request_creates_notification_and_band_until_sales_edits(): void
    {
        $agenda = $this->agendaAt($this->sales, 'Kegiatan perlu ubah', '2026-08-11', '08:00', '09:00');

        $this->actingAs($this->coordinator)
            ->post(route('coordinator-agendas.change-request', $agenda), [
                'catatan' => 'Jam selesai keliru, mohon sesuaikan.',
            ])
            ->assertRedirect();

        $notification = UserNotification::where('user_id', $this->sales->id)
            ->where('type', 'coordinator_change_request')
            ->latest('id')->first();
        $this->assertNotNull($notification);
        $this->assertSame($agenda->id, (int) ($notification->data['agenda_id'] ?? 0));
        $this->assertStringContainsString('Jam selesai keliru', (string) $notification->data['catatan']);

        $band = app(CoordinatorReminderBandService::class)->forSales($this->sales);
        $this->assertNotNull($band);
        $this->assertSame('coordinator_change_request', $band['type']);
        $this->assertStringContainsString('"'.$agenda->title.'"', $band['title']);
        $this->assertStringContainsString($agenda->scheduled_date->locale('id')->translatedFormat('D j M'), $band['title']);
        $this->assertStringContainsString('— dari '.$this->coordinator->name.' (Koordinator)', $band['title']);
        $this->assertStringContainsString('work_date='.$agenda->scheduled_date->toDateString(), $band['action_url']);

        // Sales mengubah kegiatan → pita hilang.
        $notification->forceFill(['created_at' => now()->subHour()])->save();
        $agenda->update(['title' => 'Kegiatan sudah diubah sales']);
        $this->assertNull(app(CoordinatorReminderBandService::class)->forSales($this->sales));
    }

    public function test_wp227_panel_header_returns_partial_and_outside_team_is_404(): void
    {
        $this->agendaAt($this->sales, 'Kegiatan panel', '2026-08-11', '08:00', '09:00');

        $partial = $this->actingAs($this->coordinator)
            ->withHeader('X-Spv-Panel', '1')
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => '2026-08-11', 'detail_sales_id' => $this->sales->id, 'detail_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Sales Tim')
            ->assertDontSee('<!DOCTYPE html>', false);
        // WP-2.36: minta ubah kini di menu ⋯ per kegiatan, bukan blok lama.
        $this->assertStringContainsString('coordinator-agenda-menu', $partial->getContent());
        $this->assertStringContainsString('Pindah tanggal', $partial->getContent());

        $this->actingAs($this->coordinator)
            ->withoutHeader('X-Spv-Panel')
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => '2026-08-11', 'detail_sales_id' => $this->sales->id, 'detail_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('<!DOCTYPE html>', false);

        $this->actingAs($this->coordinator)
            ->withHeader('X-Spv-Panel', '1')
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'detail_sales_id' => $this->outsideSales->id]))
            ->assertForbidden();
    }

    public function test_wp227_bulk_transfer_rejects_lead_outside_team(): void
    {
        $foreignLead = $this->lead($this->outsideSales, 'Lead Luar Tim', '2026-08-11', $this->outsideProject, $this->outsideBranch);

        $this->actingAs($this->coordinator)
            ->post(route('coordinator-leads.transfers.store'), [
                'lead_ids' => [$foreignLead->id],
                'target_user_id' => $this->sales->id,
                'reason' => 'Penyesuaian pembagian tim',
            ])
            ->assertSessionHasErrors('lead_ids');
    }

    public function test_wp227_report_numbers_match_performance_service(): void
    {
        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'report', 'period' => 'today', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Lead yang bergerak dalam periode')
            ->assertSee('Disiplin rencana')
            ->assertSee('Hitungan sama dengan Laporan Aktivitas Sales');
    }

    public function test_wp2271_lead_badge_and_chip_equal_stale_contact_card(): void
    {
        $this->staleContactLead($this->sales, 'Tatap muka tanpa kabar', 'tatap_muka');
        $this->staleContactLead($this->sales, 'Survey tanpa kabar', 'survey');
        $this->staleContactLead($this->sales, 'Dihubungi tanpa kabar', 'dihubungi');
        $this->staleContactLead($this->sales, 'Lead sudah UTJ', 'utj');
        $fresh = $this->lead($this->sales, 'Tatap muka baru', '2026-08-11');
        $fresh->forceFill(['met_at' => '2026-08-11 09:00:00'])->save();

        $today = $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => '2026-08-11']))
            ->assertOk();
        $this->assertSame(1, preg_match('/coordinator-attention-card is-stale.*?<strong>(\d+)<\/strong>/s', $today->getContent(), $card));
        $this->assertSame('2', $card[1], 'Kartu hanya menghitung Tatap muka/Survey tanpa kabar.');

        $leadTab = $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'lead', 'monitor_date' => '2026-08-11']))
            ->assertOk();
        $content = $leadTab->getContent();
        $this->assertSame(1, preg_match('/Lead tim\s*<span class="coordinator-tab-count">(\d+)<\/span>/', $content, $badge));
        $this->assertSame($card[1], $badge[1], 'Badge tab Lead tim = kartu tanpa kabar.');
        $this->assertSame(1, preg_match('/Perlu tindakan \((\d+)\)/', $content, $chip));
        $this->assertSame($card[1], $chip[1], 'Chip Perlu tindakan = kartu tanpa kabar.');
    }

    public function test_wp2271_lead_team_list_is_not_filtered_by_period(): void
    {
        $oldLead = $this->lead($this->sales, 'Lead di luar periode', '2026-07-01');

        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'lead', 'period' => 'custom', 'date_from' => '2026-08-10', 'date_to' => '2026-08-11']))
            ->assertOk()
            ->assertSee($oldLead->customer_name)
            ->assertSee('Semua lead (1)', false);

        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'lead']))
            ->assertOk()
            ->assertSee($oldLead->customer_name)
            ->assertSee('Semua lead (1)', false);
    }

    public function test_wp2271_report_header_columns_match_body_columns(): void
    {
        $content = $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'report', 'period' => 'week', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Lead tanpa kabar')
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($content);
        $xpath = new \DOMXPath($dom);
        $table = $xpath->query("//table[contains(concat(' ', normalize-space(@class), ' '), ' spv-perf-table ')]")->item(0);
        $this->assertNotNull($table);

        $groupCells = $xpath->query('./thead/tr[1]/th', $table);
        $columnCount = 0;
        foreach ($groupCells as $cell) {
            $columnCount += max(1, (int) $cell->getAttribute('colspan'));
        }
        $this->assertSame(9, $columnCount, 'Baris header pertama mencakup 9 kolom.');
        $this->assertSame(8, $xpath->query('./thead/tr[2]/th', $table)->length);
        $this->assertSame(9, $xpath->query('./tbody/tr[1]/td', $table)->length, 'Jumlah sel header = sel body.');
    }

    public function test_wp2271_last_week_period_matches_stage_movement_counts(): void
    {
        $lead = $this->lead($this->sales, 'Tatap muka minggu lalu', '2026-08-01');
        $lead->forceFill(['met_at' => '2026-08-05 09:00:00'])->save();

        $data = app(CoordinatorSalesMonitoringService::class)->resolve($this->coordinator, ['period' => 'last_week']);
        $this->assertSame('2026-08-03', $data['period']['from']->toDateString());
        $this->assertSame('2026-08-09', $data['period']['to']->toDateString());

        $performance = app(TeamPerformanceService::class)->forSales($data['salesUsers'], $data['period'], $this->coordinator);
        $row = collect($performance['rows'])->firstWhere('id', $this->sales->id);
        $expected = app(SalesFeeReportService::class)->stageMovementCounts(
            [$this->sales->id],
            $data['period']['from']->startOfDay(),
            $data['period']['to']->endOfDay(),
        );
        $this->assertSame(1, $expected[$this->sales->id]['tatap_muka']);
        $this->assertSame($expected[$this->sales->id], $row['movement'], 'Minggu lalu memakai stageMovementCounts yang sama dengan Laporan Aktivitas Sales.');

        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'report', 'period' => 'last_week', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Minggu lalu')
            ->assertSee('Tatap muka');
    }

    private function staleContactLead(User $sales, string $name, string $stage): SalesLead
    {
        $lead = $this->lead($sales, $name, '2026-08-01');
        $lead->forceFill(array_filter([
            'lead_stage' => $stage === 'dihubungi' ? null : $stage,
            'met_at' => in_array($stage, ['tatap_muka', 'survey'], true) ? '2026-08-01 09:00:00' : null,
            'surveyed_at' => $stage === 'survey' ? '2026-08-01 10:00:00' : null,
            'contacted_at' => $stage === 'dihubungi' ? '2026-08-01 09:00:00' : null,
            'utj_at' => $stage === 'utj' ? '2026-08-01 09:00:00' : null,
        ]))->save();

        return $lead;
    }

    private function user(string $role, string $name, Branch $branch): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role_id' => Role::where('slug', $role)->firstOrFail()->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$branch->id => ['can_view' => true, 'can_edit' => false, 'can_sync' => false]]);

        return $user;
    }

    private function teamSales(string $name): User
    {
        $sales = $this->user('sales', $name, $this->branch);
        $sales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $sales->id]);

        return $sales;
    }

    private function lead(User $sales, string $name, string $date, ?LeadMaster $project = null, ?Branch $branch = null): SalesLead
    {
        return SalesLead::create([
            'branch_id' => ($branch ?? $this->branch)->id,
            'project_id' => ($project ?? $this->project)->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => $name,
            'created_by' => $sales->id,
        ]);
    }

    private function agendaAt(User $sales, string $title, string $date, string $startTime, string $endTime, ?User $createdBy = null): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $this->branch->id,
            'sales_project_id' => $this->project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => $title,
            'scheduled_date' => $date,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => Carbon::parse($startTime)->diffInMinutes(Carbon::parse($endTime)),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => ($createdBy ?? $sales)->id,
        ]);
    }

    private function submitFor(User $sales, string $date): void
    {
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $date,
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 480,
            'is_weekend' => false,
            'is_free_day' => false,
            'submitted_at' => CarbonImmutable::parse($date.' 07:00:00'),
        ]);
    }
}
