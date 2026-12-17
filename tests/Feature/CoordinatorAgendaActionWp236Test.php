<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesAgendaEvidence;
use App\Models\SalesAgendaTask;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\OptimisticLockService;
use App\Services\SalesAgendaReceiptService;
use App\Services\SalesWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

class CoordinatorAgendaActionWp236Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private LeadMaster $project;

    private User $coordinator;

    private User $otherCoordinator;

    private User $supervisor;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-11 10:00:00', config('app.timezone')));
        $this->branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $this->coordinator = $this->user('sales_coordinator', 'Koordinator Solo');
        $this->otherCoordinator = $this->user('sales_coordinator', 'Koordinator Lain');
        $this->supervisor = $this->user('supervisor', 'SPV Solo');
        $this->superadmin = $this->user('superadmin', 'Superadmin');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_wp236_coordinator_moves_agenda_and_notifies_sales(): void
    {
        $sales = $this->teamSales('Sales Tim');
        $agenda = $this->agendaAt($sales, 'Kunjungan konsumen', '08:00', '09:00');

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->post(route('coordinator-agendas.move', $agenda), $this->movePayload($agenda, '2026-08-12'))
            ->assertRedirect();

        $this->assertSame('2026-08-12', CarbonImmutable::parse($agenda->fresh()->scheduled_date)->toDateString());
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => ContentItem::class,
            'subject_id' => $agenda->id,
            'event' => 'agenda_moved_by_coordinator',
        ]);
        $log = ActivityLog::where('event', 'agenda_moved_by_coordinator')->latest('id')->firstOrFail();
        $this->assertSame('2026-08-11', $log->properties['from_date']);
        $this->assertSame('2026-08-12', $log->properties['to_date']);
        $this->assertSame($this->coordinator->id, $log->properties['actor_id']);

        $notification = UserNotification::where('user_id', $sales->id)->where('type', 'coordinator_agenda_moved')->latest('id')->firstOrFail();
        $this->assertStringContainsString('memindahkan "Kunjungan konsumen"', $notification->message);
    }

    public function test_wp236_move_rejected_on_overlap_and_out_of_range(): void
    {
        $sales = $this->teamSales('Sales Bentrok');
        $agenda = $this->agendaAt($sales, 'Kegiatan asal', '08:00', '09:00');
        $this->agendaAt($sales, 'Kegiatan tujuan', '08:30', '09:30', null, '2026-08-12');

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->post(route('coordinator-agendas.move', $agenda), $this->movePayload($agenda, '2026-08-12'))
            ->assertSessionHasErrors('tanggal_tujuan');
        $this->assertSame('2026-08-11', CarbonImmutable::parse($agenda->fresh()->scheduled_date)->toDateString());

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->post(route('coordinator-agendas.move', $agenda), $this->movePayload($agenda, '2026-09-30'))
            ->assertSessionHasErrors('tanggal_tujuan');
    }

    public function test_wp236_delete_planned_without_evidence_removes_row_and_logs(): void
    {
        $sales = $this->teamSales('Sales Hapus');
        $agenda = $this->agendaAt($sales, 'Kegiatan dobel', '08:00', '09:00');
        $task = SalesAgendaTask::create([
            'content_item_id' => $agenda->id,
            'title' => 'Tugas kecil',
            'created_by' => $sales->id,
        ]);

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->delete(route('coordinator-agendas.delete', $agenda), $this->deletePayload($agenda, 'Dobel'))
            ->assertRedirect();

        $this->assertDatabaseMissing('content_items', ['id' => $agenda->id]);
        $this->assertDatabaseMissing('sales_agenda_tasks', ['id' => $task->id]);
        $log = ActivityLog::where('event', 'agenda_deleted_by_coordinator')->where('subject_id', $agenda->id)->latest('id')->firstOrFail();
        $this->assertSame('Kegiatan dobel', $log->properties['title']);
        $this->assertSame('Dobel', $log->properties['reason']);
        $this->assertSame($this->coordinator->id, $log->properties['actor_id']);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sales->id,
            'type' => 'coordinator_agenda_deleted',
        ]);
    }

    public function test_wp236_delete_done_with_evidence_cancels_and_keeps_evidence(): void
    {
        $sales = $this->teamSales('Sales Batal');
        $agenda = $this->agendaAt($sales, 'Sudah selesai', '08:00', '09:00');
        $agenda->forceFill(['status' => 'done', 'activity_result' => 'Sudah dikerjakan'])->save();
        $evidence = SalesAgendaEvidence::create([
            'content_item_id' => $agenda->id,
            'uploaded_by_user_id' => $sales->id,
            'original_name' => 'foto.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 10,
            'height' => 10,
            'size_bytes' => 10,
            'sha256' => str_repeat('a', 64),
        ]);

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->delete(route('coordinator-agendas.delete', $agenda), $this->deletePayload($agenda, 'Salah isi', 'Jam keliru'))
            ->assertRedirect();

        $this->assertSame('cancelled', $agenda->fresh()->status);
        $this->assertDatabaseHas('sales_agenda_evidences', ['id' => $evidence->id]);
        $log = ActivityLog::where('event', 'agenda_cancelled')->where('subject_id', $agenda->id)->latest('id')->firstOrFail();
        $this->assertSame('Salah isi', $log->properties['reason']);
        $notification = UserNotification::where('user_id', $sales->id)->where('type', 'coordinator_agenda_cancelled')->latest('id')->firstOrFail();
        $this->assertStringContainsString('Salah isi', $notification->message);
    }

    public function test_wp236_delete_requires_valid_reason(): void
    {
        $sales = $this->teamSales('Sales Alasan');
        $agenda = $this->agendaAt($sales, 'Kegiatan alasan', '08:00', '09:00');

        $this->actingAs($this->coordinator)
            ->from(route('sales-pocketbook.index'))
            ->delete(route('coordinator-agendas.delete', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertSessionHasErrors('alasan');
        $this->assertDatabaseHas('content_items', ['id' => $agenda->id]);
    }

    public function test_wp236_fallback_and_superadmin_rules(): void
    {
        $direct = $this->salesUnderSupervisor('Sales Langsung SPV');
        $directAgenda = $this->agendaAt($direct, 'Milik sales langsung', '08:00', '09:00');

        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agendas.move', $directAgenda), $this->movePayload($directAgenda, '2026-08-13'))
            ->assertRedirect();
        $this->assertSame('2026-08-13', CarbonImmutable::parse($directAgenda->fresh()->scheduled_date)->toDateString());

        $coordinated = $this->teamSales('Sales Berkoordinator');
        $coordinatedAgenda = $this->agendaAt($coordinated, 'Milik sales berkoordinator', '08:00', '09:00');
        $this->actingAs($this->supervisor)
            ->post(route('coordinator-agendas.move', $coordinatedAgenda), $this->movePayload($coordinatedAgenda, '2026-08-13'))
            ->assertForbidden();

        $this->actingAs($this->otherCoordinator)
            ->post(route('coordinator-agendas.move', $coordinatedAgenda), $this->movePayload($coordinatedAgenda, '2026-08-13'))
            ->assertForbidden();

        $this->actingAs($this->superadmin)
            ->post(route('coordinator-agendas.move', $coordinatedAgenda), $this->movePayload($coordinatedAgenda, '2026-08-13'))
            ->assertRedirect();
        $this->assertSame('2026-08-13', CarbonImmutable::parse($coordinatedAgenda->fresh()->scheduled_date)->toDateString());
    }

    public function test_wp236_sales_and_impersonation_cannot_use_coordinator_endpoints(): void
    {
        $sales = $this->teamSales('Sales Pemilik');
        $agenda = $this->agendaAt($sales, 'Kegiatan pemilik', '08:00', '09:00');

        $this->actingAs($sales)
            ->post(route('coordinator-agendas.move', $agenda), $this->movePayload($agenda, '2026-08-12'))
            ->assertForbidden();

        $this->actingAs($this->coordinator)
            ->withSession([
                'impersonation.original_user_id' => $this->coordinator->id,
                'impersonation.target_user_id' => $sales->id,
            ])
            ->delete(route('coordinator-agendas.delete', $agenda), $this->deletePayload($agenda, 'Dobel'))
            ->assertForbidden();
        $this->assertDatabaseHas('content_items', ['id' => $agenda->id]);
    }

    public function test_wp236_stale_expected_updated_at_is_conflict(): void
    {
        $sales = $this->teamSales('Sales Stale');
        $agenda = $this->agendaAt($sales, 'Kegiatan stale', '08:00', '09:00');

        $this->actingAs($this->coordinator)
            ->post(route('coordinator-agendas.move', $agenda), [
                'tanggal_tujuan' => '2026-08-12',
                'expected_updated_at' => '2000-01-01 00:00:00',
            ])
            ->assertSessionHas('conflict');
        $this->assertSame('2026-08-11', CarbonImmutable::parse($agenda->fresh()->scheduled_date)->toDateString());
    }

    public function test_wp236_submission_uses_break_excluded_minutes(): void
    {
        $this->setBreakExcludedFrom('2026-08-01');
        $sales = $this->user('sales', 'Sales Target');
        $this->agendaAt($sales, 'Seharian minus istirahat', '08:00', '16:00', null, '2026-08-10');

        try {
            app(SalesAgendaReceiptService::class)->submit($sales, CarbonImmutable::parse('2026-08-10'));
            $this->fail('Submit seharusnya ditolak karena baru 420 menit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rencana baru 420 dari 480 menit. Tambah 60 menit lagi untuk mengirim.', $exception->getMessage());
        }
    }

    public function test_wp236_cancelled_agenda_hidden_in_coordinator_daily_schedule(): void
    {
        $sales = $this->teamSales('Sales Jadwal');
        $cancelled = $this->agendaAt($sales, 'Kegiatan dibatalkan judul unik', '08:00', '09:00');
        $cancelled->forceFill(['status' => 'cancelled'])->save();
        $cancelled->logActivity('agenda_cancelled', ['reason' => 'Dobel', 'actor_id' => $this->coordinator->id]);
        $this->agendaAt($sales, 'Kegiatan aktif judul unik', '09:00', '10:00');

        $response = $this->actingAs($this->coordinator)->get(route('sales-pocketbook.index', [
            'tab' => 'today',
            'monitor_date' => '2026-08-11',
            'detail_sales_id' => $sales->id,
            'detail_date' => '2026-08-11',
        ]))->assertOk();

        $response->assertSee('1 kegiatan dibatalkan');
        $response->assertSee('Kegiatan aktif judul unik');
        $content = $response->getContent();
        $this->assertSame(1, substr_count((string) $content, 'Kegiatan dibatalkan judul unik'), 'Judul batal hanya di ringkasan, bukan baris jadwal.');
    }

    public function test_wp236_sales_daily_schedule_shows_break_note_and_cancelled_summary(): void
    {
        $this->setBreakExcludedFrom('2026-08-01');
        $sales = $this->user('sales', 'Sales Harian');
        $active = $this->agendaAt($sales, 'Kegiatan aktif harian', '08:00', '09:00');
        $cancelled = $this->agendaAt($sales, 'Kegiatan batal harian', '09:00', '10:00');
        $cancelled->forceFill(['status' => 'cancelled'])->save();
        $cancelled->logActivity('agenda_cancelled', ['reason' => 'Salah tanggal']);

        $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => '2026-08-11']))
            ->assertOk()
            ->assertSee('tidak dihitung')
            ->assertSee('1 kegiatan dibatalkan');
    }

    private function setBreakExcludedFrom(string $date): void
    {
        AppSetting::query()->updateOrCreate(
            ['key' => 'sales_agenda.break_excluded_from'],
            ['value' => $date, 'group' => 'sales_agenda'],
        );
        app(SalesWorkCalendarService::class)->forgetSettings();
    }

    private function teamSales(string $name): User
    {
        $sales = $this->user('sales', $name);
        SalesCoordinatorSales::create(['coordinator_user_id' => $this->coordinator->id, 'sales_user_id' => $sales->id]);

        return $sales;
    }

    private function salesUnderSupervisor(string $name): User
    {
        $sales = $this->user('sales', $name);
        $sales->forceFill(['supervisor_user_id' => $this->supervisor->id])->save();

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
        if ($role === 'sales') {
            $user->assignedProjects()->attach($this->project, ['is_primary' => true, 'is_active' => true]);
        }

        return $user;
    }

    private function agendaAt(User $sales, string $title, string $start, string $end, ?User $createdBy = null, string $date = '2026-08-11'): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $this->branch->id,
            'sales_project_id' => $this->project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => $title,
            'scheduled_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => Carbon::parse($start)->diffInMinutes(Carbon::parse($end)),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => ($createdBy ?? $sales)->id,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function movePayload(ContentItem $agenda, string $target): array
    {
        return [
            'tanggal_tujuan' => $target,
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda->fresh()),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function deletePayload(ContentItem $agenda, string $reason, ?string $note = null): array
    {
        return array_filter([
            'alasan' => $reason,
            'keterangan' => $note,
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda->fresh()),
        ], fn (mixed $value): bool => $value !== null);
    }
}
