<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\OrganizationAssignment;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadStageHistory;
use App\Models\SalesLeadStatusHistory;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\CrmAuthorizationService;
use App\Services\OrganizationScopeService;
use App\Services\SalesFeeReportService;
use App\Services\SalesPocketbookOnboardingService;
use App\Services\SupervisorSalesMonitoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SupervisorSalesPocketbookTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $outsideBranch;

    private LeadMaster $project;

    private LeadMaster $outsideProject;

    private User $supervisor;

    private User $otherSupervisor;

    private User $coordinatorA;

    private User $coordinatorB;

    private User $otherCoordinator;

    private User $sales1;

    private User $sales2;

    private User $sales3;

    private User $outsideSales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-10 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->outsideBranch = Branch::create(['name' => 'Luar', 'code' => 'LUA', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->outsideProject = LeadMaster::create(['branch_id' => $this->outsideBranch->id, 'project_name' => 'Proyek Luar', 'is_active' => true]);
        $this->supervisor = $this->user('supervisor', 'SPV A', $this->branch);
        $this->otherSupervisor = $this->user('supervisor', 'SPV B', $this->outsideBranch);
        $this->coordinatorA = $this->user('sales_coordinator', 'Koordinator A', $this->branch, $this->supervisor);
        $this->coordinatorB = $this->user('sales_coordinator', 'Koordinator B', $this->branch, $this->supervisor);
        $this->otherCoordinator = $this->user('sales_coordinator', 'Koordinator SPV B', $this->outsideBranch, $this->otherSupervisor);
        $this->sales1 = $this->user('sales', 'Sales 1', $this->branch, $this->coordinatorA);
        $this->sales2 = $this->user('sales', 'Sales 2', $this->branch, $this->coordinatorA);
        $this->sales3 = $this->user('sales', 'Sales 3', $this->branch, $this->coordinatorB);
        $this->outsideSales = $this->user('sales', 'Sales Luar', $this->outsideBranch, $this->otherCoordinator);
        foreach ([$this->sales1, $this->sales2, $this->sales3] as $sales) {
            $sales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        }
        $this->outsideSales->assignedProjects()->attach($this->outsideProject, ['is_primary' => true, 'is_active' => true]);

        foreach ([[$this->coordinatorA, $this->sales1], [$this->coordinatorA, $this->sales2], [$this->coordinatorB, $this->sales3], [$this->otherCoordinator, $this->outsideSales]] as [$coordinator, $sales]) {
            SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        }
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinatorB->id, 'sales_user_id' => $this->sales1->id]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinatorA->id, 'sales_user_id' => $this->sales3->id, 'is_active' => false, 'ended_at' => today()->subDay()]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_shared_route_dispatches_by_primary_role_and_supplemental_supervisor_does_not_escalate(): void
    {
        $sales = $this->sales1;
        $coordinator = $this->coordinatorA;
        $supplemental = $this->user('sales', 'Sales Supplemental SPV', $this->branch);
        $supplemental->roles()->attach(Role::where('slug', 'supervisor')->firstOrFail());

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.sales-agenda');
        $this->actingAs($coordinator)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.coordinator-leads');
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.supervisor-monitoring');
        $this->actingAs($supplemental)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.sales-agenda');
    }

    public function test_wp41b_monitoring_theme_is_gated_for_supervisor(): void
    {
        $this->setThemeFlag(['mode' => 'all', 'branch_ids' => []]);

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10']))
            ->assertOk()
            ->assertSee('data-tinta-screen="monitoring-tim"', false)
            ->assertSee('Monitoring tim')
            ->assertSee('sales_id='.$this->sales1->id, false);

        $this->setThemeFlag(null);

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertDontSee('data-tinta-screen="monitoring-tim"', false);
    }

    public function test_coordinator_today_tab_renders_the_team_dashboard_contract(): void
    {
        // WP-2.27: tab Hari ini memakai penggaris bersama SPV dan kartu
        // "Perlu tindakan", bukan dashboard ringkasan lama.
        $this->actingAs($this->coordinatorA)
            ->get(route('sales-pocketbook.index', ['tab' => 'today']))
            ->assertOk()
            ->assertDontSee('coordinator-mobile-header', false)
            ->assertSeeText('Buku Saku Tim')
            ->assertSeeText('Perlu tindakan')
            ->assertSee('spv-ruler-head-scale', false)
            ->assertSeeText('Sales 1')
            ->assertSeeText('Belum kirim');
    }

    public function test_graph_mode_monitoring_preserves_direct_sales_contract(): void
    {
        config([
            'app.env' => 'testing',
            'organization.graph_mode' => 'graph',
            'organization.graph_user_ids' => '',
            'organization.graph_branch_ids' => '',
        ]);

        $data = $this->resolve(['period' => 'today']);

        $this->assertArrayHasKey('salesRows', $data);
        $this->assertArrayNotHasKey('direct_sales_ids', $data);
        $this->assertCount(0, $data['salesRows']);
    }

    public function test_br50_direct_sales_monitoring_filter_and_exports_use_virtual_spv_label(): void
    {
        $directSales = $this->user('sales', 'Sales Langsung', $this->branch, $this->supervisor);
        $directSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        $lead = $this->lead($directSales, 'LEAD_LANGSUNG', '2026-08-10', 'synced');
        $agenda = $this->agenda($directSales, 'AGENDA_LANGSUNG', '2026-08-10');

        $screen = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'today', 'coordinator_id' => 'direct']));
        $screen->assertOk()->assertSee('Langsung di bawah SPV')->assertSee($directSales->name)->assertDontSee($this->sales1->name);
        $this->assertSame(0, $this->resolve(['period' => 'today', 'coordinator_id' => 'direct'])['kpi']['coordinator_count']);

        foreach ([
            'sales-pocketbook.supervisor-monitoring.lead-export' => $lead->customer_name,
            'sales-pocketbook.supervisor-monitoring.agenda-export' => $agenda->title,
        ] as $route => $expected) {
            $response = $this->actingAs($this->supervisor)->get(route($route, ['period' => 'today', 'coordinator_id' => 'direct']))->assertOk();
            $path = $response->baseResponse->getFile()->getPathname();
            $values = collect(IOFactory::load($path)->getActiveSheet()->toArray())->flatten()->implode('|');
            $this->assertStringContainsString('Langsung di bawah SPV', $values);
            $this->assertStringContainsString($expected, $values);
            @unlink($path);
        }
    }

    public function test_br50_branch_filter_is_preserved_in_monitoring_links_and_exports(): void
    {
        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'period' => 'today',
            'branch_id' => $this->branch->id,
        ]));

        $response->assertOk()->assertSee('branch_id='.$this->branch->id, false);

        foreach (['lead-export', 'agenda-export'] as $route) {
            $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.'.$route, [
                'period' => 'today',
                'branch_id' => $this->branch->id,
            ]))->assertOk();
            @unlink($response->baseResponse->getFile()->getPathname());
        }
    }

    public function test_team_uses_current_direct_hierarchy_access_and_unique_mappings(): void
    {
        $this->assertContains($this->project->id, app(OrganizationScopeService::class)->projectIds($this->supervisor, 'sales_pocketbook', 'view'));
        $data = app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, ['period' => 'today'], false);

        $this->assertSame([$this->coordinatorA->id, $this->coordinatorB->id], $data['coordinators']->pluck('id')->sort()->values()->all());
        $this->assertSame([$this->sales1->id, $this->sales2->id, $this->sales3->id], $data['salesUsers']->pluck('id')->sort()->values()->all());
        $this->assertCount(3, $data['salesRows']);
        $this->assertSame(['Koordinator A', 'Koordinator B'], $data['coordinatorNamesBySalesId'][$this->sales1->id]);
        $this->assertArrayNotHasKey($this->outsideSales->id, $data['coordinatorNamesBySalesId']);
    }

    public function test_canonical_team_people_outside_workspace_scope_are_hidden(): void
    {
        $outsideCoordinator = $this->user('sales_coordinator', 'Koordinator Hierarki Luar', $this->outsideBranch, $this->supervisor);
        $outsideHierarchySales = $this->user('sales', 'Sales Hierarki Luar', $this->outsideBranch);
        SalesCoordinatorSales::create(['coordinator_user_id' => $outsideCoordinator->id, 'sales_user_id' => $outsideHierarchySales->id]);
        $this->lead($outsideHierarchySales, 'LEAD_OUTSIDE_SCOPE', '2026-08-10', 'synced');

        $data = $this->resolve([]);

        $this->assertNotContains($outsideCoordinator->id, $data['coordinators']->pluck('id'));
        $this->assertNotContains($outsideHierarchySales->id, $data['salesUsers']->pluck('id'));
        $this->assertNull($data['salesRows']->firstWhere('id', $outsideHierarchySales->id));
    }

    public function test_supervisor_hierarchy_excludes_sales_assigned_only_to_an_outside_project(): void
    {
        $outsideProjectSales = $this->user('sales', 'Sales Proyek Lain', $this->branch, $this->coordinatorA);
        $outsideProjectSales->assignedProjects()->attach($this->outsideProject, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $outsideProjectSales->id,
        ]);

        $data = $this->resolve([]);

        $this->assertNotContains($outsideProjectSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertArrayNotHasKey($outsideProjectSales->id, $data['coordinatorNamesBySalesId']);
    }

    public function test_supervisor_excludes_same_branch_sales_assigned_only_to_unrelated_project_from_monitoring_export_and_detail(): void
    {
        $unrelatedProject = LeadMaster::create([
            'branch_id' => $this->branch->id,
            'project_name' => 'Proyek Solo Tidak Terkait',
            'is_active' => true,
        ]);
        $unrelatedSales = $this->user('sales', 'Sales Proyek Solo Lain', $this->branch, $this->coordinatorA);
        $unrelatedSales->assignedProjects()->attach($unrelatedProject, ['is_primary' => true, 'is_active' => true]);
        $unrelatedCoordinator = $this->user('sales_coordinator', 'Koordinator Proyek Solo Lain', $this->branch, $this->supervisor);
        $unrelatedCoordinator->assignedProjects()->attach($unrelatedProject, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $unrelatedSales->id,
        ]);
        $unrelatedLead = $this->lead($unrelatedSales, 'LEAD_PROYEK_SOLO_LAIN', '2026-08-10', 'synced');
        $unrelatedLead->update(['project_id' => $unrelatedProject->id]);

        $organizationScope = $this->mock(OrganizationScopeService::class);
        $organizationScope->shouldReceive('branchIds')->andReturn([$this->branch->id]);
        $organizationScope->shouldReceive('projectIds')->andReturn([$this->project->id]);
        $organizationScope->shouldReceive('hasScope')->andReturn(true);

        $data = app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, ['period' => 'today'], false);

        $this->assertNotContains($unrelatedSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertNotContains($unrelatedCoordinator->id, $data['coordinators']->pluck('id')->all());
        $this->assertNotContains($unrelatedLead->id, $data['leads']->pluck('id')->all());

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', ['period' => 'today']));
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $values = collect($sheet->toArray())->flatten()->implode('|');

        $this->assertStringNotContainsString($unrelatedLead->customer_name, $values);
        @unlink($path);

        $this->actingAs($this->supervisor)
            ->get(route('sales-leads.show', $unrelatedLead))
            ->assertForbidden();
    }

    public function test_supervisor_cannot_view_a_lead_with_a_forged_workspace_combination(): void
    {
        $outsideProjectSales = $this->user('sales', 'Sales Proyek Lain', $this->branch, $this->coordinatorA);
        $outsideProjectSales->assignedProjects()->attach($this->outsideProject, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $outsideProjectSales->id,
        ]);
        $forgedLead = $this->lead($outsideProjectSales, 'LEAD_FORGED_WORKSPACE', '2026-08-10', 'synced');

        $this->actingAs($this->supervisor)
            ->get(route('sales-leads.show', $forgedLead))
            ->assertForbidden();
    }

    public function test_forged_coordinator_and_sales_filters_return_403(): void
    {
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['coordinator_id' => $this->otherCoordinator->id]))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['sales_id' => $this->outsideSales->id]))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['coordinator_id' => $this->coordinatorA->id, 'sales_id' => $this->sales3->id]))->assertForbidden();
    }

    public function test_supervisor_cannot_open_same_branch_lead_owned_by_unrelated_sales(): void
    {
        $unrelatedSales = $this->user('sales', 'Sales Tidak Terkait', $this->branch);
        $unrelatedSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        $lead = $this->lead($unrelatedSales, 'LEAD_UNRELATED_OWNER', '2026-08-10', 'synced');

        $this->actingAs($this->supervisor)
            ->get(route('sales-leads.show', $lead))
            ->assertForbidden();
    }

    public function test_supervisor_generic_lead_query_matches_team_and_workspace_scope(): void
    {
        $unrelatedSales = $this->user('sales', 'Sales Bukan Tim', $this->branch);
        $unrelatedSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        $unrelatedOwnerLead = $this->lead($unrelatedSales, 'LEAD_QUERY_OWNER_LAIN', '2026-08-10', 'synced');

        $unrelatedProject = LeadMaster::create([
            'branch_id' => $this->branch->id,
            'project_name' => 'Proyek Query Tidak Diizinkan',
            'is_active' => true,
        ]);
        $unrelatedProjectLead = $this->lead($this->sales1, 'LEAD_QUERY_PROYEK_LAIN', '2026-08-10', 'synced');
        $unrelatedProjectLead->update(['project_id' => $unrelatedProject->id]);
        $allowedLead = $this->lead($this->sales1, 'LEAD_QUERY_DIIZINKAN', '2026-08-10', 'synced');

        $visibleIds = SalesLead::query()->visibleTo($this->supervisor)->pluck('id')->all();

        $this->assertContains($allowedLead->id, $visibleIds);
        $this->assertNotContains($unrelatedOwnerLead->id, $visibleIds);
        $this->assertNotContains($unrelatedProjectLead->id, $visibleIds);

        $authorization = app(CrmAuthorizationService::class);

        $this->assertTrue($authorization->allowsRecord(
            $this->supervisor,
            'sales_pocketbook',
            'view',
            (int) $allowedLead->branch_id,
            (int) $allowedLead->project_id,
            (int) $allowedLead->sales_user_id,
        ));
        $this->assertFalse($authorization->allowsRecord(
            $this->supervisor,
            'sales_pocketbook',
            'view',
            (int) $unrelatedOwnerLead->branch_id,
            (int) $unrelatedOwnerLead->project_id,
            (int) $unrelatedOwnerLead->sales_user_id,
        ));
        $this->assertFalse($authorization->allowsRecord(
            $this->supervisor,
            'sales_pocketbook',
            'view',
            (int) $unrelatedProjectLead->branch_id,
            (int) $unrelatedProjectLead->project_id,
            (int) $unrelatedProjectLead->sales_user_id,
        ));
    }

    public function test_supervisor_generic_lead_query_excludes_unmapped_active_reporting_descendant(): void
    {
        $unmappedSales = $this->user('sales', 'Sales Belum Terpetakan', $this->branch, $this->coordinatorA);
        $unmappedSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        $unmappedLead = $this->lead($unmappedSales, 'LEAD_QUERY_SALES_TANPA_PETA', '2026-08-10', 'synced');
        $mappedLead = $this->lead($this->sales1, 'LEAD_QUERY_SALES_TERPETAKAN', '2026-08-10', 'synced');

        $visibleIds = SalesLead::query()->visibleTo($this->supervisor)->pluck('id')->all();

        $this->assertContains($mappedLead->id, $visibleIds);
        $this->assertNotContains($unmappedLead->id, $visibleIds);
    }

    public function test_supervisor_with_empty_project_scope_cannot_view_a_team_lead_in_an_accessible_branch_project(): void
    {
        $emptyScopeSupervisor = $this->user('supervisor', 'SPV Tanpa Proyek', $this->branch);
        $coordinator = $this->user('sales_coordinator', 'Koordinator Tanpa Proyek', $this->branch, $emptyScopeSupervisor);
        $sales = $this->user('sales', 'Sales Tanpa Proyek', $this->branch, $coordinator);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
        ]);
        $lead = $this->lead($sales, 'LEAD_SCOPE_PROYEK_KOSONG', '2026-08-10', 'synced');

        $this->assertSame([], app(OrganizationScopeService::class)->projectIds($emptyScopeSupervisor, 'sales_pocketbook'));

        $this->actingAs($emptyScopeSupervisor)
            ->get(route('sales-leads.show', $lead))
            ->assertForbidden();
    }

    public function test_supervisor_monitoring_includes_ended_sales_mapping_for_current_coordinator_but_not_unrelated_team(): void
    {
        $historicalSales = $this->user('sales', 'Sales Historis', $this->branch, $this->coordinatorA);
        $historicalSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $historicalSales->id,
            'is_active' => false,
            'started_at' => today()->subMonth(),
            'ended_at' => today()->subDay(),
        ]);
        $historicalLead = $this->lead($historicalSales, 'LEAD_HISTORICAL_TEAM', '2026-08-10', 'synced');

        $unrelatedCoordinator = $this->user('sales_coordinator', 'Koordinator Tidak Terkait', $this->branch);
        $unrelatedSales = $this->user('sales', 'Sales Tidak Terkait Historis', $this->branch, $unrelatedCoordinator);
        $unrelatedSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $unrelatedCoordinator->id,
            'sales_user_id' => $unrelatedSales->id,
            'is_active' => false,
            'started_at' => today()->subMonth(),
            'ended_at' => today()->subDay(),
        ]);
        $unrelatedLead = $this->lead($unrelatedSales, 'LEAD_HISTORICAL_UNRELATED', '2026-08-10', 'synced');

        $data = app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, ['period' => 'today'], false);

        $this->assertContains($historicalSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertContains($historicalLead->id, $data['leads']->pluck('id')->all());
        $this->assertNotContains($unrelatedSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertNotContains($unrelatedLead->id, $data['leads']->pluck('id')->all());

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', ['period' => 'today']));
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $values = collect($sheet->toArray())->flatten()->implode('|');

        $this->assertStringContainsString($historicalLead->customer_name, $values);
        $this->assertStringNotContainsString($unrelatedLead->customer_name, $values);
        @unlink($path);
    }

    public function test_supervisor_can_filter_historical_sales_without_a_current_project_assignment(): void
    {
        $this->supervisor->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        $historicalSales = $this->user('sales', 'Sales Historis Tanpa Proyek', $this->branch, $this->coordinatorA);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $historicalSales->id,
            'is_active' => false,
            'started_at' => today()->subMonth(),
            'ended_at' => today()->subDay(),
        ]);
        $historicalLead = $this->lead($historicalSales, 'LEAD_HISTORIS_TANPA_PROYEK', '2026-08-10', 'synced');

        $data = app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, [
            'period' => 'today',
            'sales_id' => $historicalSales->id,
        ], false);

        $this->assertContains($historicalSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertSame([$historicalSales->id], $data['salesRows']->pluck('id')->all());
        $this->assertSame([$historicalLead->id], $data['leads']->pluck('id')->all());

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', ['period' => 'today', 'sales_id' => $historicalSales->id, 'detail_tab' => 'lead']))
            ->assertOk()
            ->assertSee($historicalLead->customer_name);

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', [
            'period' => 'today',
            'sales_id' => $historicalSales->id,
        ]));
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $values = collect($sheet->toArray())->flatten()->implode('|');

        $this->assertStringContainsString($historicalLead->customer_name, $values);
        @unlink($path);
    }

    public function test_supervisor_historical_monitoring_excludes_ended_mapping_outside_workspace(): void
    {
        $outsideHistoricalSales = $this->user('sales', 'Sales Historis Proyek Lain', $this->branch, $this->coordinatorA);
        $outsideHistoricalSales->assignedProjects()->attach($this->outsideProject, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $this->coordinatorA->id,
            'sales_user_id' => $outsideHistoricalSales->id,
            'is_active' => false,
            'started_at' => today()->subMonth(),
            'ended_at' => today()->subDay(),
        ]);
        $outsideHistoricalLead = $this->lead($outsideHistoricalSales, 'LEAD_HISTORIS_PROYEK_LAIN', '2026-08-10', 'synced');
        $outsideHistoricalLead->update(['project_id' => $this->outsideProject->id]);

        $data = app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, ['period' => 'today'], false);

        $this->assertNotContains($outsideHistoricalSales->id, $data['salesUsers']->pluck('id')->all());
        $this->assertNotContains($outsideHistoricalLead->id, $data['leads']->pluck('id')->all());

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', ['period' => 'today']));
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $values = collect($sheet->toArray())->flatten()->implode('|');

        $this->assertStringNotContainsString($outsideHistoricalLead->customer_name, $values);
        @unlink($path);
    }

    public function test_today_week_month_and_custom_kpis_count_unique_team_records(): void
    {
        $this->agenda($this->sales1, 'Agenda Hari Ini Selesai', '2026-08-10', 'done', 'Berhasil');
        $this->agenda($this->sales1, 'Agenda Minggu', '2026-08-11');
        $this->agenda($this->sales2, 'Agenda Bulan', '2026-08-20', 'done', 'Berhasil');
        $this->agenda($this->sales3, 'Agenda Luar Bulan', '2026-09-01');
        $this->lead($this->sales1, 'Lead Today Pending Create', '2026-08-10', 'pending_create');
        $this->lead($this->sales1, 'Lead Week Pending Update', '2026-08-11', 'pending_update');
        $this->lead($this->sales2, 'Lead Month Failed', '2026-08-20', 'sync_failed');
        $this->lead($this->sales3, 'Lead Outside Month', '2026-09-01', 'synced');

        $this->assertSame([2, 3, 1, 1, 1, 1, 0, 0], array_values($this->resolve(['period' => 'today'])['kpi']));
        $this->assertSame([2, 3, 2, 1, 2, 1, 1, 0], array_values($this->resolve(['period' => 'week'])['kpi']));
        $this->assertSame([2, 3, 3, 2, 3, 1, 1, 1], array_values($this->resolve(['period' => 'month'])['kpi']));
        $this->assertSame([2, 3, 1, 1, 1, 0, 0, 1], array_values($this->resolve(['period' => 'custom', 'date_from' => '2026-08-20', 'date_to' => '2026-08-20'])['kpi']));
    }

    public function test_attention_and_coordinator_and_sales_aggregates_are_exact(): void
    {
        $this->agenda($this->sales1, 'Agenda Tanpa Hasil', '2026-08-10');
        $this->agenda($this->sales1, 'Agenda Selesai', '2026-08-10', 'done', 'Deal');
        $this->lead($this->sales1, 'Lead Create', '2026-08-10', 'pending_create');
        $this->lead($this->sales2, 'Lead Update', '2026-08-10', 'pending_update');
        $this->lead($this->sales3, 'Lead Failed', '2026-08-10', 'sync_failed');
        $data = $this->resolve([]);

        $this->assertSame([$this->sales2->id, $this->sales3->id], $data['attention']['without_agenda']->pluck('id')->sort()->values()->all());
        $this->assertSame([$this->sales1->id, $this->sales2->id, $this->sales3->id], $data['attention']['pending']->pluck('id')->sort()->values()->all());
        $this->assertSame([$this->sales1->id], $data['attention']['missing_result']->pluck('id')->all());

        $sales1 = $data['salesRows']->firstWhere('id', $this->sales1->id);
        $this->assertSame([2, 1, 1, 1, 1, 0, 0], [$sales1->agenda_count, $sales1->agenda_done, $sales1->missing_result, $sales1->lead_count, $sales1->pending_create, $sales1->pending_update, $sales1->sync_failed]);
        $coordinatorA = $data['coordinatorRows']->firstWhere('id', $this->coordinatorA->id);
        $coordinatorB = $data['coordinatorRows']->firstWhere('id', $this->coordinatorB->id);
        $this->assertSame([2, 2, 1, 1, 0], [$coordinatorA->sales_count, $coordinatorA->lead_count, $coordinatorA->pending_create, $coordinatorA->pending_update, $coordinatorA->sync_failed]);
        $this->assertSame([2, 2, 1, 0, 1], [$coordinatorB->sales_count, $coordinatorB->lead_count, $coordinatorB->pending_create, $coordinatorB->pending_update, $coordinatorB->sync_failed]);
    }

    public function test_runtime_empty_states_cover_no_coordinator_no_sales_no_agenda_and_no_lead(): void
    {
        $emptySupervisor = $this->user('supervisor', 'SPV Kosong', $this->branch);
        $this->actingAs($emptySupervisor)->get(route('sales-pocketbook.index'))->assertOk()->assertSee('Semua aman hari ini.');

        $emptyCoordinator = $this->user('sales_coordinator', 'Koordinator Kosong', $this->branch, $emptySupervisor);
        $this->actingAs($emptySupervisor)->get(route('sales-pocketbook.index'))->assertOk()->assertSee('Tidak ada');

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['sales_id' => $this->sales2->id]));
        $response->assertOk()->assertSee('Belum ada rencana hari ini.');
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['sales_id' => $this->sales2->id, 'detail_tab' => 'lead']))->assertOk()->assertSee('Tidak ada lead pada filter ini.');
    }

    public function test_record_scope_excludes_same_sales_records_outside_allowed_project_and_branch_everywhere(): void
    {
        $outsideProjectSameBranch = LeadMaster::create([
            'branch_id' => $this->branch->id,
            'project_name' => 'Proyek Tidak Ditugaskan',
            'is_active' => true,
        ]);
        $allowedAgenda = $this->agenda($this->sales1, 'AGENDA_SCOPE_ALLOWED', '2026-08-10', category: 'Cek Lokasi');
        $outsideProjectAgenda = $this->agenda($this->sales1, 'AGENDA_SCOPE_PROJECT_HIDDEN', '2026-08-10');
        $outsideProjectAgenda->update(['sales_project_id' => $outsideProjectSameBranch->id]);
        $outsideBranchAgenda = $this->agenda($this->sales1, 'AGENDA_SCOPE_BRANCH_HIDDEN', '2026-08-10');
        $outsideBranchAgenda->update(['branch_id' => $this->outsideBranch->id, 'sales_project_id' => $this->outsideProject->id]);
        $allowedLead = $this->lead($this->sales1, 'LEAD_SCOPE_ALLOWED', '2026-08-10', 'pending_create');
        $outsideProjectLead = $this->lead($this->sales1, 'LEAD_SCOPE_PROJECT_HIDDEN', '2026-08-10', 'sync_failed');
        $outsideProjectLead->update(['project_id' => $outsideProjectSameBranch->id]);
        $outsideBranchLead = $this->lead($this->sales1, 'LEAD_SCOPE_BRANCH_HIDDEN', '2026-08-10', 'pending_update');
        $outsideBranchLead->update(['branch_id' => $this->outsideBranch->id, 'project_id' => $this->outsideProject->id]);

        $data = $this->resolve(['period' => 'today', 'sales_id' => $this->sales1->id]);
        $this->assertSame([1, 1, 0, 0], [$data['kpi']['agenda_count'], $data['kpi']['lead_count'], $data['kpi']['pending_update'], $data['kpi']['sync_failed']]);
        $this->assertSame([$allowedAgenda->id], $data['agendas']->pluck('id')->all());
        $this->assertSame([$allowedLead->id], $data['leads']->pluck('id')->all());

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'today', 'sales_id' => $this->sales1->id]))->assertOk();
        $response->assertSee($allowedAgenda->title)
            ->assertDontSee($outsideProjectAgenda->title)->assertDontSee($outsideBranchAgenda->title);

        $leadResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'today', 'sales_id' => $this->sales1->id, 'detail_tab' => 'lead']))->assertOk();
        $leadResponse->assertSee($allowedLead->customer_name)
            ->assertDontSee($outsideProjectLead->customer_name)->assertDontSee($outsideBranchLead->customer_name);

        $agendaResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.agenda-export', ['period' => 'today', 'sales_id' => $this->sales1->id]))->assertOk();
        $agendaPath = $agendaResponse->baseResponse->getFile()->getPathname();
        $agendaSheet = IOFactory::load($agendaPath)->getActiveSheet();
        $this->assertSame(2, $agendaSheet->getHighestDataRow());
        $this->assertSame('Kategori Aktivitas', $agendaSheet->getCell('F1')->getValue());
        $this->assertSame('Cek Lokasi', $agendaSheet->getCell('F2')->getValue());
        $this->assertSame($allowedAgenda->title, $agendaSheet->getCell('G2')->getValue());
        @unlink($agendaPath);

        $leadResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', ['period' => 'today', 'sales_id' => $this->sales1->id]))->assertOk();
        $leadPath = $leadResponse->baseResponse->getFile()->getPathname();
        $leadSheet = IOFactory::load($leadPath)->getActiveSheet();
        $this->assertSame(2, $leadSheet->getHighestDataRow());
        $this->assertSame($allowedLead->customer_name, $leadSheet->getCell('D2')->getValue());
        @unlink($leadPath);
    }

    public function test_pivot_only_sales_without_hierarchy_or_current_project_assignment_remains_visible(): void
    {
        $unassigned = $this->user('sales', 'Sales Tanpa Proyek Scope', $this->branch);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinatorA->id, 'sales_user_id' => $unassigned->id]);

        $data = $this->resolve([]);

        $this->assertContains($unassigned->id, $data['salesUsers']->pluck('id'));
        $this->assertSame(['Koordinator A'], $data['coordinatorNamesBySalesId'][$unassigned->id]);
        $this->assertSame(0, $data['salesRows']->firstWhere('id', $unassigned->id)->lead_count);
    }

    public function test_supervisor_exports_only_visible_period_records_without_duplicate_business_rows(): void
    {
        $visibleAgenda = $this->agenda($this->sales1, 'AGENDA_EXPORT_VISIBLE', '2026-08-10');
        $this->agenda($this->outsideSales, 'AGENDA_EXPORT_HIDDEN', '2026-08-10');
        $visibleLead = $this->lead($this->sales1, 'LEAD_EXPORT_VISIBLE', '2026-08-10', 'pending_update');
        $this->lead($this->outsideSales, 'LEAD_EXPORT_HIDDEN', '2026-08-10', 'sync_failed');

        $agendaResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.agenda-export', ['period' => 'today']))->assertOk();
        $agendaPath = $agendaResponse->baseResponse->getFile()->getPathname();
        $agendaSheet = IOFactory::load($agendaPath)->getActiveSheet();
        $this->assertSame(2, $agendaSheet->getHighestDataRow());
        $this->assertSame($visibleAgenda->title, $agendaSheet->getCell('G2')->getValue());
        $this->assertSame('Koordinator A; Koordinator B', $agendaSheet->getCell('B2')->getValue());
        @unlink($agendaPath);

        $leadResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.supervisor-monitoring.lead-export', ['period' => 'today']))->assertOk();
        $leadPath = $leadResponse->baseResponse->getFile()->getPathname();
        $leadSheet = IOFactory::load($leadPath)->getActiveSheet();
        $this->assertSame(2, $leadSheet->getHighestDataRow());
        $this->assertSame($visibleLead->customer_name, $leadSheet->getCell('D2')->getValue());
        $this->assertSame('Perlu Sync Ulang', $leadSheet->getCell('M2')->getValue());
        @unlink($leadPath);
    }

    public function test_supervisor_ui_uses_canonical_sections_and_shared_date_fields(): void
    {
        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index'));

        $response->assertOk()
            ->assertSee('Monitoring tim')
            ->assertSee('sales sudah kirim rencana hari ini')
            ->assertSee('Koordinator')
            ->assertSee('Belum kirim rencana')
            ->assertSee('Kinerja periode')
            ->assertSee('spv-mon-page', false)
            ->assertSee('date-wrapper', false);
        $this->assertStringNotContainsString('type="date"', file_get_contents(resource_path('views/crm/sales-pocketbook/supervisor-monitoring.blade.php')));
    }

    public function test_br51_flag_on_supervisor_http_screen_and_exports_project_distant_details(): void
    {
        $this->setHierarchicalMonitoring(true);
        config(['organization.graph_mode' => 'graph']);
        $distantCoordinator = $this->user('sales_coordinator', 'Koordinator Jarak', $this->branch, $this->supervisor);
        $distantSales = $this->user('sales', 'Sales Jarak', $this->branch, $distantCoordinator);
        $distantSales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $distantCoordinator->id, 'sales_user_id' => $distantSales->id]);
        OrganizationAssignment::create([
            'user_id' => $distantCoordinator->id, 'parent_user_id' => $this->supervisor->id, 'relationship_type' => OrganizationAssignment::REPORTS_TO,
            'branch_id' => $this->branch->id, 'started_at' => today(), 'is_active' => true, 'is_primary' => true,
        ]);
        OrganizationAssignment::create([
            'user_id' => $distantSales->id, 'parent_user_id' => $distantCoordinator->id, 'relationship_type' => OrganizationAssignment::REPORTS_TO,
            'branch_id' => $this->branch->id, 'started_at' => today(), 'is_active' => true, 'is_primary' => true,
        ]);
        OrganizationAssignment::create([
            'user_id' => $distantSales->id, 'parent_user_id' => $distantCoordinator->id, 'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'branch_id' => $this->branch->id, 'started_at' => today(), 'is_active' => true, 'is_primary' => true,
        ]);
        $lead = $this->lead($distantSales, 'Lead BR-51 Jauh', '2026-08-10', 'synced');
        $lead->update(['phone' => '08123456789', 'notes' => 'Catatan BR-51 rahasia', 'current_status_changed_at' => '2026-08-10 10:00:00']);
        $agenda = $this->agenda($distantSales, 'Agenda BR-51 Rahasia', '2026-08-10');
        $agenda->update(['location' => 'Lokasi Rahasia', 'activity_result' => 'Hasil Rahasia']);

        $screen = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'today', 'sales_id' => $distantSales->id, 'detail_tab' => 'lead']));
        $screen->assertOk()->assertSee('Lead BR-51 Jauh');
        $screen->assertDontSee('08123456789')->assertDontSee('Catatan BR-51 rahasia');
        $screen->assertDontSee('Agenda BR-51 Rahasia')->assertDontSee('Lokasi Rahasia')->assertDontSee('Hasil Rahasia');

        foreach (['sales-pocketbook.supervisor-monitoring.lead-export', 'sales-pocketbook.supervisor-monitoring.agenda-export'] as $route) {
            $response = $this->actingAs($this->supervisor)->get(route($route, ['period' => 'custom', 'date_from' => '2026-08-10', 'date_to' => '2026-08-10', 'sales_id' => $distantSales->id]));
            $response->assertOk();
            $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
            $values = collect($workbook->getActiveSheet()->toArray())->flatten()->implode('|');
            $this->assertStringNotContainsString('08123456789', $values);
            $this->assertStringNotContainsString('Catatan BR-51 rahasia', $values);
            $this->assertStringNotContainsString('Agenda BR-51 Rahasia', $values);
            $this->assertStringNotContainsString('Lokasi Rahasia', $values);
            $this->assertStringNotContainsString('Hasil Rahasia', $values);
            $workbook->disconnectWorksheets();
        }
    }

    public function test_wp225_old_theme_supervisor_gets_day_ruler_data_without_tinta(): void
    {
        $this->setThemeFlag(null);
        $this->timedAgenda($this->sales1, 'Agenda Penuh WP225', '2026-08-10', '08:00', '16:00', 480, 'done', 'Hasil penuh');
        $this->submission($this->sales1, '2026-08-10', 480);

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10']));

        $response->assertOk()
            ->assertViewHas('dayBoard')
            ->assertSee('spv-ruler-block', false)
            ->assertSee('Kirim, target tercapai')
            ->assertSee('8 jam')
            ->assertSee('Belum kirim')
            ->assertDontSee('Sales Luar');
        $this->assertSame(1, $response->viewData('dayBoard')['submitted_count']);
        $this->assertSame(480, $response->viewData('dayBoard')['total_minutes']);
    }

    public function test_wp225_status_filter_belum_kirim_only_lists_unsubmitted_sales_in_table(): void
    {
        $this->timedAgenda($this->sales1, 'Agenda Terkirim WP225', '2026-08-10', '08:00', '16:00', 480, 'done', 'Hasil');
        $this->submission($this->sales1, '2026-08-10', 480);

        $content = $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10']))
            ->assertOk()
            ->getContent();

        $belumStart = strpos($content, 'spv-day-group is-belum');
        $kurangStart = strpos($content, 'spv-day-group is-kurang');
        $tercapaiStart = strpos($content, 'spv-day-group is-tercapai');
        $this->assertNotFalse($belumStart);
        $this->assertNotFalse($tercapaiStart);
        $belumSegment = substr($content, $belumStart, $kurangStart - $belumStart);
        $tercapaiSegment = substr($content, $tercapaiStart, 3000);
        $this->assertStringContainsString('Sales 2', $belumSegment);
        $this->assertStringNotContainsString('Sales 1', $belumSegment);
        $this->assertStringContainsString('Sales 1', $tercapaiSegment);
        $this->assertStringNotContainsString('Sales Luar', $content);
    }

    public function test_wp225_attention_shows_all_safe_when_everything_is_clear(): void
    {
        foreach ([$this->sales1, $this->sales2, $this->sales3] as $sales) {
            $this->timedAgenda($sales, 'Agenda Aman WP225', '2026-08-10', '08:00', '16:00', 480, 'done', 'Hasil lengkap');
            $this->submission($sales, '2026-08-10', 480);
        }

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10', 'period' => 'today']))
            ->assertOk()
            ->assertSee('Semua aman hari ini.');
    }

    public function test_wp225_sales_detail_week_and_whatsapp_follow_phone_presence(): void
    {
        $this->sales1->update(['phone' => '081234567890']);
        $this->timedAgenda($this->sales1, 'Agenda Hari Ini WP225', '2026-08-10', '08:00', '16:00', 480, 'done', 'Hasil hari ini');
        $this->submission($this->sales1, '2026-08-10', 480);
        $this->timedAgenda($this->sales1, 'Agenda Kurang WP225', '2026-08-07', '08:00', '12:00', 240, 'planned');
        $this->submission($this->sales1, '2026-08-07', 480);
        $staleLead = $this->lead($this->sales1, 'Lead Tertunda WP225', '2026-08-01', 'synced');
        $staleLead->update(['lead_stage' => 'tatap_muka', 'met_at' => '2026-08-01 10:00:00']);

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'month', 'monitor_date' => '2026-08-10', 'sales_id' => $this->sales1->id]));

        $response->assertOk()
            ->assertSee('Chat lewat WhatsApp')
            ->assertSee('https://wa.me/6281234567890', false)
            ->assertSee('7 hari terakhir');
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['period' => 'month', 'monitor_date' => '2026-08-10', 'sales_id' => $this->sales1->id, 'detail_tab' => 'lead']))
            ->assertOk()
            ->assertSee('Lead Tertunda WP225');
        $week = collect($response->viewData('selectedSalesWeek'))->keyBy('date');
        $this->assertTrue($week['2026-08-10']['submitted'] && $week['2026-08-10']['minutes'] >= 480);
        $this->assertTrue($week['2026-08-07']['submitted'] && $week['2026-08-07']['minutes'] < 480);
        $this->assertFalse($week['2026-08-06']['submitted']);
        $this->assertFalse($week['2026-08-08']['requires_target']);
        $this->assertSame(1, $response->viewData('selectedSalesStageCounts')['tatap_muka']);
        $this->assertGreaterThanOrEqual(1, $response->viewData('selectedSalesStaleCount'));

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10', 'sales_id' => $this->sales2->id]))
            ->assertOk()
            ->assertDontSee('Chat lewat WhatsApp');
    }

    public function test_wp225_detail_sales_id_does_not_filter_table_or_numbers(): void
    {
        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10', 'detail_sales_id' => $this->sales1->id]));

        $response->assertOk()
            ->assertSee('detail_sales_id='.$this->sales1->id, false)
            ->assertSee('Sales 2')
            ->assertSee('Sales 3');
        $this->assertSame(3, $response->viewData('dayBoard')['sales_count']);
        $this->assertSame(3, $response->viewData('kpi')['sales_count']);
    }

    public function test_wp225_detail_sales_id_outside_team_is_not_found(): void
    {
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['monitor_date' => '2026-08-10', 'detail_sales_id' => $this->outsideSales->id]))
            ->assertNotFound();
    }

    public function test_wp226_kinerja_stage_counts_match_fee_report_and_week_is_monday_to_sunday(): void
    {
        $leadA = $this->lead($this->sales1, 'Lead Tatap Ganda WP226', '2026-08-03', 'synced');
        $leadA->update(['lead_stage' => 'tatap_muka', 'met_at' => '2026-08-11 10:00:00']);
        SalesLeadStageHistory::create([
            'sales_lead_id' => $leadA->id, 'branch_id' => $this->branch->id, 'actor_id' => $this->sales1->id,
            'from_stage' => 'dihubungi', 'to_stage' => 'tatap_muka', 'source' => 'web', 'changed_at' => '2026-08-11 10:00:00',
        ]);
        SalesLeadStatusHistory::create([
            'sales_lead_id' => $leadA->id, 'branch_id' => $this->branch->id, 'actor_id' => $this->sales1->id,
            'status' => 'face_to_face', 'source' => 'web', 'changed_at' => '2026-08-11 10:00:00',
        ]);
        $leadB = $this->lead($this->sales1, 'Lead Survey WP226', '2026-08-04', 'synced');
        SalesLeadStatusHistory::create([
            'sales_lead_id' => $leadB->id, 'branch_id' => $this->branch->id, 'actor_id' => $this->sales1->id,
            'status' => 'site_visit', 'source' => 'web', 'changed_at' => '2026-08-12 10:00:00',
        ]);
        $this->lead($this->sales1, 'Lead Baru WP226', '2026-08-12', 'synced');

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['view' => 'kinerja', 'period' => 'week']));

        $response->assertOk()
            ->assertSee('Kinerja periode')
            ->assertSee('Lead yang bergerak dalam periode')
            ->assertSee('Hitungan sama dengan Laporan Aktivitas Sales.');
        $this->assertSame('2026-08-10', $response->viewData('period')['from']->toDateString());
        $this->assertSame('2026-08-16', $response->viewData('period')['to']->toDateString());
        $expected = app(SalesFeeReportService::class)->stageMovementCounts(
            [$this->sales1->id],
            $response->viewData('period')['from']->startOfDay(),
            $response->viewData('period')['to']->endOfDay(),
        )[$this->sales1->id];
        $row = collect($response->viewData('performanceRows'))->firstWhere('id', $this->sales1->id);
        $this->assertSame($expected, $row['movement']);
        $this->assertSame(1, $row['movement']['tatap_muka']);
        $this->assertSame(1, $row['movement']['survey']);
        $this->assertSame(1, $row['new_leads']);
    }

    public function test_wp2361_break_note_shows_in_spv_panel_from_limit_date_only(): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'sales_agenda.break_excluded_from'],
            ['value' => json_encode('2026-08-10'), 'group' => 'sales_agenda', 'updated_at' => now()],
        );
        app(AppSettingResolver::class)->forget('sales_agenda.break_excluded_from');

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'ringkasan', 'monitor_date' => '2026-08-10',
        ]), ['X-Spv-Panel' => '1'])
            ->assertOk()
            ->assertSee('Jam istirahat 12.00–13.00 tidak dihitung.');

        DB::table('app_settings')->updateOrInsert(
            ['key' => 'sales_agenda.break_excluded_from'],
            ['value' => json_encode('2026-08-11'), 'group' => 'sales_agenda', 'updated_at' => now()],
        );
        app(AppSettingResolver::class)->forget('sales_agenda.break_excluded_from');

        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'ringkasan', 'monitor_date' => '2026-08-10',
        ]), ['X-Spv-Panel' => '1'])
            ->assertOk()
            ->assertDontSee('Jam istirahat 12.00–13.00 tidak dihitung.');
    }

    public function test_wp226_detail_lead_tab_filters_and_spv_can_open_team_lead_detail(): void
    {
        $tatapLead = $this->lead($this->sales1, 'Lead Tatap Panel WP226', '2026-08-01', 'synced');
        $tatapLead->update(['lead_stage' => 'tatap_muka', 'met_at' => '2026-08-01 10:00:00']);
        $baruLead = $this->lead($this->sales1, 'Lead Baru Panel WP226', '2026-08-09', 'synced');
        $baruLead->update(['lead_stage' => 'lead_baru']);

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'lead', 'lead_stage' => 'tatap_muka', 'monitor_date' => '2026-08-10',
        ]));
        $response->assertOk()
            ->assertSee('Lead Tatap Panel WP226')
            ->assertDontSee('Lead Baru Panel WP226')
            ->assertSee('Terakhir ada kabar')
            ->assertDontSee('sales-leads.edit', false);

        $this->actingAs($this->supervisor)->get(route('sales-leads.show', $tatapLead))->assertOk();
        $outsideLead = $this->lead($this->outsideSales, 'Lead Luar Panel WP226', '2026-08-10', 'synced');
        $outsideStatus = $this->actingAs($this->supervisor)->get(route('sales-leads.show', $outsideLead))->status();
        $this->assertContains($outsideStatus, [403, 404]);

        $searchResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'lead', 'lead_q' => 'Baru Panel', 'monitor_date' => '2026-08-10',
        ]));
        $searchResponse->assertOk()->assertSee('Lead Baru Panel WP226')->assertDontSee('Lead Tatap Panel WP226');
    }

    public function test_wp2261_panel_header_returns_partial_without_layout(): void
    {
        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'ringkasan', 'monitor_date' => '2026-08-10',
        ]), ['X-Spv-Panel' => '1']);

        $response->assertOk()
            ->assertViewIs('crm.sales-pocketbook.partials.supervisor-sales-panel')
            ->assertDontSee('<!DOCTYPE', false)
            ->assertDontSee('Buku Saku Sales, hanya lihat', false)
            ->assertSee('id="sales-detail"', false)
            ->assertSee('Jam kegiatan 7 hari terakhir')
            ->assertSee('Posisi lead saat ini');
    }

    public function test_wp2261_panel_without_header_keeps_the_full_page(): void
    {
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->sales1->id, 'detail_tab' => 'ringkasan', 'monitor_date' => '2026-08-10',
        ]))
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.supervisor-monitoring')
            ->assertSee('<!DOCTYPE', false)
            ->assertSee('Buku Saku Sales, hanya lihat')
            ->assertSee('id="sales-detail"', false);
    }

    public function test_wp2261_panel_header_outside_team_is_not_found(): void
    {
        $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', [
            'detail_sales_id' => $this->outsideSales->id, 'detail_tab' => 'ringkasan', 'monitor_date' => '2026-08-10',
        ]), ['X-Spv-Panel' => '1'])
            ->assertNotFound();
    }

    private function timedAgenda(User $sales, string $title, string $date, string $start, string $end, int $duration, string $status = 'planned', ?string $result = null): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $sales->branch_id,
            'sales_project_id' => $sales->branch_id === $this->branch->id ? $this->project->id : $this->outsideProject->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => $title,
            'sales_activity_category' => 'Follow-up',
            'scheduled_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => $duration,
            'status' => $status,
            'activity_result' => $result,
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }

    private function submission(User $sales, string $date, int $targetMinutes): void
    {
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $date,
            'target_minutes' => $targetMinutes,
            'normal_minutes_at_submission' => $targetMinutes,
            'submitted_at' => now(),
        ]);
    }

    private function setHierarchicalMonitoring(bool $enabled): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'org_hierarchical_monitoring'], [
            'value' => json_encode($enabled, JSON_THROW_ON_ERROR), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('org_hierarchical_monitoring');
    }

    public function test_selected_sales_detail_contains_only_selected_records_and_no_write_or_sync_routes(): void
    {
        $selectedAgenda = $this->agenda($this->sales1, 'AGENDA_SELECTED_ONLY', '2026-08-10', category: 'TikTok Live');
        $historicalAgenda = $this->agenda($this->sales1, 'AGENDA_HISTORICAL_NULL', '2026-08-10');
        $otherAgenda = $this->agenda($this->sales2, 'AGENDA_OTHER_HIDDEN', '2026-08-10');
        $selectedLead = $this->lead($this->sales1, 'LEAD_SELECTED_ONLY', '2026-08-10', 'synced');
        $otherLead = $this->lead($this->sales2, 'LEAD_OTHER_HIDDEN', '2026-08-10', 'synced');

        $response = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['sales_id' => $this->sales1->id]));

        $response->assertOk()
            ->assertSee($selectedAgenda->title)
            ->assertSee($historicalAgenda->title)
            ->assertSee('Unduh aktivitas')
            ->assertDontSee($otherAgenda->title)
            ->assertDontSee(route('sales-agendas.update', $selectedAgenda), false)
            ->assertDontSee(route('coordinator-leads.sync'), false)
            ->assertDontSee(route('sales-pocketbook.lifecycle-sync'), false);

        $leadResponse = $this->actingAs($this->supervisor)->get(route('sales-pocketbook.index', ['sales_id' => $this->sales1->id, 'detail_tab' => 'lead']));
        $leadResponse->assertOk()
            ->assertSee($selectedLead->customer_name)
            ->assertDontSee($otherLead->customer_name)
            ->assertSee(route('sales-leads.show', $selectedLead), false)
            ->assertDontSee(route('sales-leads.edit', $selectedLead), false)
            ->assertDontSee('method="PATCH"', false);
    }

    private function setThemeFlag(?array $value): void
    {
        DB::table('app_settings')->where('key', 'theme_tinta')->delete();
        if ($value !== null) {
            DB::table('app_settings')->insert([
                'key' => 'theme_tinta',
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'group' => 'feature_flags',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        app(AppSettingResolver::class)->forget('theme_tinta');
    }

    private function resolve(array $filters): array
    {
        return app(SupervisorSalesMonitoringService::class)->resolve($this->supervisor, $filters);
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

        if ($role === 'sales') {
            app(SalesPocketbookOnboardingService::class)->skip($user);
        }

        return $user;
    }

    private function agenda(User $sales, string $title, string $date, string $status = 'planned', ?string $result = null, ?string $category = null): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $sales->branch_id,
            'sales_project_id' => $sales->branch_id === $this->branch->id ? $this->project->id : $this->outsideProject->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => $title,
            'scheduled_date' => $date,
            'status' => $status,
            'activity_result' => $result,
            'sales_activity_category' => $category,
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }

    private function lead(User $sales, string $name, string $date, string $syncStatus): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $sales->branch_id,
            'project_id' => $sales->branch_id === $this->branch->id ? $this->project->id : $this->outsideProject->id,
            'sales_user_id' => $sales->id,
            'lead_date' => $date,
            'customer_name' => $name,
            'sync_status' => $syncStatus,
            'created_by' => $sales->id,
        ]);
    }
}
