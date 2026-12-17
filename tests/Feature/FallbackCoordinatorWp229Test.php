<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CoordinatorReminderBandService;
use App\Services\FallbackCoordinatorService;
use App\Services\OptimisticLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class FallbackCoordinatorWp229Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private LeadMaster $project;

    private User $coordinator;

    private User $supervisor;

    private User $branchManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-11 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->coordinator = $this->user('sales_coordinator', 'Koordinator Solo');
        $this->supervisor = $this->user('supervisor', 'Maul Adi Abni');
        $this->branchManager = $this->user('branch_manager', 'Bima Cabang');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp229_spv_can_remind_add_activity_and_request_change_for_direct_sales(): void
    {
        $sales = $this->salesUnderSupervisor('Sales Langsung SPV');

        $this->assertTrue(app(FallbackCoordinatorService::class)->canActFor($this->supervisor, $sales));

        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$sales->id],
                'reason' => 'plan',
                'date' => '2026-08-11',
                'confirm_recent' => '1',
            ])
            ->assertRedirect();

        $reminder = UserNotification::where('user_id', $sales->id)
            ->where('type', 'coordinator_plan_reminder')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('Maul Adi Abni (SPV)', $reminder->message);

        $this->actingAs($this->supervisor)
            ->post(route('sales-agendas.store'), $this->agendaPayload($sales, 'Kunjungan dari SPV'))
            ->assertRedirect();

        $agenda = ContentItem::where('title', 'Kunjungan dari SPV')->firstOrFail();
        $this->assertSame($this->supervisor->id, (int) $agenda->created_by);
        $this->assertSame($sales->id, (int) $agenda->owner_user_id);

        $salesAgenda = $this->agendaAt($sales, 'Kegiatan buatan sales', '08:00', '09:00');
        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agendas.change-request', $salesAgenda), ['catatan' => 'Mohon ubah lokasi kegiatan ini.'])
            ->assertRedirect();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sales->id,
            'type' => 'coordinator_change_request',
        ]);
    }

    public function test_wp229_spv_rejected_when_sales_has_active_coordinator(): void
    {
        $sales = $this->salesUnderSupervisor('Sales Punya Koordinator');
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $sales->id]);

        $this->assertFalse(app(FallbackCoordinatorService::class)->canActFor($this->supervisor, $sales));

        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$sales->id],
                'reason' => 'plan',
            ])
            ->assertForbidden();

        $this->actingAs($this->supervisor)
            ->post(route('sales-agendas.store'), $this->agendaPayload($sales, 'Kunjungan SPV ditolak'))
            ->assertForbidden();
        $this->assertDatabaseMissing('content_items', ['title' => 'Kunjungan SPV ditolak']);

        $salesAgenda = $this->agendaAt($sales, 'Kegiatan sales berkoordinator', '08:00', '09:00');
        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agendas.change-request', $salesAgenda), ['catatan' => 'Mohon ubah kegiatan ini.'])
            ->assertForbidden();
    }

    public function test_wp229_bm_can_act_only_for_sales_directly_under_bm(): void
    {
        $direct = $this->salesUnderSupervisor('Sales Langsung BM', noSupervisor: true);
        $this->assertTrue(app(FallbackCoordinatorService::class)->canActFor($this->branchManager, $direct));

        $this->actingAs($this->branchManager)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$direct->id],
                'reason' => 'result',
                'confirm_recent' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($this->branchManager)
            ->post(route('sales-agendas.store'), $this->agendaPayload($direct, 'Kunjungan dari BM'))
            ->assertRedirect();
        $this->assertDatabaseHas('content_items', ['title' => 'Kunjungan dari BM', 'owner_user_id' => $direct->id]);
    }

    public function test_wp229_bm_rejected_for_sales_under_spv_or_coordinator(): void
    {
        $underSpv = $this->salesUnderSupervisor('Sales Punya SPV');
        $coordinated = $this->salesUnderSupervisor('Sales Punya Koordinator', noSupervisor: true);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $coordinated->id]);

        $service = app(FallbackCoordinatorService::class);
        $this->assertFalse($service->canActFor($this->branchManager, $underSpv));
        $this->assertFalse($service->canActFor($this->branchManager, $coordinated));

        $this->actingAs($this->branchManager)
            ->post(route('sales-agendas.store'), $this->agendaPayload($underSpv, 'Kunjungan BM ditolak SPV'))
            ->assertForbidden();
        $this->actingAs($this->branchManager)
            ->post(route('sales-agendas.store'), $this->agendaPayload($coordinated, 'Kunjungan BM ditolak koordinator'))
            ->assertForbidden();
    }

    public function test_wp229_g7_fallback_edits_only_own_activity_before_result(): void
    {
        $sales = $this->salesUnderSupervisor('Sales G7');
        $salesOwned = $this->agendaAt($sales, 'Kegiatan sales', '08:00', '09:00');
        $own = $this->agendaAt($sales, 'Kegiatan SPV', '10:00', '11:00', $this->supervisor);

        $payload = fn (ContentItem $agenda): array => [
            'sales_activity_category' => 'Canvassing',
            'title' => 'Judul hasil ubah',
            'start_time' => '13:00',
            'end_time' => '14:30',
            'location' => 'Kantor',
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ];

        $this->actingAs($this->supervisor)
            ->patch(route('sales-agendas.plan.update', $salesOwned), $payload($salesOwned))
            ->assertForbidden();

        $this->actingAs($this->supervisor)
            ->patch(route('sales-agendas.plan.update', $own), $payload($own))
            ->assertRedirect();
        $this->assertSame('Judul hasil ubah', $own->fresh()->title);

        $own->fresh()->update(['activity_result' => 'Sudah dikerjakan', 'status' => 'done']);
        $this->actingAs($this->supervisor)
            ->delete(route('sales-agendas.plan.destroy', $own), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($own->fresh()),
            ])
            ->assertForbidden();

        $this->actingAs($this->supervisor)
            ->patch(route('sales-agendas.update', $own), [
                'activity_result' => 'Atasan tidak boleh mengisi hasil.',
                'expected_updated_at' => app(OptimisticLockService::class)->token($own->fresh()),
            ])
            ->assertForbidden();
    }

    public function test_wp229_coordinator_action_still_works_as_before(): void
    {
        $sales = $this->salesUnderSupervisor('Sales Tim Koordinator');
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $sales->id]);

        $this->assertTrue(app(FallbackCoordinatorService::class)->canActFor($this->coordinator, $sales));

        $this->actingAs($this->coordinator)
            ->post(route('sales-agendas.store'), $this->agendaPayload($sales, 'Kunjungan koordinator'))
            ->assertRedirect();

        $this->actingAs($this->coordinator)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$sales->id],
                'reason' => 'result',
                'confirm_recent' => '1',
            ])
            ->assertRedirect();
    }

    public function test_wp229_spv_ui_shows_coordinator_actions_only_for_direct_sales(): void
    {
        $direct = $this->salesUnderSupervisor('Sales Langsung SPV');
        $coordinated = $this->salesUnderSupervisor('Sales Berkoordinator');
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $coordinated->id]);
        $this->agendaAt($direct, 'Kegiatan milik sales langsung', '08:00', '09:00');

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', ['view' => 'harian', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Ingatkan 1 sales')
            ->assertSee('team-activity', false);

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', [
                'view' => 'harian',
                'monitor_date' => '2026-08-11',
                'detail_sales_id' => $direct->id,
            ]))
            ->assertOk()
            ->assertSee('Aksi untuk sales')
            // WP-2.36: minta ubah kini di menu ⋯ per baris kegiatan.
            ->assertSee('⋯')
            ->assertDontSee('<h3>Minta ubah kegiatan</h3>', false);

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', [
                'view' => 'harian',
                'monitor_date' => '2026-08-11',
                'detail_sales_id' => $coordinated->id,
            ]))
            ->assertOk()
            ->assertDontSee('Aksi untuk sales');
    }

    public function test_wp229_bm_ui_shows_coordinator_actions_only_for_sales_direct_to_bm(): void
    {
        $directProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Langsung BM', 'is_active' => true]);
        $direct = $this->user('sales', 'Fatkhul Langsung BM');
        $direct->forceFill(['supervisor_user_id' => null])->save();
        $direct->assignedProjects()->attach($directProject, ['is_primary' => true, 'is_active' => true]);

        $underSpv = $this->salesUnderSupervisor('Sales Di Bawah SPV');
        $coordinated = $this->salesUnderSupervisor('Sales Berkoordinator');
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $coordinated->id]);
        $this->agendaAt($direct, 'Kegiatan milik sales langsung BM', '08:00', '09:00');
        ContentItem::create([
            'branch_id' => $this->branch->id,
            'sales_project_id' => $directProject->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Kegiatan minggu lalu tanpa rencana',
            'scheduled_date' => '2026-08-05',
            'start_time' => '08:00',
            'end_time' => '09:00',
            'duration_minutes' => 60,
            'status' => 'done',
            'owner_user_id' => $direct->id,
            'created_by' => $direct->id,
        ]);

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('Koordinator belum ada · 1 sales langsung ke BM')
            ->assertSee('BM hanya melihat, kecuali tim tanpa SPV')
            ->assertSee('Lihat Fatkhul');

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('Ingatkan 1 sales')
            ->assertSee('team-activity', false);

        $this->actingAs($this->branchManager)
            ->get(route('sales-pocketbook.index', [
                'tab' => 'today',
                'monitor_date' => '2026-08-11',
                'detail_sales_id' => $direct->id,
            ]))
            ->assertOk()
            ->assertSee('Aksi untuk sales')
            ->assertSee('langsung ke BM')
            // WP-2.36: minta ubah kini di menu ⋯ per baris kegiatan.
            ->assertSee('⋯');

        foreach ([$underSpv, $coordinated] as $sales) {
            $this->actingAs($this->branchManager)
                ->get(route('sales-pocketbook.index', [
                    'tab' => 'today',
                    'monitor_date' => '2026-08-11',
                    'detail_sales_id' => $sales->id,
                ]))
                ->assertOk()
                ->assertDontSee('Aksi untuk sales');
        }
    }

    public function test_wp229_reminder_band_and_wa_show_sender_name_and_position(): void
    {
        $sales = $this->salesUnderSupervisor('Sales Pita Kuning');
        $sales->forceFill(['phone' => '081234567890'])->save();

        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agenda-reminders.store'), [
                'sales_ids' => [$sales->id],
                'reason' => 'plan',
                'date' => '2026-08-11',
                'confirm_recent' => '1',
            ])
            ->assertRedirect();

        $band = app(CoordinatorReminderBandService::class)->forSales($sales);
        $this->assertNotNull($band);
        $this->assertStringContainsString('Maul Adi Abni (SPV)', $band['title']);
        $this->assertStringNotContainsString('(koordinator)', $band['title']);

        $this->actingAs($this->supervisor)
            ->get(route('sales-pocketbook.index', [
                'view' => 'harian',
                'monitor_date' => '2026-08-11',
                'detail_sales_id' => $sales->id,
            ]))
            ->assertOk()
            ->assertSee('wa.me/6281234567890?text=Saya%20Maul%20Adi%20Abni%20%28SPV%29.', false);
    }

    private function salesUnderSupervisor(string $name, bool $noSupervisor = false): User
    {
        $sales = $this->user('sales', $name);
        $sales->forceFill(['supervisor_user_id' => $noSupervisor ? null : $this->supervisor->id])->save();
        $sales->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);

        return $sales;
    }

    private function user(string $role, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role_id' => Role::where('slug', $role)->firstOrFail()->id,
            'branch_id' => $this->branch->id,
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$this->branch->id => ['can_view' => true, 'can_edit' => false, 'can_sync' => false]]);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function agendaPayload(User $sales, string $title): array
    {
        return [
            'operation_uuid' => (string) Str::uuid(),
            'sales_user_id' => $sales->id,
            'project_id' => $this->project->id,
            'scheduled_date' => '2026-08-11',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'sales_activity_category' => 'Canvassing',
            'title' => $title,
        ];
    }

    private function agendaAt(User $sales, string $title, string $start, string $end, ?User $createdBy = null): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $this->branch->id,
            'sales_project_id' => $this->project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => $title,
            'scheduled_date' => '2026-08-11',
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => Carbon::parse($start)->diffInMinutes(Carbon::parse($end)),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => ($createdBy ?? $sales)->id,
        ]);
    }
}
