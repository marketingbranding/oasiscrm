<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\SalesPocketbookOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
