<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesAgendaEvidence;
use App\Models\User;
use App\Services\SalesAgendaReceiptService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FreezesSalesAgendaTime;
use Tests\TestCase;

class SalesAgendaReceiptWorkflowTest extends TestCase
{
    use FreezesSalesAgendaTime, RefreshDatabase;

    public function test_summary_excludes_cancelled_carried_forward_and_extra_agendas(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agenda($owner, $branch, $date, 120);
        $this->agenda($owner, $branch, $date, 60, 'done');
        $this->agenda($owner, $branch, $date, 90, 'cancelled');
        $this->agenda($owner, $branch, $date, 30, 'rescheduled');
        $this->agenda($owner, $branch, $date, 180, 'done', true);

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(180, $summary['normal_minutes']);
        $this->assertSame(300, $summary['remaining_minutes']);
        $this->assertSame(2, $summary['agenda_count']);
        $this->assertSame(1, $summary['completed_count']);
        $this->assertSame(1, $summary['extra_count']);
        $this->assertFalse($summary['submitted']);
    }

    public function test_br_agenda_cancelled_is_excluded_from_receipt_minutes_and_counts(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agenda($owner, $branch, $date, 120);
        $this->agenda($owner, $branch, $date, 240, 'cancelled');

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(120, $summary['normal_minutes']);
        $this->assertSame(1, $summary['agenda_count']);
        $this->assertSame(0, $summary['completed_count']);
    }

    public function test_br51_late_activity_count_uses_scheduled_end_time_for_today(): void
    {
        [$owner, $branch] = $this->salesContext();
        $this->travelTo(CarbonImmutable::parse('2026-10-29 10:00:00', config('app.timezone')));
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '08:00', '09:00');
        $this->agendaAt($owner, $branch, $date, '10:30', '11:30');
        $this->agendaAt($owner, $branch, $date->subDay(), '10:00', '11:00');

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(1, $summary['late_activity_count']);
    }

    public function test_br218_agenda_after_working_hours_can_be_created(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $service = app(SalesAgendaReceiptService::class);

        $service->assertTimeSlotAvailable($owner, $date, '16:00', '21:00');
        $agenda = $this->agendaAt($owner, $branch, $date, '16:00', '21:00');

        $this->assertSame(300, $service->effectiveMinutes($date, $agenda->start_time, $agenda->end_time));
    }

    public function test_br218_store_range_17_to_21_is_240_minutes_and_17_to_2359_is_valid(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $service = app(SalesAgendaReceiptService::class);

        $service->assertTimeSlotAvailable($owner, $date, '17:00', '21:00');
        $agenda = $this->agendaAt($owner, $branch, $date, '17:00', '21:00');
        $this->assertSame(240, $agenda->duration_minutes);
        $service->assertTimeSlotAvailable($owner, $date, '21:00', '23:59');
    }

    public function test_br218_store_range_17_to_0000_is_rejected_with_exact_midnight_message(): void
    {
        [$owner] = $this->salesContext();

        $this->expectExceptionMessage('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
        app(SalesAgendaReceiptService::class)->assertTimeSlotAvailable($owner, CarbonImmutable::parse('2026-10-29'), '17:00', '00:00');
    }

    public function test_br218_overlap_message_contains_conflicting_title_and_time(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '17:00', '21:00');

        $this->expectExceptionMessage('Jam ini bentrok dengan agenda lain (Agenda 17:00 17:00–21:00). Pilih jam lain.');
        app(SalesAgendaReceiptService::class)->assertTimeSlotAvailable($owner, $date, '18:00', '22:00');
    }

    public function test_br218_agenda_minutes_are_minimal_and_can_exceed_target(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '08:00', '17:00');
        $service = app(SalesAgendaReceiptService::class);

        $this->assertTrue($service->canAddNormal($owner, $date, 60));
        $this->assertSame(540, $service->summarize($owner, $date)['normal_minutes']);
    }

    public function test_exact_target_can_be_submitted_once(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '08:00', '16:00');
        $service = app(SalesAgendaReceiptService::class);

        $submission = $service->submit($owner, $date);
        $sameSubmission = $service->submit($owner, $date);

        $this->assertSame($submission->id, $sameSubmission->id);
        $this->assertSame(1, SalesAgendaDaySubmission::query()->count());
        $this->assertSame(480, $submission->normal_minutes_at_submission);
        $this->assertFalse($service->canAddNormal($owner, $date, 30));
    }

    public function test_br218_submission_requires_minimal_target_with_new_message(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '08:00', '15:50');

        $this->expectExceptionMessage('Rencana baru 470 dari 480 menit. Tambah 10 menit lagi untuk mengirim.');

        app(SalesAgendaReceiptService::class)->submit($owner, $date);
    }

    public function test_br218_total_540_can_be_submitted(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '08:00', '16:00');
        $this->agendaAt($owner, $branch, $date, '16:00', '17:00');

        $submission = app(SalesAgendaReceiptService::class)->submit($owner, $date);

        $this->assertSame(540, $submission->normal_minutes_at_submission);
    }

    public function test_schedule_metadata_distinguishes_weekdays_friday_and_weekends(): void
    {
        [$owner] = $this->salesContext();
        $service = app(SalesAgendaReceiptService::class);

        $thursday = $service->schedule(CarbonImmutable::parse('2026-10-29'));
        $friday = $service->schedule(CarbonImmutable::parse('2026-10-30'));
        $sunday = $service->schedule(CarbonImmutable::parse('2026-11-01'));

        $this->assertFalse($thursday['is_weekend']);
        $this->assertSame('08:00', $thursday['start_time']);
        $this->assertSame('12:00', $thursday['break_start']);
        $this->assertSame('13:00', $thursday['break_end']);
        $this->assertTrue($thursday['requires_target']);

        $this->assertSame('07:30', $friday['start_time']);
        $this->assertSame('11:30', $friday['break_start']);
        $this->assertSame('13:00', $friday['break_end']);

        $this->assertTrue($sunday['is_weekend']);
        $this->assertNull($sunday['start_time']);
        $this->assertFalse($sunday['requires_target']);
        $this->assertSame(0, $service->summarize($owner, CarbonImmutable::parse('2026-11-01'))['target_minutes']);
    }

    public function test_weekend_summary_counts_all_agendas_without_treating_them_as_extra(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-11-01');
        $this->agenda($owner, $branch, $date, 120);
        $this->agenda($owner, $branch, $date, 60, 'done', true);

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(180, $summary['normal_minutes']);
        $this->assertSame(2, $summary['agenda_count']);
        $this->assertSame(1, $summary['completed_count']);
        $this->assertSame(0, $summary['extra_count']);
        $this->assertSame(0, $summary['remaining_minutes']);
    }

    public function test_br54_submitted_summary_uses_current_agenda_minutes_after_correction(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $date, '09:00', '17:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $owner->id,
            'scheduled_date' => $date,
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 480,
            'submitted_at' => now(),
        ]);
        $this->agendaAt($owner, $branch, $date, '16:00', '16:30');

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(480, $summary['target_minutes']);
        $this->assertSame(510, $summary['normal_minutes']);
        $this->assertSame(0, $summary['remaining_minutes']);
    }

    public function test_br218_schedule_rejects_crossing_midnight_slots(): void
    {
        [$owner] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-29');

        $this->expectExceptionMessage('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
        app(SalesAgendaReceiptService::class)->assertTimeSlotAvailable($owner, $date, '23:00', '00:00');
    }

    public function test_schedule_rejects_overlapping_slots(): void
    {
        [$owner, $branch] = $this->salesContext();
        $service = app(SalesAgendaReceiptService::class);
        $weekday = CarbonImmutable::parse('2026-10-29');
        $this->agendaAt($owner, $branch, $weekday, '09:00', '10:00');

        $this->expectExceptionMessage('Jam ini bentrok dengan agenda lain (Agenda 09:00 09:00–10:00). Pilih jam lain.');
        $service->assertTimeSlotAvailable($owner, $weekday, '09:30', '10:30');
    }

    public function test_schedule_allows_break_time_and_marks_break_agendas(): void
    {
        [$owner, $branch] = $this->salesContext();
        $service = app(SalesAgendaReceiptService::class);
        $date = CarbonImmutable::parse('2026-10-29');

        $service->assertTimeSlotAvailable($owner, $date, '12:00', '13:00');

        $agenda = $this->agendaAt($owner, $branch, $date, '12:00', '13:00');

        $this->assertTrue($service->isBreakAgenda($date, $agenda->start_time, $agenda->end_time));
        $this->assertSame(60, $service->effectiveMinutes($date, $agenda->start_time, $agenda->end_time));
    }

    public function test_effective_minutes_exclude_friday_break_for_crossing_agendas(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-30');
        $agenda = $this->agendaAt($owner, $branch, $date, '11:30', '13:30');
        $agendaBeforeBreak = $this->agendaAt($owner, $branch, $date, '11:00', '13:30');

        $service = app(SalesAgendaReceiptService::class);

        $this->assertSame(120, $service->effectiveMinutes($date, $agenda->start_time, $agenda->end_time));
        $this->assertSame(150, $service->effectiveMinutes($date, $agendaBeforeBreak->start_time, $agendaBeforeBreak->end_time));
    }

    public function test_friday_full_schedule_reaches_minimal_target(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-30');
        $this->agendaAt($owner, $branch, $date, '07:30', '17:00');

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(570, $summary['normal_minutes']);
        $this->assertSame(0, $summary['remaining_minutes']);
    }

    public function test_friday_schedule_starting_at_0800_still_exceeds_minimal_target(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-10-30');
        $this->agendaAt($owner, $branch, $date, '08:00', '17:00');

        $summary = app(SalesAgendaReceiptService::class)->summarize($owner, $date);

        $this->assertSame(540, $summary['normal_minutes']);
        $this->assertSame(0, $summary['remaining_minutes']);
    }

    public function test_br08_holiday_submission_requires_one_agenda_and_persists_free_day_marker(): void
    {
        [$owner, $branch] = $this->salesContext();
        Holiday::create(['date' => '2026-11-27', 'name' => 'Libur nasional']);
        $date = CarbonImmutable::parse('2026-11-27');
        $service = app(SalesAgendaReceiptService::class);

        $this->expectExceptionMessage('Agenda hari libur harus memiliki minimal satu agenda sebelum dikirim ke Koordinator.');
        $service->submit($owner, $date);

        $this->agendaAt($owner, $branch, $date, '10:00', '11:00');
        $submission = $service->submit($owner, $date);

        $this->assertFalse($submission->is_weekend);
        $this->assertTrue($submission->is_free_day);
        $this->assertSame(0, $submission->target_minutes);
    }

    public function test_weekend_submission_requires_one_agenda_and_persists_weekend_marker(): void
    {
        [$owner, $branch] = $this->salesContext();
        $date = CarbonImmutable::parse('2026-11-01');
        $service = app(SalesAgendaReceiptService::class);

        $this->expectExceptionMessage('Agenda akhir pekan harus memiliki minimal satu agenda sebelum dikirim ke Koordinator.');
        $service->submit($owner, $date);

        $this->agendaAt($owner, $branch, $date, '10:00', '11:00');
        $submission = $service->submit($owner, $date);

        $this->assertTrue($submission->is_weekend);
        $this->assertSame(0, $submission->target_minutes);
    }

    public function test_deferral_preserves_original_and_does_not_copy_evidence(): void
    {
        [$owner, $branch] = $this->salesContext();
        $agenda = $this->agenda($owner, $branch, CarbonImmutable::parse('2026-10-31'), 60);
        $agenda->update(['activity_result' => 'Belum selesai', 'status' => 'planned']);
        SalesAgendaEvidence::create([
            'content_item_id' => $agenda->id,
            'uploaded_by_user_id' => $owner->id,
            'storage_path' => 'agenda/test.webp',
            'original_name' => 'test.webp',
            'mime_type' => 'image/webp',
            'width' => 10,
            'height' => 10,
            'size_bytes' => 3,
            'sha256' => hash('sha256', 'test'),
        ]);

        $copy = app(SalesAgendaReceiptService::class)->deferToNextDay($owner, $agenda);

        $this->assertSame('rescheduled', $agenda->fresh()->status);
        $this->assertSame('2026-10-31', $agenda->fresh()->scheduled_date->toDateString());
        $this->assertSame($agenda->id, $copy->rescheduled_from_id);
        $this->assertSame('2026-11-01', $copy->scheduled_date->toDateString());
        $this->assertSame('planned', $copy->status);
        $this->assertNull($copy->activity_result);
        $this->assertNull($copy->completed_at);
        $this->assertCount(1, $agenda->fresh()->evidence);
        $this->assertCount(0, $copy->evidence);
    }

    public function test_submit_button_changelog_entry_is_idempotent_and_visible(): void
    {
        $title = 'Tombol kirim struk agenda kembali tampil';
        $migration = require database_path('migrations/2026_11_10_000001_add_sales_agenda_submit_button_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $role = Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Superadmin', 'is_superadmin' => true]);
        $superadmin = User::factory()->create(['role_id' => $role->id, 'password_changed_at' => now()]);

        $this->actingAs($superadmin)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SO', 'is_active' => true]);
        $owner = User::factory()->create(['branch_id' => $branch->id]);

        return [$owner, $branch];
    }

    private function agenda(User $owner, Branch $branch, CarbonImmutable $date, int $duration, string $status = 'planned', bool $outsideSchedule = false): ContentItem
    {
        $start = CarbonImmutable::createFromTime(9, 0);
        $end = $start->addMinutes($duration);

        return ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda '.$duration,
            'sales_activity_category' => 'Follow-up',
            'scheduled_date' => $date,
            'start_time' => $start->format('H:i'),
            'end_time' => $end->format('H:i'),
            'duration_minutes' => $duration,
            'status' => $status,
            'is_outside_schedule' => $outsideSchedule,
            'owner_user_id' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    private function agendaAt(User $owner, Branch $branch, CarbonImmutable $date, string $start, string $end): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda '.$start,
            'sales_activity_category' => 'Follow-up',
            'scheduled_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => CarbonImmutable::parse($start)->diffInMinutes(CarbonImmutable::parse($end)),
            'status' => 'planned',
            'owner_user_id' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }
}
