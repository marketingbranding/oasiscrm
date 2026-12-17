<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\LeadAttentionService;
use App\Services\SalesFeeReportService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BranchManagerPocketbookWp228Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $outsideBranch;

    private LeadMaster $project;

    private LeadMaster $secondProject;

    private LeadMaster $outsideProject;

    private User $branchManager;

    private User $supervisor;

    private User $coordinator;

    private User $sales;

    private User $secondCoordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->outsideBranch = Branch::create(['name' => 'Luar', 'code' => 'LUA', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->secondProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Kedua', 'is_active' => true]);
        $this->outsideProject = LeadMaster::create(['branch_id' => $this->outsideBranch->id, 'project_name' => 'Proyek Luar', 'is_active' => true]);

        $this->branchManager = $this->user('branch_manager', 'Branch Manager Solo', $this->branch);
        $this->supervisor = $this->user('supervisor', 'SPV Solo', $this->branch, $this->branchManager);
        $this->coordinator = $this->user('sales_coordinator', 'Koordinator Solo', $this->branch, $this->supervisor);
        $this->secondCoordinator = $this->user('sales_coordinator', 'Koordinator Kedua', $this->branch, $this->supervisor);
        $this->sales = $this->salesUser('Sales Solo', $this->coordinator, $this->project);
        $this->salesUser('Sales Kedua', $this->secondCoordinator, $this->secondProject);
        $this->salesUser('Sales Luar', null, $this->outsideProject, $this->outsideBranch);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp228_branch_manager_lands_on_buku_saku_cabang_read_only_frame(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.branch-manager-pocketbook')
            ->assertSee('Buku Saku Cabang')
            ->assertSee('Buku Saku Sales, hanya lihat · Solo')
            ->assertSee('Ringkasan cabang')
            ->assertSee('Hari ini')
            ->assertSee('Kinerja periode')
            ->assertSee('Semua proyek')
            ->assertSee('Proyek Solo')
            ->assertSee('Proyek Kedua')
            ->assertDontSee('Proyek Luar')
            ->assertDontSee('+ Kegiatan untuk sales')
            ->assertDontSee('Ingatkan')
            ->assertDontSee('Minta ubah')
            ->assertDontSee('+ Lead untuk tim');
    }

    public function test_wp228_other_roles_keep_their_own_workspace(): void
    {
        $sales = $this->sales;
        app(SalesPocketbookOnboardingService::class)->skip($sales);
        $manager = $this->user('manager', 'Manager Pusat', $this->branch);

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.sales-agenda');
        $this->actingAs($this->coordinator)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.coordinator-leads');
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.supervisor-monitoring');
        $this->actingAs($manager)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.index');
    }

    public function test_wp228_project_filter_must_stay_inside_branch_manager_scope(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'project_id' => $this->project->id]))
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.branch-manager-pocketbook');

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'report', 'project_id' => $this->outsideProject->id]))
            ->assertForbidden();

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['project_id' => $this->outsideProject->id]))
            ->assertForbidden();
    }

    public function test_wp228_branch_manager_cannot_use_coordinator_and_sales_actions(): void
    {
        $agenda = ContentItem::create([
            'branch_id' => $this->branch->id,
            'sales_project_id' => $this->project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Kunjungan',
            'scheduled_date' => now()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'planned',
            'owner_user_id' => $this->sales->id,
            'created_by' => $this->sales->id,
        ]);

        $this->actingAs($this->branchManager)->post(route('coordinator-agenda-reminders.store'), [
            'sales_ids' => [$this->sales->id],
            'reason' => 'plan',
            'notes' => 'Ingatkan',
            'reminder_date' => now()->toDateString(),
        ])->assertForbidden();

        $this->actingAs($this->branchManager)->post(route('coordinator-agendas.change-request', $agenda), [
            'reason' => 'Ubah jam',
        ])->assertForbidden();

        $this->actingAs($this->branchManager)->post(route('sales-agendas.store'), [
            'owner_user_id' => $this->sales->id,
            'title' => 'Kegiatan baru',
            'scheduled_date' => now()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '11:00',
        ])->assertForbidden();
    }

    public function test_wp228_today_grouped_by_project_and_panel_without_actions(): void
    {
        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'today']))
            ->assertOk()
            ->assertSee('Proyek Solo · 0 dari 1 kirim')
            ->assertSee('Proyek Kedua · 0 dari 1 kirim')
            ->assertSee('Koordinator Solo')
            ->assertSee('Sales Solo')
            ->assertDontSee('Ingatkan')
            ->assertDontSee('+ Kegiatan');

        $panel = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'detail_sales_id' => $this->sales->id]), ['X-Spv-Panel' => '1']);
        $panel->assertOk()->assertDontSee('id="crm-sidebar"', false);
    }

    public function test_wp2361_break_note_shows_in_branch_manager_panel_from_limit_date_only(): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'sales_agenda.break_excluded_from'],
            ['value' => json_encode('2026-12-14'), 'group' => 'sales_agenda', 'updated_at' => now()],
        );
        app(AppSettingResolver::class)->forget('sales_agenda.break_excluded_from');

        $this->actingAs($this->branchManager)->get(route('sales-pocketbook.index', [
            'tab' => 'today', 'detail_sales_id' => $this->sales->id, 'monitor_date' => '2026-12-14',
        ]), ['X-Spv-Panel' => '1'])
            ->assertOk()
            ->assertSee('Jam istirahat 12.00–13.00 tidak dihitung.');

        DB::table('app_settings')->updateOrInsert(
            ['key' => 'sales_agenda.break_excluded_from'],
            ['value' => json_encode('2026-12-15'), 'group' => 'sales_agenda', 'updated_at' => now()],
        );
        app(AppSettingResolver::class)->forget('sales_agenda.break_excluded_from');

        $this->actingAs($this->branchManager)->get(route('sales-pocketbook.index', [
            'tab' => 'today', 'detail_sales_id' => $this->sales->id, 'monitor_date' => '2026-12-14',
        ]), ['X-Spv-Panel' => '1'])
            ->assertOk()
            ->assertDontSee('Jam istirahat 12.00–13.00 tidak dihitung.');
    }

    public function test_wp228_report_groups_by_project_without_changing_other_team_tables(): void
    {
        $this->lead($this->sales, 'Lead Minggu Ini', '2026-12-14');

        $bm = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'report']))
            ->assertOk()
            ->assertSee('bm-perf-subtotal', false)
            ->assertSee('Proyek Solo')
            ->assertSee('Proyek Kedua')
            ->assertSee('1 koordinator');

        $perfRows = collect($bm->viewData('performanceRows'));
        $this->assertGreaterThan(0, $perfRows->count());
        $this->assertTrue($perfRows->every(fn (array $row): bool => filled($row['project_name'] ?? null)));
        $this->assertSame(
            $perfRows->pluck('project_name')->unique()->count(),
            substr_count($bm->getContent(), 'class="bm-perf-subtotal"')
        );

        $soloRows = $perfRows->where('project_name', 'Proyek Solo');
        $bm->assertSee($soloRows->sum('submitted_days').'/'.$soloRows->sum('workdays').' hari')
            ->assertSee($soloRows->sum('new_leads').'</td>', false);

        $spv = $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', ['view' => 'kinerja', 'period' => 'week']))
            ->assertOk();
        $spv->assertSee('<small>Koordinator Solo</small>', false)
            ->assertDontSee('bm-perf-subtotal', false);

        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index', ['tab' => 'report']))
            ->assertOk()
            ->assertSee('<small>Solo</small>', false)
            ->assertDontSee('bm-perf-subtotal', false);
    }

    public function test_wp228_summary_project_stale_and_funnel_match_existing_services(): void
    {
        $stale = $this->lead($this->sales, 'Lead Tanpa Kabar', '2026-12-02');
        $stale->forceFill(['lead_stage' => 'tatap_muka', 'met_at' => CarbonImmutable::now()->subDays(60)])->save();
        $moved = $this->lead($this->sales, 'Lead UTJ', '2026-12-03');
        $moved->forceFill(['lead_stage' => 'utj', 'utj_at' => '2026-12-05 09:00:00'])->save();
        $secondUser = $this->salesUser('Sales Ketiga', $this->secondCoordinator, $this->secondProject);
        $this->lead($secondUser, 'Lead Kedua', '2026-12-04', $this->secondProject);

        SalesLeadTarget::create([
            'sales_user_id' => $this->sales->id,
            'period_year' => 2026,
            'period_month' => 12,
            'target_month' => '2026-12-01',
            'lead_target' => 20,
        ]);
        SalesLeadTarget::create([
            'sales_user_id' => $secondUser->id,
            'period_year' => 2026,
            'period_month' => 12,
            'target_month' => '2026-12-01',
            'lead_target' => 10,
        ]);

        $response = $this->actingAs($this->branchManager)->get(route('sales-pocketbook.index'))->assertOk();
        $summary = $response->viewData('summary');

        $projectCard = collect($summary['projects'])->firstWhere('id', $this->project->id);
        $expectedStale = app(LeadAttentionService::class)->contactStaleLeads(
            SalesLead::query()
                ->whereIn('sales_user_id', [$this->sales->id])
                ->whereIn('project_id', [$this->project->id])
                ->activeForLeadViews()
        )->count();
        $this->assertSame($expectedStale, $projectCard['stale_count']);
        $this->assertSame(1, $projectCard['stale_count']);

        $expectedMovement = app(SalesFeeReportService::class)->stageMovementCounts(
            [$this->sales->id],
            CarbonImmutable::parse('2026-12-01')->startOfDay(),
            CarbonImmutable::parse('2026-12-31')->endOfDay(),
            $this->branch->id,
            [$this->project->id],
        );
        $this->assertSame($expectedMovement[$this->sales->id]['utj'], $projectCard['movement']['utj']);

        $this->assertSame(20, $projectCard['target']);
        $this->assertSame(2, $projectCard['lead_count']);
        $secondCard = collect($summary['projects'])->firstWhere('id', $this->secondProject->id);
        $this->assertSame(10, $secondCard['target']);
        $this->assertSame(1, $secondCard['lead_count']);

        $this->assertSame(30, $summary['branch']['target']);
        $this->assertSame(3, $summary['branch']['lead_count']);
        $this->assertSame(1, $summary['branch']['utj_count']);

        $response->assertSee('Corong lead Desember')
            ->assertSee('Perlu keputusan BM')
            ->assertSee('Proyek Solo')
            ->assertSee('Proyek Kedua')
            ->assertSee('dari target 20');
    }

    public function test_wp228_summary_decisions_put_red_projects_without_coordinator_first(): void
    {
        $thirdProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Tanpa Koordinator', 'is_active' => true]);
        $direct = $this->user('sales', 'Sales Tanpa Koordinator', $this->branch, $this->supervisor);
        $direct->assignedProjects()->attach($thirdProject, ['is_primary' => true, 'is_active' => true]);
        SalesLeadTarget::create([
            'sales_user_id' => $direct->id,
            'period_year' => 2026,
            'period_month' => 12,
            'target_month' => '2026-12-01',
            'lead_target' => 5,
        ]);

        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk();
        $summary = $response->viewData('summary');

        $decisions = $summary['decisions'];
        $this->assertNotEmpty($decisions);
        $this->assertSame('red', $decisions[0]['tone']);
        $response->assertSee('Koordinator belum ada · 1 sales langsung ke SPV');
        $this->assertTrue(collect($decisions)->contains(fn (array $item): bool => str_contains($item['title'], 'belum ditetapkan')));
        $this->assertTrue(collect($summary['supervisors'])->contains(fn (array $box): bool => $box['name'] === 'SPV Solo'));
    }

    public function test_wp2281_bm_sees_all_branch_sales_without_supervisor_chain(): void
    {
        $orphan = $this->salesUser('Sales Tanpa Atasan', null, $this->secondProject);

        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk();
        $summary = $response->viewData('summary');
        $card = collect($summary['projects'])->firstWhere('id', $this->secondProject->id);
        $this->assertSame(2, $card['sales_count']);
        $this->assertTrue(collect($summary['projects'])->contains(fn (array $row): bool => in_array('Langsung ke BM', $row['coordinators'], true)) === false);
        $response->assertDontSee('Sales Luar');

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'today']))
            ->assertOk()
            ->assertSee('Sales Tanpa Atasan')
            ->assertSee('Langsung ke BM');

        $panel = $this->actingAs($this->branchManager)->get(
            route('sales-pocketbook.index', ['tab' => 'today', 'detail_sales_id' => $orphan->id, 'detail_tab' => 'lead']),
            ['X-Spv-Panel' => '1']
        );
        $panel->assertOk()->assertSee('Sales Tanpa Atasan');
    }

    public function test_wp2281_supervisor_and_coordinator_workspaces_keep_hierarchy(): void
    {
        $orphan = $this->salesUser('Sales Tanpa Atasan', null, $this->project);

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('SPV Solo');

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', ['view' => 'harian']))
            ->assertOk()
            ->assertSee('Sales Solo')
            ->assertDontSee('Sales Tanpa Atasan');

        $this->actingAs($this->coordinator)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('Sales Solo')
            ->assertDontSee($orphan->name);
    }

    public function test_wp2281_summary_groups_decisions_per_kind_and_skips_projects_without_sales(): void
    {
        $emptyProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Kosong', 'is_active' => true]);
        $noCoordinatorProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Tanpa Koordinator', 'is_active' => true]);
        $this->salesUser('Sales Tanpa Koordinator', null, $noCoordinatorProject);

        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk();
        $summary = $response->viewData('summary');

        $this->assertFalse(collect($summary['projects'])->contains('id', $emptyProject->id));
        $this->assertContains('Proyek Kosong', $summary['projects_without_sales']);

        $decisions = collect($summary['decisions']);
        $this->assertSame('red', $decisions[0]['tone']);
        $this->assertTrue($decisions->contains(fn (array $item): bool => $item['title'] === 'Proyek tanpa koordinator: Proyek Tanpa Koordinator'));
        $this->assertTrue($decisions->contains(
            fn (array $item): bool => str_starts_with($item['title'], 'Target lead Desember belum ditetapkan: ') && str_contains($item['title'], 'Proyek Tanpa Koordinator')
        ));
        $this->assertLessThanOrEqual(5, $summary['decision_count']);
        $this->assertSame($decisions->count(), $summary['decision_count']);

        $response->assertSee('Proyek tanpa sales aktif: Proyek Kosong')
            ->assertSee('Koordinator belum ada · 1 sales langsung ke BM')
            ->assertSee('Diatur pusat')
            ->assertSee('Jalur lapor: Sales → Koordinator → SPV → BM. Kalau koordinator kosong, sales lapor langsung ke SPV.');
    }

    public function test_wp2281_mobile_summary_uses_project_chips_and_bottom_nav(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('bm-project-chips-scroll', false)
            ->assertSee('bm-project-chip is-active', false)
            ->assertSee('Proyek Solo')
            ->assertSee('Proyek Kedua')
            ->assertSee('coordinator-bottom-nav', false)
            ->assertSee('Semua proyek');
    }

    public function test_wp2282_funnel_uses_project_colors_and_ratio_line(): void
    {
        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk();
        $summary = $response->viewData('summary');

        $this->assertSame(['Proyek Kedua', 'Proyek Solo'], array_column($summary['funnel_legend'], 'name'));
        $this->assertSame(['black', 'yellow'], array_column($summary['funnel_legend'], 'class'));

        $response->assertSee('Jumlah lead yang mencapai tiap tahap bulan ini, per proyek.')
            ->assertSee('Lead → UTJ: Proyek Kedua 0% · Proyek Solo 0%')
            ->assertDontSee('Target bulan ini diatur pusat');
    }

    public function test_wp2283_summary_matches_bm_desktop_board_structure(): void
    {
        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk();
        $summary = $response->viewData('summary');

        $solo = collect($summary['projects'])->firstWhere('id', $this->project->id);
        $this->assertSame([['name' => 'Koordinator Solo', 'sales_count' => 1]], $solo['coordinator_rows']);

        $spv = collect($summary['supervisors'])->firstWhere('name', 'SPV Solo');
        $this->assertSame(2, $spv['project_count']);

        $response->assertSee('bm-project-segments', false)
            ->assertSee('Lihat monitoring SPV')
            ->assertSee('Garis merah: hari ke-');
    }

    public function test_wp2282_inactive_sales_are_hidden_from_branch_manager(): void
    {
        $invited = $this->salesUser('Sales Diundang', $this->coordinator, $this->secondProject);
        $suspended = $this->salesUser('Sales Ditangguhkan', null, $this->secondProject);
        DB::table('users')->where('id', $invited->id)->update(['account_status' => 'invited', 'is_active' => true]);
        DB::table('users')->where('id', $suspended->id)->update(['account_status' => 'suspended', 'is_active' => true]);

        $response = $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertDontSee('Sales Diundang')
            ->assertDontSee('Sales Ditangguhkan');

        $card = collect($response->viewData('summary')['projects'])->firstWhere('id', $this->secondProject->id);
        $this->assertSame(1, $card['sales_count']);
    }

    private function lead(User $sales, string $name, string $date, ?LeadMaster $project = null): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $this->branch->id,
            'project_id' => ($project ?? $this->project)->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => $name,
            'created_by' => $sales->id,
        ]);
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

    private function salesUser(string $name, ?User $coordinator, LeadMaster $project, ?Branch $branch = null): User
    {
        $branch ??= $this->branch;
        $sales = $this->user('sales', $name, $branch);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        if ($coordinator) {
            SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        }

        return $sales;
    }
}
