<?php

namespace Tests\Feature;

use App\Enums\SalesLeadStatus;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\DanaTalangan;
use App\Models\DanaTalanganReconciliationItem;
use App\Models\LeadMaster;
use App\Models\OrganizationAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\User;
use App\Policies\SalesLeadPolicy;
use App\Services\AppSettingResolver;
use App\Services\GoogleSheetsApiService;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AdminBranchSalesMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private Branch $foreignBranch;

    private LeadMaster $project;

    private LeadMaster $secondProject;

    private LeadMaster $foreignProject;

    private User $coordinator;

    private User $secondCoordinator;

    private User $historicalCoordinator;

    private User $inactiveCoordinator;

    private User $sales;

    private User $secondSales;

    private User $unmappedSales;

    private User $foreignSales;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.local_only' => false]);
        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldNotReceive(Mockery::any());
        $this->app->instance(GoogleSheetsApiService::class, $google);

        $this->branch = Branch::create(['name' => 'Cabang Admin', 'code' => 'ADM', 'is_active' => true]);
        $this->foreignBranch = Branch::create(['name' => 'Cabang Asing', 'code' => 'FOR', 'is_active' => true]);
        $this->project = $this->project($this->branch, 'Proyek Admin');
        $this->secondProject = $this->project($this->branch, 'Proyek Admin Dua');
        $this->foreignProject = $this->project($this->foreignBranch, 'Proyek Asing');

        $this->admin = $this->user('admin', $this->branch, 'Admin Cabang');
        $this->coordinator = $this->user('sales_coordinator', $this->branch, 'Koordinator Aktif');
        $this->secondCoordinator = $this->user('sales_coordinator', $this->branch, 'Koordinator Kedua');
        $this->historicalCoordinator = $this->user('sales_coordinator', $this->branch, 'Koordinator Historis');
        $this->inactiveCoordinator = $this->user('sales_coordinator', $this->branch, 'Koordinator Nonaktif', false);
        $this->sales = $this->user('sales', $this->branch, 'Sales Utama');
        $this->secondSales = $this->user('sales', $this->branch, 'Sales Kedua');
        $this->unmappedSales = $this->user('sales', $this->branch, 'Sales Tanpa Koordinator');
        $this->foreignSales = $this->user('sales', $this->foreignBranch, 'Sales Asing');

        foreach ([$this->sales, $this->secondSales, $this->unmappedSales] as $sales) {
            $this->assign($sales, $this->project);
        }
        $this->assign($this->secondSales, $this->secondProject);
        $this->assign($this->foreignSales, $this->foreignProject);

        $this->mapping($this->coordinator, $this->sales);
        $this->mapping($this->secondCoordinator, $this->secondSales);
        $this->mapping($this->historicalCoordinator, $this->sales, true, today()->subYear()->toDateString(), today()->subMonth()->toDateString());
        $this->mapping($this->inactiveCoordinator, $this->sales);
    }

    public function test_br51_flag_on_admin_http_screen_and_shared_export_project_distant_details(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'org_hierarchical_monitoring'], [
            'value' => json_encode(true, JSON_THROW_ON_ERROR), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('org_hierarchical_monitoring');
        config(['organization.graph_mode' => 'graph']);

        $coordinator = $this->user('sales_coordinator', $this->branch, 'Koordinator Jarak');
        $distantSales = $this->user('sales', $this->branch, 'Sales Jarak');
        $this->assign($distantSales, $this->project);
        $this->mapping($coordinator, $distantSales);
        foreach ([[$coordinator, $this->admin], [$distantSales, $coordinator]] as [$child, $parent]) {
            OrganizationAssignment::create([
                'user_id' => $child->id, 'parent_user_id' => $parent->id, 'relationship_type' => OrganizationAssignment::REPORTS_TO,
                'branch_id' => $this->branch->id, 'started_at' => today(), 'is_active' => true, 'is_primary' => true,
            ]);
        }
        OrganizationAssignment::create([
            'user_id' => $distantSales->id, 'parent_user_id' => $coordinator->id, 'relationship_type' => OrganizationAssignment::SALES_TEAM_MEMBER_OF,
            'branch_id' => $this->branch->id, 'started_at' => today(), 'is_active' => true, 'is_primary' => true,
        ]);
        $lead = $this->lead($distantSales, $this->project, 'Lead Admin Jauh');
        $lead->update(['phone' => '089999888777', 'notes' => 'Catatan admin rahasia']);
        $agenda = $this->agenda($distantSales, $this->project, 'Agenda Admin Rahasia', 'Follow-up', 'done');
        $agenda->update(['location' => 'Lokasi Admin Rahasia', 'activity_result' => 'Hasil Admin Rahasia']);

        $leadScreen = $this->actingAs($this->admin)->get($this->url(['tab' => 'leads']));
        $leadScreen->assertOk()->assertSee('Lead Admin Jauh')
            ->assertDontSee('089999888777')->assertDontSee('Catatan admin rahasia');

        $agendaScreen = $this->actingAs($this->admin)->get($this->url(['tab' => 'agenda']));
        $agendaScreen->assertOk()->assertDontSee('Agenda Admin Rahasia')
            ->assertDontSee('Lokasi Admin Rahasia')->assertDontSee('Hasil Admin Rahasia')
            ->assertSee('Ringkasan kegiatan');

        $response = $this->actingAs($this->admin)->get(route('sales-pocketbook.export', [
            'period_type' => 'custom', 'date_from' => '2026-08-10', 'date_to' => '2026-08-10',
        ]));
        $response->assertOk();
        $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $leadSheet = $workbook->getSheetByName('LEAD HARIAN');
        $agendaSheet = $workbook->getSheetByName('RENCANA HARIAN SALES');
        $this->assertSame('Nama Konsumen', $leadSheet->getCell('E1')->getValue());
        $this->assertSame('Kegiatan', $agendaSheet->getCell('I1')->getValue());
        $values = collect($workbook->getSheetNames())->flatMap(fn (string $sheetName) => $workbook->getSheetByName($sheetName)->toArray())->flatten()->implode('|');
        $this->assertStringContainsString('Lead Admin Jauh', $values);
        $this->assertStringContainsString('Ringkasan kegiatan', $values);
        $this->assertStringNotContainsString('089999888777', $values);
        $this->assertStringNotContainsString('Catatan admin rahasia', $values);
        $this->assertStringNotContainsString('Agenda Admin Rahasia', $values);
        $this->assertStringNotContainsString('Ringkasan agenda', $values);
        $this->assertStringNotContainsString('Lokasi Admin Rahasia', $values);
        $this->assertStringNotContainsString('Hasil Admin Rahasia', $values);
        $workbook->disconnectWorksheets();
    }

    public function test_wp41b_monitoring_theme_is_gated_for_admin_cabang(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'theme_tinta'], [
            'value' => json_encode(['mode' => 'all', 'branch_ids' => []], JSON_THROW_ON_ERROR),
            'group' => 'feature_flags',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('theme_tinta');

        $this->actingAs($this->admin)->get($this->url(['monitor_date' => '2026-08-10']))
            ->assertOk()
            ->assertSee('data-tinta-screen="monitoring-tim"', false)
            ->assertSee('Monitoring tim')
            ->assertSee('sales_user_id='.$this->sales->id, false)
            ->assertSee('Hanya lihat');

        DB::table('app_settings')->where('key', 'theme_tinta')->delete();
        app(AppSettingResolver::class)->forget('theme_tinta');

        $this->actingAs($this->admin)->get($this->url())
            ->assertOk()
            ->assertDontSee('data-tinta-screen="monitoring-tim"', false);
    }

    public function test_primary_admin_leads_keep_latest_status_label_and_activity_definition(): void
    {
        $lead = $this->lead($this->sales, $this->project, 'Konsumen Admin', 'Referensi', 'Instagram', SalesLeadStatus::Discussion);
        $this->history($lead, SalesLeadStatus::FaceToFace, '2026-08-05 09:00:00', 'older');
        $this->history($lead, SalesLeadStatus::SiteVisit, '2026-08-09 15:30:00', 'latest');

        $response = $this->actingAs($this->admin)->get($this->url());

        $response->assertOk()->assertViewIs('crm.sales-pocketbook.admin-monitoring')
            ->assertSee('Admin Cabang · Monitoring Read Only')
            ->assertSeeTextInOrder(['Tanggal Lead', 'Nama Konsumen', 'Sales', 'Koordinator', 'Proyek', 'Sumber', 'Kanal / Aktivitas', 'Status Lead', 'Aktivitas Terbaru', 'Detail'])
            ->assertSee('Leads')->assertSee('Rencana Harian Sales')->assertDontSee('tab=report', false)
            ->assertSee('Konsumen Admin')->assertSee('Koordinator Aktif')->assertSee('10/08/2026 00:00')
            ->assertDontSee('09/08/2026 15:30')->assertDontSee('Koordinator Historis')->assertDontSee('Koordinator Nonaktif')
            ->assertDontSee('Sinkronisasi Lifecycle')->assertDontSee('Status Sync')->assertDontSee('Sync Lead')
            ->assertDontSee('Tambah Lead')->assertDontSee('Edit Lead')->assertDontSee('Hapus Lead')
            ->assertDontSee('Catat Site Visit')->assertDontSee('Konversi Konsumen')->assertDontSee('Ajukan SLIK');
        $response->assertViewHas('leads', fn ($leads) => $leads->first()->latest_activity_status === SalesLeadStatus::SiteVisit);
    }

    public function test_br10_admin_v3_filter_uses_canonical_stage_not_legacy_status(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'lead_stages_v3'], [
            'value' => json_encode(['mode' => 'branches', 'branch_ids' => [$this->branch->id]], JSON_THROW_ON_ERROR),
            'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('lead_stages_v3');
        $lead = $this->lead($this->sales, $this->project, 'Lead Filter V3', status: SalesLeadStatus::Akad);
        $lead->update(['lead_stage' => 'utj']);

        $this->actingAs($this->admin)->get($this->url(['status' => 'utj']))
            ->assertOk()->assertSee('Lead Filter V3');
        $this->actingAs($this->admin)->get($this->url(['status' => 'akad']))
            ->assertOk()->assertDontSee('Lead Filter V3');
    }

    public function test_fee_report_action_hides_when_export_permission_is_removed(): void
    {
        $this->admin->role->permissions()->detach(Permission::query()->where('slug', 'sales_pocketbook.export')->firstOrFail());
        $admin = $this->admin->fresh('role.permissions');

        $this->actingAs($admin)->get($this->url())->assertOk()->assertDontSee('Laporan Aktivitas Sales');
        $this->actingAs($admin)->get(route('sales-fee-reports.index'))->assertForbidden();
    }

    public function test_monitoring_is_own_branch_and_includes_sales_without_coordinator(): void
    {
        $this->lead($this->sales, $this->project, 'LEAD_OWN');
        $this->lead($this->unmappedSales, $this->project, 'LEAD_UNMAPPED');
        $this->lead($this->foreignSales, $this->foreignProject, 'LEAD_FOREIGN');

        $this->actingAs($this->admin)->get($this->url())->assertOk()
            ->assertSee('LEAD_OWN')->assertSee('LEAD_UNMAPPED')->assertSee('Sales Tanpa Koordinator')
            ->assertDontSee('LEAD_FOREIGN')->assertDontSee('Sales Asing')->assertDontSee('Cabang Asing');
    }

    public function test_agenda_is_own_branch_exact_columns_and_read_only(): void
    {
        $this->agenda($this->sales, $this->project, 'AGENDA_OWN', 'Follow-up', 'planned');
        $this->agenda($this->foreignSales, $this->foreignProject, 'AGENDA_FOREIGN', 'Canvassing', 'done');

        $response = $this->actingAs($this->admin)->get($this->url(['tab' => 'agenda']));

        $response->assertOk()
            ->assertSeeTextInOrder(['Tanggal', 'Sales', 'Koordinator', 'Proyek', 'Kategori', 'Kegiatan', 'Lokasi', 'Hasil', 'Status'])
            ->assertSee('AGENDA_OWN')->assertDontSee('AGENDA_FOREIGN')->assertDontSee('Cabang Asing')
            ->assertDontSee('Tambah Agenda')->assertDontSee('Edit Agenda')->assertDontSee('Hapus Agenda')
            ->assertDontSee('Simpan Hasil')->assertDontSee('Jadwalkan Ulang');
    }

    public function test_lead_filters_apply_date_project_coordinator_sales_source_platform_and_status(): void
    {
        $matching = $this->lead($this->sales, $this->project, 'LEAD_MATCH', 'Referensi', 'Instagram', SalesLeadStatus::Discussion, '2026-08-10');
        $this->lead($this->sales, $this->project, 'LEAD_WRONG_SOURCE', 'Pameran', 'Instagram', SalesLeadStatus::Discussion, '2026-08-10');
        $this->lead($this->sales, $this->project, 'LEAD_WRONG_PLATFORM', 'Referensi', 'TikTok', SalesLeadStatus::Discussion, '2026-08-10');
        $this->lead($this->sales, $this->project, 'LEAD_WRONG_STATUS', 'Referensi', 'Instagram', SalesLeadStatus::SiteVisit, '2026-08-10');
        $this->lead($this->secondSales, $this->project, 'LEAD_WRONG_SALES', 'Referensi', 'Instagram', SalesLeadStatus::Discussion, '2026-08-10');
        $this->lead($this->sales, $this->secondProject, 'LEAD_WRONG_PROJECT', 'Referensi', 'Instagram', SalesLeadStatus::Discussion, '2026-08-10');
        $this->lead($this->sales, $this->project, 'LEAD_WRONG_DATE', 'Referensi', 'Instagram', SalesLeadStatus::Discussion, '2026-07-31');

        $response = $this->actingAs($this->admin)->get($this->url([
            'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'project_id' => $this->project->id,
            'coordinator_id' => $this->coordinator->id, 'sales_user_id' => $this->sales->id,
            'source' => 'Referensi', 'platform' => 'Instagram', 'status' => SalesLeadStatus::Discussion->value,
        ]));

        $response->assertOk()->assertSee($matching->customer_name);
        foreach (['LEAD_WRONG_SOURCE', 'LEAD_WRONG_PLATFORM', 'LEAD_WRONG_STATUS', 'LEAD_WRONG_SALES', 'LEAD_WRONG_PROJECT', 'LEAD_WRONG_DATE'] as $excluded) {
            $response->assertDontSee($excluded);
        }
    }

    public function test_agenda_filters_apply_date_project_coordinator_sales_category_and_status(): void
    {
        $this->agenda($this->sales, $this->project, 'AGENDA_MATCH', 'Follow-up', 'done', '2026-08-10');
        $this->agenda($this->sales, $this->project, 'AGENDA_WRONG_CATEGORY', 'Canvassing', 'done', '2026-08-10');
        $this->agenda($this->sales, $this->project, 'AGENDA_WRONG_STATUS', 'Follow-up', 'planned', '2026-08-10');
        $this->agenda($this->secondSales, $this->project, 'AGENDA_WRONG_SALES', 'Follow-up', 'done', '2026-08-10');
        $this->agenda($this->sales, $this->secondProject, 'AGENDA_WRONG_PROJECT', 'Follow-up', 'done', '2026-08-10');
        $this->agenda($this->sales, $this->project, 'AGENDA_WRONG_DATE', 'Follow-up', 'done', '2026-07-31');

        $response = $this->actingAs($this->admin)->get($this->url([
            'tab' => 'agenda', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31',
            'project_id' => $this->project->id, 'coordinator_id' => $this->coordinator->id,
            'sales_user_id' => $this->sales->id, 'agenda_category' => 'Follow-up', 'agenda_status' => 'done',
        ]));

        $response->assertOk()->assertSee('AGENDA_MATCH');
        foreach (['AGENDA_WRONG_CATEGORY', 'AGENDA_WRONG_STATUS', 'AGENDA_WRONG_SALES', 'AGENDA_WRONG_PROJECT', 'AGENDA_WRONG_DATE'] as $excluded) {
            $response->assertDontSee($excluded);
        }
    }

    public function test_foreign_and_mismatched_explicit_scope_filters_are_forbidden(): void
    {
        foreach ([
            ['branch_id' => $this->foreignBranch->id],
            ['project_id' => $this->foreignProject->id],
            ['coordinator_id' => $this->historicalCoordinator->id],
            ['sales_user_id' => $this->foreignSales->id],
            ['coordinator_id' => $this->coordinator->id, 'sales_user_id' => $this->secondSales->id],
        ] as $filters) {
            $this->actingAs($this->admin)->get($this->url($filters))->assertForbidden();
        }
    }

    public function test_fee_detail_and_print_reject_foreign_branch_records(): void
    {
        $this->actingAs($this->admin)->get(route('sales-fee-reports.show', [
            $this->foreignSales,
            $this->foreignProject,
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
        ]))->assertForbidden();

        $this->actingAs($this->admin)->get(route('sales-fee-reports.print', [
            $this->foreignSales,
            $this->foreignProject,
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
        ]))->assertForbidden();
    }

    public function test_branch_manager_monitoring_rejects_foreign_branch_filters(): void
    {
        $branchManager = $this->user('branch_manager', $this->branch, 'Branch Manager Cabang');

        $this->actingAs($branchManager)->get($this->url([
            'branch_id' => $this->foreignBranch->id,
            'period_type' => 'custom',
        ]))->assertForbidden();
        $this->actingAs($branchManager)->get(route('sales-fee-reports.index', [
            'branch_id' => $this->foreignBranch->id,
            'period' => '2026-08',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
        ]))->assertForbidden();
    }

    public function test_report_tab_redirects_to_fee_report_preserving_dates_and_fee_report_remains_available(): void
    {
        $this->actingAs($this->admin)->get($this->url([
            'tab' => 'report', 'period' => '2026-08', 'date_from' => '2026-08-03', 'date_to' => '2026-08-20',
        ]))->assertRedirect(route('sales-fee-reports.index', [
            'period' => '2026-08', 'date_from' => '2026-08-03', 'date_to' => '2026-08-20',
        ]));

        $this->actingAs($this->admin)->get(route('sales-fee-reports.index', [
            'date_from' => '2026-08-01', 'date_to' => '2026-08-31',
        ]))->assertOk()->assertSee('Laporan Aktivitas Sales');
    }

    public function test_other_primary_roles_keep_existing_specialized_or_shared_dispatch(): void
    {
        $sales = $this->user('sales', $this->branch, 'Dispatch Sales');
        $this->assign($sales, $this->project);
        app(SalesPocketbookOnboardingService::class)->skip($sales);
        $coordinator = $this->user('sales_coordinator', $this->branch, 'Dispatch Coordinator');
        $supervisor = $this->user('supervisor', $this->branch, 'Dispatch Supervisor');
        $manager = $this->user('manager', $this->branch, 'Dispatch Manager');

        $this->actingAs($sales)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.sales-agenda');
        $this->actingAs($coordinator)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.coordinator-leads');
        $this->actingAs($supervisor)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.supervisor-monitoring');
        $this->actingAs($manager)->get(route('sales-pocketbook.index'))->assertOk()->assertViewIs('crm.sales-pocketbook.index');
    }

    public function test_fee_print_keeps_wysiwyg_a4_contract(): void
    {
        $response = $this->actingAs($this->admin)->get(route('sales-fee-reports.print', [
            $this->sales, $this->project, 'date_from' => '2026-08-01', 'date_to' => '2026-08-31',
        ]));

        $response->assertOk()
            ->assertSee('class="screen-toolbar screen-only"', false)
            ->assertSee('class="print-sheet"', false)
            ->assertSee('@page { size: A4 portrait; margin: 0; }', false)
            ->assertSee('.print-sheet { width: 210mm; min-height: auto; margin: 0; padding: 12mm; box-shadow: none; }', false);
    }

    public function test_branch_roles_cannot_widen_buku_saku_or_dana_talangan_with_global_scope_permissions(): void
    {
        $foreignLead = $this->lead($this->foreignSales, $this->foreignProject, 'LEAD_GLOBAL_SCOPE');
        DanaTalangan::create([
            'branch_id' => $this->foreignBranch->id,
            'project_id' => $this->foreignProject->id,
            'project_name' => $this->foreignProject->project_name,
            'tanggal' => '2026-08-10',
            'nama_konsumen' => 'Dana Global Scope',
            'status' => 'sanggup',
            'created_by' => $this->foreignSales->id,
        ]);

        foreach (['admin', 'branch_manager'] as $role) {
            $operator = $this->user($role, $this->branch, ucfirst($role).' Scope');
            $operator->role->permissions()->attach(Permission::query()
                ->whereIn('slug', ['sales_pocketbook.view_all', 'sales_pocketbook.export_all', 'bridge_fund.view_all', 'bridge_fund.manage_all'])
                ->pluck('id'));
            $operator = $operator->fresh('role.permissions');

            $this->assertFalse(app(SalesLeadPolicy::class)->view($operator, $foreignLead), $role);
            $this->actingAs($operator)->get(route('dana-talangan.index', ['branch_id' => $this->foreignBranch->id]))->assertForbidden();
        }
    }

    public function test_stale_global_grants_do_not_leak_foreign_owner_records_from_buku_saku_list_or_export(): void
    {
        $this->lead($this->sales, $this->project, 'LEAD_CURRENT_BRANCH_OWNER');
        $crossBranchLead = $this->lead($this->sales, $this->foreignProject, 'LEAD_CROSS_BRANCH_OWNER');
        $crossBranchAgenda = ContentItem::create([
            'branch_id' => $this->foreignBranch->id,
            'project_name' => $this->project->project_name,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'AGENDA_CROSS_BRANCH_OWNER',
            'scheduled_date' => '2026-08-10',
            'status' => 'done',
            'owner_user_id' => $this->sales->id,
            'created_by' => $this->sales->id,
        ]);

        foreach (['admin', 'branch_manager'] as $role) {
            $operator = $this->user($role, $this->branch, ucfirst($role).' Query Scope');
            if ($role === 'branch_manager') {
                $this->coordinator->update(['supervisor_user_id' => $operator->id]);
            }
            $operator->role->permissions()->attach(Permission::query()
                ->whereIn('slug', ['sales_pocketbook.view_all', 'sales_pocketbook.export_all'])
                ->pluck('id'));
            $operator = $operator->fresh('role.permissions');

            $list = $this->actingAs($operator)->get($this->url([
                'period_type' => 'custom',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
            ]));
            $list->assertOk();
            $list->assertDontSee($crossBranchLead->customer_name)->assertDontSee($crossBranchAgenda->title);

            $response = $this->actingAs($operator)->get(route('sales-pocketbook.export', [
                'period_type' => 'custom',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
            ]));
            $response->assertOk();
            $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
            $values = collect($workbook->getSheetByName('LEAD HARIAN')->toArray())->flatten()->implode('|');
            $this->assertStringNotContainsString($crossBranchLead->customer_name, $values, $role);
            $workbook->disconnectWorksheets();
        }
    }

    public function test_stale_global_work_planner_grant_cannot_open_foreign_detail_url(): void
    {
        $item = ContentItem::create([
            'branch_id' => $this->foreignBranch->id,
            'item_type' => 'task',
            'visibility' => 'personal',
            'title' => 'TASK_FOREIGN_GLOBAL_SCOPE',
            'scheduled_date' => '2026-08-10',
            'status' => 'todo',
            'created_by' => $this->admin->id,
        ]);
        $this->admin->role->permissions()->attach(Permission::query()->where('slug', 'work_planner.view_all')->firstOrFail());
        $admin = $this->admin->fresh('role.permissions');

        $this->actingAs($admin)->get(route('content-calendar.detail', $item))->assertForbidden();
    }

    public function test_stale_global_dana_actions_remain_dormant_or_forbidden_for_branch_roles(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        $item = DanaTalanganReconciliationItem::create([
            'spreadsheet_id' => 'sheet-test',
            'remote_row_number' => 4,
            'issue_code' => 'remote_create_pending_review',
            'safe_metadata' => ['payload_hash' => str_repeat('a', 64)],
            'status' => 'open',
            'identity_key' => 'remote-row-4',
        ]);

        foreach (['admin', 'branch_manager'] as $role) {
            $operator = $this->user($role, $this->branch, ucfirst($role).' Dana Scope');
            $operator->role->permissions()->syncWithoutDetaching(Permission::query()->where('slug', 'bridge_fund.manage_all')->pluck('id')->all());
            $operator = $operator->fresh('role.permissions');

            $this->actingAs($operator)->postJson(route('dana-talangan.sync'))->assertNotFound();
            $this->actingAs($operator)->getJson(route('dana-talangan.sync-status'))->assertNotFound();
            $this->actingAs($operator)->get(route('dana-talangan.reconciliation'))->assertNotFound();
            $this->actingAs($operator)->post(route('dana-talangan.reconciliation.approve', $item))->assertNotFound();
        }

        config(['oasis.spreadsheet_sync_enabled' => true]);
        foreach (['admin', 'branch_manager'] as $role) {
            $operator = $this->user($role, $this->branch, ucfirst($role).' Dana Active Scope');
            $operator->role->permissions()->syncWithoutDetaching(Permission::query()->where('slug', 'bridge_fund.manage_all')->pluck('id')->all());
            $operator = $operator->fresh('role.permissions');

            $this->actingAs($operator)->postJson(route('dana-talangan.sync'))->assertForbidden();
            $this->actingAs($operator)->getJson(route('dana-talangan.sync-status'))->assertForbidden();
            $this->actingAs($operator)->get(route('dana-talangan.reconciliation'))->assertForbidden();
            $this->actingAs($operator)->post(route('dana-talangan.reconciliation.approve', $item))->assertForbidden();
        }
    }

    public function test_branch_roles_cannot_mutate_current_buku_saku_records_with_stale_manage_permission(): void
    {
        $lead = $this->lead($this->sales, $this->project, 'LEAD_MUTATION_BOUNDARY');

        foreach (['admin', 'branch_manager'] as $role) {
            $operator = $this->user($role, $this->branch, ucfirst($role).' Mutation');
            $operator->branches()->updateExistingPivot($this->branch->id, ['can_edit' => true]);
            $operator->role->permissions()->attach(Permission::query()->where('slug', 'sales_pocketbook.manage_branch')->firstOrFail());
            $operator = $operator->fresh('role.permissions');

            $this->assertFalse(app(SalesLeadPolicy::class)->update($operator, $lead), $role);
            $this->assertFalse(app(SalesLeadPolicy::class)->create($operator), $role);
        }
    }

    private function url(array $query = []): string
    {
        return route('sales-pocketbook.index', $query + ['date_from' => '2026-08-01', 'date_to' => '2026-08-31']);
    }

    private function project(Branch $branch, string $name): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }

    private function user(string $role, Branch $branch, string $name, bool $active = true): User
    {
        $user = User::factory()->create([
            'name' => $name, 'role_id' => Role::query()->where('slug', $role)->value('id'), 'branch_id' => $branch->id,
            'is_active' => $active, 'account_status' => $active ? 'active' : 'inactive', 'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$branch->id => [
            'membership_role' => 'primary', 'can_view' => true, 'can_edit' => false, 'can_sync' => false, 'can_manage_members' => false,
        ]]);

        return $user;
    }

    private function assign(User $sales, LeadMaster $project): void
    {
        $sales->assignedProjects()->syncWithoutDetaching([$project->id => [
            'is_primary' => false, 'is_active' => true,
            'assignment_start_date' => today()->subMonth(), 'assignment_end_date' => today()->addMonth(),
        ]]);
    }

    private function mapping(User $coordinator, User $sales, bool $active = true, ?string $startedAt = null, ?string $endedAt = null): void
    {
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id, 'is_active' => $active,
            'started_at' => $startedAt ?? today()->subMonth(), 'ended_at' => $endedAt ?? today()->addMonth(),
        ]);
    }

    private function lead(User $sales, LeadMaster $project, string $name, string $source = 'Referensi', string $platform = 'Instagram', SalesLeadStatus $status = SalesLeadStatus::Discussion, string $date = '2026-08-10'): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id, 'project_id' => $project->id, 'sales_user_id' => $sales->id,
            'lead_date' => $date, 'customer_name' => $name, 'source' => $source, 'platform' => $platform,
            'current_status' => $status, 'created_by' => $sales->id,
        ]);
    }

    private function agenda(User $sales, LeadMaster $project, string $title, string $category, string $status, string $date = '2026-08-10'): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $project->branch_id, 'project_name' => $project->project_name,
            'item_type' => 'agenda', 'agenda_type' => ContentItem::SALES_AGENDA_TYPE, 'visibility' => 'personal',
            'title' => $title, 'scheduled_date' => $date, 'status' => $status, 'sales_activity_category' => $category,
            'location' => 'Lokasi Test', 'activity_result' => 'Hasil Test',
            'owner_user_id' => $sales->id, 'sales_project_id' => $project->id, 'created_by' => $sales->id,
        ]);
    }

    private function history(SalesLead $lead, SalesLeadStatus $status, string $changedAt, string $sourceId): void
    {
        DB::table('sales_lead_status_histories')->insert([
            'sales_lead_id' => $lead->id, 'branch_id' => $lead->branch_id, 'actor_id' => $this->admin->id,
            'status' => $status->value, 'source' => 'test', 'source_id' => $sourceId,
            'changed_at' => $changedAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
