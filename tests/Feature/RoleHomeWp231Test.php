<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Services\CoordinatorSalesMonitoringService;
use App\Services\RoleHomeService;
use App\Services\TeamDayMonitoringPresenter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleHomeWp231Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $outsideBranch;

    private LeadMaster $project;

    private LeadMaster $outsideProject;

    private User $branchManager;

    private User $supervisor;

    private User $coordinator;

    private User $sales;

    private User $secondSales;

    private User $directSales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-11 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->outsideBranch = Branch::create(['name' => 'Luar', 'code' => 'LUA', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->outsideProject = LeadMaster::create(['branch_id' => $this->outsideBranch->id, 'project_name' => 'Proyek Luar', 'is_active' => true]);

        $this->branchManager = $this->user('branch_manager', 'Branch Manager Solo', $this->branch);
        $this->supervisor = $this->user('supervisor', 'SPV Solo', $this->branch, $this->branchManager);
        $this->coordinator = $this->user('sales_coordinator', 'Koordinator Solo', $this->branch, $this->supervisor);
        $this->sales = $this->teamSales('Sales Tim');
        $this->secondSales = $this->teamSales('Sales Kedua');
        $this->directSales = $this->user('sales', 'Sales Langsung', $this->branch, $this->supervisor);
        $this->directSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp231_leader_roles_get_role_home_and_others_keep_old_dashboard(): void
    {
        foreach ([$this->coordinator, $this->supervisor, $this->branchManager] as $leader) {
            $this->actingAs($leader)->get(route('dashboard'))
                ->assertOk()
                ->assertViewIs('crm.dashboard-role');
        }

        $this->actingAs($this->sales)->get(route('dashboard'))->assertForbidden();

        $this->actingAs($this->user('staff', 'Staff Admin', $this->branch))->get(route('dashboard'))
            ->assertOk()
            ->assertViewIs('crm.dashboard');
    }

    public function test_wp231_coordinator_home_unsubmitted_count_matches_buku_saku_presenter(): void
    {
        $home = app(RoleHomeService::class)->for($this->coordinator);

        $groups = app(CoordinatorSalesMonitoringService::class)->teamGroupsFor($this->coordinator, []);
        $board = app(TeamDayMonitoringPresenter::class)->present(
            $this->coordinator,
            $groups,
            CarbonImmutable::parse('2026-08-11', config('app.timezone')),
            ['monitor_status' => 'all'],
        );
        $expected = collect($board['groups_all'])->flatMap(fn (array $group): mixed => $group['rows'])
            ->filter(fn (array $row): bool => $row['status'] === 'Belum kirim')->count();

        $task = collect($home['tasks'])->firstWhere('label', 'Ingatkan');
        $this->assertNotNull($task);
        $this->assertSame($expected, $task['count']);
        $this->assertGreaterThan(0, (int) $task['count']);
        $this->assertStringContainsString('tab=today', $task['url']);
        $this->assertSame('Buka Buku Saku Tim', $home['book_label']);
        $this->assertStringContainsString('tab=today', $home['book_url']);
    }

    public function test_wp231_queue_count_is_scoped_per_role(): void
    {
        $outsideCoordinator = $this->user('sales_coordinator', 'Koordinator Luar', $this->outsideBranch);
        $ownLead = $this->lead($this->sales, 'Lead Antrean Sendiri');
        $unassignedLead = $this->lead($this->secondSales, 'Lead Antrean Tanpa Koordinator');
        $foreignLead = $this->lead($this->sales, 'Lead Antrean Luar', $this->outsideProject, $this->outsideBranch);

        SalesLeadUnownedQueue::create(['sales_lead_id' => $ownLead->id, 'queue_coordinator_user_id' => $this->coordinator->id, 'status' => 'open']);
        SalesLeadUnownedQueue::create(['sales_lead_id' => $unassignedLead->id, 'queue_coordinator_user_id' => null, 'status' => 'open']);
        SalesLeadUnownedQueue::create(['sales_lead_id' => $foreignLead->id, 'queue_coordinator_user_id' => $outsideCoordinator->id, 'status' => 'open']);

        $service = app(RoleHomeService::class);
        $this->assertSame(1, $service->for($this->coordinator)['queue']['count']);
        $this->assertSame(2, $service->for($this->supervisor)['queue']['count']);
        $this->assertSame(2, $service->for($this->branchManager)['queue']['count']);
    }

    public function test_wp231_supervisor_home_mentions_direct_sales_and_bm_home_has_month_summary(): void
    {
        $service = app(RoleHomeService::class);

        $spvHome = $service->for($this->supervisor);
        $this->assertStringContainsString('Anda yang mengingatkan', $spvHome['headline']);
        $this->assertSame('Buka Monitoring Tim', $spvHome['book_label']);
        $this->assertArrayHasKey('rows', $spvHome['summary']);
        $this->assertCount(3, $spvHome['summary']['rows']);

        $bmHome = $service->for($this->branchManager);
        $this->assertSame('Buka Buku Saku Cabang', $bmHome['book_label']);
        $this->assertLessThanOrEqual(4, count($bmHome['tasks']));
        $this->assertCount(3, $bmHome['summary']['rows']);
        $this->assertSame('Lead bulan ini', $bmHome['summary']['rows'][0]['label']);
    }

    public function test_wp231_unowned_queue_page_is_scoped_for_supervisor_and_branch_manager(): void
    {
        $ownLead = $this->lead($this->sales, 'Lead Antrean Halaman');
        SalesLeadUnownedQueue::create(['sales_lead_id' => $ownLead->id, 'queue_coordinator_user_id' => $this->coordinator->id, 'status' => 'open']);

        $this->actingAs($this->supervisor)->get(route('sales-leads.unowned-queue'))
            ->assertOk()
            ->assertSee('Lead Antrean Halaman');

        $this->actingAs($this->branchManager)->get(route('sales-leads.unowned-queue'))
            ->assertOk()
            ->assertSee('Lead Antrean Halaman');

        $this->actingAs($this->sales)->get(route('sales-leads.unowned-queue'))->assertForbidden();
    }

    public function test_wp231_role_home_page_shows_hero_tasks_queue_and_summary(): void
    {
        $this->actingAs($this->coordinator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Koordinator &middot; Solo &middot; 2 sales', false)
            ->assertSee('Pagi, Koordinator')
            ->assertSee('Hari ini, Selasa, 11 Agustus 2026')
            ->assertSee('Buka Buku Saku Tim')
            ->assertSee('Yang perlu dikerjakan')
            ->assertSee('Sales belum kirim rencana hari ini')
            ->assertSee('Antrean Lead')
            ->assertSee('Buka Antrean Lead')
            ->assertSee('Hari kirim (minggu ini)')
            ->assertSee('Rincian di tab Laporan');

        $this->actingAs($this->branchManager)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('BM &middot; Solo &middot;', false)
            ->assertSee('Buka Buku Saku Cabang')
            ->assertSee('Lead bulan ini')
            ->assertSee('Rasio Lead → UTJ')
            ->assertSee('Disiplin rencana');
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

    private function teamSales(string $name): User
    {
        $sales = $this->user('sales', $name, $this->branch);
        $sales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $sales->id]);

        return $sales;
    }

    private function lead(User $sales, string $name, ?LeadMaster $project = null, ?Branch $branch = null): SalesLead
    {
        return SalesLead::create([
            'branch_id' => ($branch ?? $this->branch)->id,
            'project_id' => ($project ?? $this->project)->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-08-11',
            'customer_name' => $name,
            'created_by' => $sales->id,
        ]);
    }
}
