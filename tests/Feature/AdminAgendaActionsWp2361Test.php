<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\OptimisticLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminAgendaActionsWp2361Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private LeadMaster $project;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-17 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->project = LeadMaster::create([
            'branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true,
        ]);
        $this->sales = $this->user('sales', 'Sales Solo', $this->branch);
        $this->sales->assignedProjects()->syncWithoutDetaching([$this->project->id => [
            'is_primary' => true, 'is_active' => true,
            'assignment_start_date' => today()->subMonth(), 'assignment_end_date' => today()->addMonth(),
        ]]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp2361_superadmin_sees_menu_and_can_move_and_delete_from_admin_view(): void
    {
        $superadmin = $this->user('superadmin', 'Super Admin', null);
        $agenda = $this->agenda('Kegiatan superadmin pindah');
        $toDelete = $this->agenda('Kegiatan superadmin hapus');

        $this->actingAs($superadmin)
            ->get(route('sales-pocketbook.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.index')
            ->assertSee('coordinator-agenda-menu', false)
            ->assertSee('Pindah tanggal')
            ->assertSee('Kegiatan superadmin pindah');

        $this->actingAs($superadmin)
            ->post(route('coordinator-agendas.move', $agenda), [
                'tanggal_tujuan' => '2026-12-18',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('2026-12-18', $agenda->fresh()->scheduled_date->toDateString());
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => ContentItem::class, 'subject_id' => $agenda->id, 'event' => 'agenda_moved_by_coordinator',
        ]);

        $this->actingAs($superadmin)
            ->delete(route('coordinator-agendas.delete', $toDelete), [
                'alasan' => 'Dobel',
                'expected_updated_at' => app(OptimisticLockService::class)->token($toDelete),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('content_items', ['id' => $toDelete->id]);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => ContentItem::class, 'subject_id' => $toDelete->id, 'event' => 'agenda_deleted_by_coordinator',
        ]);
    }

    public function test_wp2361_branch_operator_does_not_see_menu_or_pass_server_authorization(): void
    {
        $admin = $this->user('admin', 'Admin Cabang', $this->branch);
        $agenda = $this->agenda('Kegiatan admin cabang');

        $this->actingAs($admin)
            ->get(route('sales-pocketbook.index', ['tab' => 'agenda']))
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.admin-monitoring')
            ->assertSee('Kegiatan admin cabang')
            ->assertDontSee('coordinator-agenda-menu', false);

        $this->actingAs($admin)
            ->delete(route('coordinator-agendas.delete', $agenda), [
                'alasan' => 'Dobel',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();
    }

    private function agenda(string $title): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $this->branch->id,
            'project_name' => $this->project->project_name,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => $title,
            'scheduled_date' => '2026-12-17',
            'start_time' => '08:00',
            'end_time' => '09:00',
            'duration_minutes' => 60,
            'status' => 'planned',
            'owner_user_id' => $this->sales->id,
            'sales_project_id' => $this->project->id,
            'created_by' => $this->sales->id,
        ]);
    }

    private function user(string $role, string $name, ?Branch $branch): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'branch_id' => $branch?->id,
            'is_active' => true,
            'account_status' => 'active',
            'password_changed_at' => now(),
        ]);
        if ($branch !== null) {
            $user->branches()->syncWithoutDetaching([$branch->id => [
                'membership_role' => 'primary', 'can_view' => true, 'can_edit' => false, 'can_sync' => false, 'can_manage_members' => false,
            ]]);
        }

        return $user;
    }
}
