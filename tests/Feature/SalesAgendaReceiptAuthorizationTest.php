<?php

namespace Tests\Feature;

use App\Http\Requests\Crm\UpdateSubmittedSalesAgendaRequest;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesAgendaEvidence;
use App\Models\SalesAgendaRevision;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\OptimisticLockService;
use App\Services\SalesAgendaReceiptService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FreezesSalesAgendaTime;
use Tests\TestCase;

class SalesAgendaReceiptAuthorizationTest extends TestCase
{
    use FreezesSalesAgendaTime, RefreshDatabase;

    public function test_adding_agenda_preserves_today_and_future_workspace_dates_in_redirects(): void
    {
        [$sales] = $this->salesContext();
        $today = CarbonImmutable::today(config('app.timezone'));

        foreach ([$today, $today->addDay()] as $date) {
            $this->actingAs($sales)
                ->post(route('sales-agendas.store'), [
                    'scheduled_date' => $date->toDateString(),
                    'start_time' => '08:00',
                    'end_time' => '09:00',
                    'sales_activity_category' => 'Follow-up',
                    'title' => 'Agenda '.$date->toDateString(),
                ])
                ->assertRedirect(route('sales-agendas.index', ['work_date' => $date->toDateString()]));
        }
    }

    public function test_adding_agenda_from_receipt_preview_returns_to_the_resumable_draft(): void
    {
        [$sales] = $this->salesContext();
        $date = CarbonImmutable::today(config('app.timezone'))->toDateString();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => $date,
                'start_time' => '08:00',
                'end_time' => '09:00',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda dari struk',
                'receipt_context' => '1',
            ])
            ->assertRedirect(route('sales-agendas.index', [
                'work_date' => $date,
                'resume_receipt' => '1',
            ]));

        $this->assertDatabaseHas('content_items', [
            'title' => 'Agenda dari struk',
            'status' => 'planned',
        ]);
    }

    public function test_new_agenda_requires_start_and_end_time(): void
    {
        [$sales, $project] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-31',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda tanpa waktu',
            ])
            ->assertSessionHasErrors(['start_time', 'end_time']);

        $this->assertDatabaseCount('content_items', 0);
        $this->assertNotNull($project);
    }

    public function test_new_agenda_rejects_duration_that_is_not_a_multiple_of_five(): void
    {
        [$sales] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-29',
                'start_time' => '09:00',
                'end_time' => '09:07',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda durasi tidak valid',
            ])
            ->assertSessionHasErrors(['end_time']);

        $this->assertDatabaseMissing('content_items', ['title' => 'Agenda durasi tidak valid']);
    }

    public function test_new_agenda_accepts_a_valid_custom_duration_from_the_resolved_end_time(): void
    {
        [$sales] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-29',
                'start_time' => '09:00',
                'end_time' => '12:00',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda custom 180 menit',
                'custom_duration_minutes' => '180',
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']))
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('content_items', [
            'title' => 'Agenda custom 180 menit',
            'duration_minutes' => 180,
        ]);
    }

    public function test_new_weekday_agenda_can_be_created_during_break_time(): void
    {
        [$sales, $project] = $this->salesContext();
        $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-29',
                'start_time' => '09:30',
                'end_time' => '10:30',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda tumpang tindih',
            ])
            ->assertSessionHasErrors(['end_time']);

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-29',
                'start_time' => '12:00',
                'end_time' => '13:00',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda jam istirahat',
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']))
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('content_items', [
            'title' => 'Agenda jam istirahat',
            'duration_minutes' => 60,
            'is_outside_schedule' => false,
        ]);
    }

    public function test_capacity_uses_effective_minutes_for_a_cross_break_agenda(): void
    {
        [$sales, $project] = $this->salesContext();
        $date = '2026-10-30';
        $this->agendaAt($sales, $project, $date, '07:30', '10:30');
        $this->agendaAt($sales, $project, $date, '10:30', '11:00');
        $this->agendaAt($sales, $project, $date, '13:30', '17:00');

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => $date,
                'start_time' => '11:00',
                'end_time' => '13:30',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda melintasi istirahat',
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => $date]))
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('content_items', [
            'title' => 'Agenda melintasi istirahat',
            'duration_minutes' => 150,
            'is_outside_schedule' => false,
        ]);
    }

    public function test_weekend_agenda_can_be_created_without_weekday_target(): void
    {
        [$sales, $project] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-11-01',
                'start_time' => '20:00',
                'end_time' => '21:00',
                'sales_activity_category' => 'TikTok Live',
                'title' => 'TikTok Live akhir pekan',
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-11-01']))
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('content_items', [
            'title' => 'TikTok Live akhir pekan',
            'scheduled_date' => '2026-11-01 00:00:00',
            'duration_minutes' => 60,
            'is_outside_schedule' => false,
        ]);
    }

    public function test_owner_can_submit_exact_target_and_new_agenda_becomes_additional(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '08:00', '17:00');

        $this->actingAs($sales)
            ->post(route('sales-agendas.submit'), ['scheduled_date' => '2026-10-29'])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']));

        $this->assertDatabaseHas('sales_agenda_day_submissions', [
            'owner_user_id' => $sales->id,
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 540,
        ]);

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => '2026-10-29',
                'start_time' => '17:00',
                'end_time' => '17:30',
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda tambahan',
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']));

        $this->assertDatabaseHas('content_items', [
            'title' => 'Agenda tambahan',
            'is_outside_schedule' => true,
        ]);
        $this->assertSame(540, $agenda->fresh()->duration_minutes);
    }

    public function test_owner_can_edit_a_planned_agenda_before_submission_and_duration_is_recalculated(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Agenda diperbarui',
                'start_time' => '10:00',
                'end_time' => '12:00',
                'location' => 'Jabung Malang',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']));

        $this->assertDatabaseHas('content_items', [
            'id' => $agenda->id,
            'title' => 'Agenda diperbarui',
            'sales_activity_category' => 'Canvassing',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'duration_minutes' => 120,
            'location' => 'Jabung Malang',
            'status' => 'planned',
        ]);
    }

    public function test_owner_can_delete_a_planned_agenda_before_submission(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']));

        $this->assertDatabaseMissing('content_items', ['id' => $agenda->id]);
    }

    /** BR-07: A planned outside-schedule agenda without evidence or result may be deleted by its Sales owner. */
    public function test_br07_sales_owner_can_delete_planned_outside_schedule_agenda_without_evidence_or_result(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $agenda->update(['is_outside_schedule' => true]);

        $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('content_items', ['id' => $agenda->id]);
    }

    /** BR-07: Submitted outside-schedule planned agenda without evidence/result remains deletable by its owner. */
    public function test_br07_submitted_outside_schedule_planned_agenda_without_evidence_or_result_can_be_deleted(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $agenda->update(['is_outside_schedule' => true]);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('content_items', ['id' => $agenda->id]);
    }

    /** BR-07: Submitted outside-schedule agendas with result are cancelled and require a reason. */
    public function test_br07_submitted_outside_schedule_agenda_with_result_requires_reason_and_cancels(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $agenda->update(['is_outside_schedule' => true, 'activity_result' => 'Sudah dikunjungi.']);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
                'reason' => 'Pendek',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'])
            ->assertJsonPath('errors.reason.0', 'Alasan pembatalan minimal 10 karakter.');

        $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
                'reason' => 'Kegiatan tambahan dibatalkan.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'status' => 'cancelled']);
    }

    /** BR-07: A completed outside-schedule agenda is cancelled with a reason even without evidence/result. */
    public function test_br07_done_outside_schedule_agenda_without_evidence_or_result_is_cancelled_with_reason(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $agenda->update(['is_outside_schedule' => true, 'status' => 'done']);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
                'reason' => 'Kegiatan tambahan dikoreksi.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'status' => 'cancelled']);
    }

    public function test_br07_evidence_or_result_requires_reason_and_cancels_instead_of_deleting(): void
    {
        [$sales, $project] = $this->salesContext();
        $withResult = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $withResult->update(['is_outside_schedule' => true, 'activity_result' => 'Sudah dikunjungi.']);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $withResult), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($withResult),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'])
            ->assertJsonPath('errors.reason.0', 'Alasan pembatalan wajib diisi.');

        $this->assertDatabaseHas('content_items', ['id' => $withResult->id, 'status' => 'planned']);

        $withPhoto = $this->agendaAt($sales, $project, '2026-11-18', '20:00', '21:00');
        $withPhoto->update(['is_outside_schedule' => true]);
        SalesAgendaEvidence::create([
            'content_item_id' => $withPhoto->id,
            'uploaded_by_user_id' => $sales->id,
            'storage_path' => 'agenda/photo.jpg',
            'original_name' => 'photo.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 10,
            'height' => 10,
            'size_bytes' => 100,
            'sha256' => hash('sha256', 'photo'),
        ]);

        $response = $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $withPhoto), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($withPhoto),
                'reason' => 'Kegiatan dibatalkan karena jadwal berubah.',
            ])
            ->assertRedirect();

        $response->assertSessionHas('success', 'Agenda berhasil dibatalkan.');
        $this->assertDatabaseHas('content_items', ['id' => $withPhoto->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $withPhoto->id, 'event' => 'agenda_cancelled']);
        $this->assertDatabaseCount('content_items', 2);
    }

    /** BR-07: A submitted normal agenda remains blocked through the Sales plan delete endpoint. */
    public function test_br07_submitted_normal_agenda_remains_unchanged_and_cannot_be_deleted(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'status' => 'planned']);
    }

    public function test_br07_normal_planned_agenda_behavior_remains_unchanged(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');

        $this->actingAs($sales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('content_items', ['id' => $agenda->id]);
    }

    /** BR-07: The not.impersonating route boundary still rejects agenda mutation while impersonating. */
    public function test_br07_impersonating_sales_cannot_delete_outside_schedule_agenda(): void
    {
        [$sales, $project] = $this->salesContext();
        $superadminRole = Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Superadmin']);
        $superadmin = User::factory()->create([
            'role_id' => $superadminRole->id,
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $agenda->update(['is_outside_schedule' => true]);

        $this->actingAs($superadmin)
            ->withSession([
                'impersonation.original_user_id' => $superadmin->id,
                'impersonation.target_user_id' => $sales->id,
                'impersonation.started_at' => now()->timestamp,
            ])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'status' => 'planned']);
    }

    public function test_editing_an_agenda_excludes_itself_from_overlap_but_rejects_other_overlap(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');
        $other = $this->agendaAt($sales, $project, '2026-10-29', '11:00', '12:00');

        $this->actingAs($sales)
            ->patch(route('sales-agendas.plan.update', $agenda), [
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda tetap di slot sendiri',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-29']));

        $this->actingAs($sales)
            ->patch(route('sales-agendas.plan.update', $agenda->fresh()), [
                'sales_activity_category' => 'Follow-up',
                'title' => 'Agenda bentrok',
                'start_time' => '11:30',
                'end_time' => '12:30',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda->fresh()),
            ])
            ->assertSessionHasErrors('end_time');

        $this->assertSame('Agenda tetap di slot sendiri', $agenda->fresh()->title);
        $this->assertSame('11:00', substr((string) $other->fresh()->start_time, 0, 5));
    }

    public function test_br04_submitted_correction_uses_historical_target_after_setting_change(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '08:00', '16:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $agenda->scheduled_date,
            'target_minutes' => 420,
            'normal_minutes_at_submission' => 420,
            'submitted_at' => now(),
        ]);

        DB::table('app_settings')->insert([
            'key' => 'sales_agenda.target_minutes',
            'value' => json_encode(480),
            'group' => 'sales_agenda',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('sales_agenda.target_minutes');

        $this->assertTrue(app(SalesAgendaReceiptService::class)->canUpdateNormal(
            $sales,
            CarbonImmutable::parse($agenda->scheduled_date),
            $agenda->id,
            540,
            480,
        ));
    }

    public function test_submitted_agenda_cannot_be_edited_or_deleted(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '08:00', '17:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $agenda->scheduled_date,
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 480,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Tidak boleh berubah',
                'start_time' => '08:00',
                'end_time' => '17:00',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertStatus(422);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'title' => 'Agenda 08:00']);
    }

    public function test_processed_agenda_statuses_cannot_be_edited_or_deleted_before_submission(): void
    {
        [$sales, $project] = $this->salesContext();

        foreach (['done', 'cancelled', 'rescheduled'] as $status) {
            $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');
            $agenda->update(['status' => $status]);

            $this->actingAs($sales)
                ->withHeaders(['Accept' => 'application/json'])
                ->patch(route('sales-agendas.plan.update', $agenda), [
                    'sales_activity_category' => 'Canvassing',
                    'title' => 'Tidak boleh berubah',
                    'start_time' => '09:00',
                    'end_time' => '10:00',
                    'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
                ])
                ->assertStatus(422);

            $this->actingAs($sales)
                ->withHeaders(['Accept' => 'application/json'])
                ->delete(route('sales-agendas.plan.destroy', $agenda), [
                    'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
                ])
                ->assertStatus(422);

            $this->assertDatabaseHas('content_items', [
                'id' => $agenda->id,
                'status' => $status,
                'title' => 'Agenda 09:00',
            ]);
        }
    }

    public function test_br07_sales_cannot_delete_sales_agenda_through_content_calendar_route(): void
    {
        [$sales, $project] = $this->salesContext();
        $submitted = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        $done = $this->agendaAt($sales, $project, '2026-11-18', '11:00', '12:00');
        $otherSales = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $other = $this->agendaAt($otherSales, $project, '2026-11-18', '13:00', '14:00');
        $done->update(['status' => 'done']);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 120,
            'submitted_at' => now(),
        ]);

        foreach ([$submitted, $done, $other] as $agenda) {
            $this->actingAs($sales)
                ->delete(route('content-calendar.destroy', $agenda))
                ->assertForbidden();
        }

        $this->assertDatabaseHas('content_items', ['id' => $submitted->id, 'status' => 'planned']);
        $this->assertDatabaseHas('content_items', ['id' => $done->id, 'status' => 'done']);
        $this->assertDatabaseHas('content_items', ['id' => $other->id, 'status' => 'planned']);
    }

    public function test_br07_work_planner_manage_all_cannot_delete_sales_owner_plan(): void
    {
        [$sales, $project] = $this->salesContext();
        $pusatRole = Role::firstOrCreate(['slug' => 'pusat'], ['name' => 'Pusat']);
        $pusat = User::factory()->create([
            'role_id' => $pusatRole->id,
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $pusat->role->permissions()->syncWithoutDetaching(
            Permission::query()->where('slug', 'work_planner.manage_all')->pluck('id')->all(),
        );
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');

        $this->actingAs($pusat)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'status' => 'planned']);
    }

    public function test_non_owner_cannot_edit_or_delete_another_sales_agenda(): void
    {
        [$sales, $project] = $this->salesContext();
        $otherSales = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');

        $this->actingAs($otherSales)
            ->patch(route('sales-agendas.plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Tidak boleh',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->actingAs($otherSales)
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id]);
    }

    public function test_stale_edit_and_delete_return_conflict_without_mutating_the_agenda(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-10-29', '09:00', '10:00');
        $staleToken = app(OptimisticLockService::class)->token($agenda);
        $agenda->forceFill(['title' => 'Sudah diubah pihak lain', 'updated_at' => now()->addSecond()])->save();

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Perubahan stale',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'expected_updated_at' => $staleToken,
            ])
            ->assertStatus(409);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->delete(route('sales-agendas.plan.destroy', $agenda), [
                'expected_updated_at' => $staleToken,
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'title' => 'Sudah diubah pihak lain']);
    }

    public function test_br_submitted_update_validation_messages_are_indonesian(): void
    {
        $request = new UpdateSubmittedSalesAgendaRequest;
        $messages = $request->messages();

        $this->assertSame('Kategori kegiatan wajib dipilih.', $messages['sales_activity_category.required']);
        $this->assertSame('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.', $messages['end_time.after']);
        $this->assertSame('Token pembaruan agenda tidak valid.', $messages['expected_updated_at.max']);
    }

    public function test_br_submitted_owner_can_edit_today_with_reason_and_audit_revision(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)
            ->patch(route('sales-agendas.submitted-plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Agenda diperbaiki',
                'start_time' => '10:00',
                'end_time' => '12:00',
                'location' => 'Kantor',
                'reason' => 'Koreksi jadwal dan lokasi agenda',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-11-18']));

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.submitted-plan.update', $agenda->fresh()), [
                'sales_activity_category' => 'Canvassing',
                'title' => 'Agenda diperbaiki',
                'start_time' => '10:00',
                'end_time' => '12:00',
                'location' => 'Kantor',
                'reason' => '',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda->fresh()),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'])
            ->assertJsonPath('errors.reason.0', 'Alasan perubahan wajib diisi.');

        $this->assertDatabaseHas('content_items', [
            'id' => $agenda->id,
            'title' => 'Agenda diperbaiki',
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);
        $revision = SalesAgendaRevision::query()->where('content_item_id', $agenda->id)->sole();
        $this->assertSame('Follow-up', $revision->before_snapshot['sales_activity_category']);
        $this->assertSame('Canvassing', $revision->after_snapshot['sales_activity_category']);
        $this->assertSame('09:00', substr((string) $revision->before_snapshot['start_time'], 0, 5));
        $this->assertSame('10:00', substr((string) $revision->after_snapshot['start_time'], 0, 5));
    }

    public function test_br_submitted_edit_rejects_rescheduled_but_preserves_outside_schedule_semantics(): void
    {
        [$sales, $project] = $this->salesContext();
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 120,
            'submitted_at' => now(),
        ]);
        $rescheduled = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        $rescheduled->forceFill(['status' => 'rescheduled'])->save();

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.submitted-plan.update', $rescheduled), [
                'sales_activity_category' => 'Canvassing', 'title' => 'Tidak boleh dikoreksi',
                'start_time' => '10:00', 'end_time' => '11:00', 'reason' => 'Alasan perubahan agenda',
                'expected_updated_at' => app(OptimisticLockService::class)->token($rescheduled),
            ])
            ->assertStatus(422);
        $this->assertDatabaseMissing('sales_agenda_revisions', ['content_item_id' => $rescheduled->id]);

        $outside = $this->agendaAt($sales, $project, '2026-11-18', '18:00', '19:00');
        $outside->forceFill(['is_outside_schedule' => true])->save();
        $this->actingAs($sales)
            ->patch(route('sales-agendas.submitted-plan.update', $outside), [
                'sales_activity_category' => 'Canvassing', 'title' => 'Kegiatan tambahan dikoreksi',
                'start_time' => '19:00', 'end_time' => '20:00', 'reason' => 'Koreksi agenda tambahan',
                'expected_updated_at' => app(OptimisticLockService::class)->token($outside),
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('content_items', ['id' => $outside->id, 'title' => 'Kegiatan tambahan dikoreksi', 'is_outside_schedule' => true]);
    }

    public function test_br_revision_history_survives_agenda_deletion(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaRevision::create([
            'content_item_id' => $agenda->id,
            'actor_user_id' => $sales->id,
            'reason' => 'Riwayat koreksi tetap disimpan',
            'before_snapshot' => ['title' => 'Sebelum'],
            'after_snapshot' => ['title' => 'Sesudah'],
        ]);

        $agenda->delete();

        $this->assertDatabaseHas('sales_agenda_revisions', [
            'actor_user_id' => $sales->id,
            'reason' => 'Riwayat koreksi tetap disimpan',
        ]);
        $this->assertDatabaseCount('sales_agenda_revisions', 1);
    }

    public function test_br_submitted_edit_preserves_submission_snapshot_and_notifies_monitoring_scope(): void
    {
        [$sales, $project] = $this->salesContext();
        $coordinatorRole = Role::firstOrCreate(['slug' => 'sales_coordinator'], ['name' => 'Sales Coordinator']);
        $coordinator = User::factory()->create([
            'role_id' => $coordinatorRole->id,
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $coordinator->role->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('slug', ['sales_pocketbook.view_team'])->pluck('id')->all(),
        );
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 420,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $this->actingAs($sales)->patch(route('sales-agendas.submitted-plan.update', $agenda), [
            'sales_activity_category' => 'Canvassing', 'title' => 'Agenda diperbarui', 'start_time' => '10:00', 'end_time' => '11:00',
            'reason' => 'Koreksi waktu agenda', 'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ])->assertRedirect();

        $this->assertDatabaseHas('sales_agenda_day_submissions', [
            'owner_user_id' => $sales->id,
            'target_minutes' => 420,
            'normal_minutes_at_submission' => 60,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $coordinator->id,
            'type' => 'agenda_schedule_revised',
            'message' => $sales->name.' mengubah agenda Agenda diperbarui: Koreksi waktu agenda',
        ]);
    }

    public function test_br_submitted_edit_rejects_stale_token_and_overlap_without_mutation(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        $other = $this->agendaAt($sales, $project, '2026-11-18', '11:00', '12:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 120,
            'submitted_at' => now(),
        ]);
        $staleToken = app(OptimisticLockService::class)->token($agenda);
        $agenda->forceFill(['title' => 'Sudah berubah', 'updated_at' => now()->addSecond()])->save();

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.submitted-plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing', 'title' => 'Perubahan stale', 'start_time' => '09:00', 'end_time' => '10:00',
                'reason' => 'Alasan perubahan agenda', 'expected_updated_at' => $staleToken,
            ])
            ->assertStatus(409);

        $this->actingAs($sales)
            ->withHeaders(['Accept' => 'application/json'])
            ->patch(route('sales-agendas.submitted-plan.update', $agenda->fresh()), [
                'sales_activity_category' => 'Canvassing', 'title' => 'Agenda bentrok', 'start_time' => '10:30', 'end_time' => '11:30',
                'reason' => 'Alasan perubahan agenda', 'expected_updated_at' => app(OptimisticLockService::class)->token($agenda->fresh()),
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('content_items', ['id' => $agenda->id, 'title' => 'Sudah berubah']);
        $this->assertDatabaseMissing('sales_agenda_revisions', ['content_item_id' => $agenda->id]);
        $this->assertSame('11:00', substr((string) $other->fresh()->start_time, 0, 5));
    }

    public function test_br_submitted_agenda_edit_requires_reason_and_rejects_yesterday(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-18',
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $payload = [
            'sales_activity_category' => 'Canvassing',
            'title' => 'Ditolak',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ];
        $this->actingAs($sales)->patch(route('sales-agendas.submitted-plan.update', $agenda), $payload)->assertSessionHasErrors('reason');

        $agenda->update(['scheduled_date' => '2026-11-17']);
        SalesAgendaDaySubmission::query()->where('owner_user_id', $sales->id)->delete();
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => '2026-11-17',
            'target_minutes' => 60,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);

        $payload['reason'] = 'Alasan perubahan agenda yang cukup';
        $this->actingAs($sales)->patch(route('sales-agendas.submitted-plan.update', $agenda->fresh()), $payload)->assertSessionHasErrors('agenda');
    }

    public function test_br_submitted_agenda_edit_rejects_completed_cancelled_and_over_target_minutes(): void
    {
        [$sales, $project] = $this->salesContext();
        foreach (['done', 'cancelled'] as $status) {
            $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
            $agenda->update(['status' => $status]);
            SalesAgendaDaySubmission::create([
                'owner_user_id' => $sales->id,
                'scheduled_date' => '2026-11-18',
                'target_minutes' => 480,
                'normal_minutes_at_submission' => 60,
                'submitted_at' => now(),
            ]);
            $this->actingAs($sales)->patch(route('sales-agendas.submitted-plan.update', $agenda), [
                'sales_activity_category' => 'Canvassing', 'title' => 'Ditolak', 'start_time' => '10:00', 'end_time' => '11:00',
                'reason' => 'Alasan perubahan agenda yang cukup', 'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])->assertSessionHasErrors('agenda');
            SalesAgendaDaySubmission::query()->where('owner_user_id', $sales->id)->delete();
        }

        $agenda = $this->agendaAt($sales, $project, '2026-11-18', '09:00', '10:00');
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id, 'scheduled_date' => '2026-11-18', 'target_minutes' => 60,
            'normal_minutes_at_submission' => 60, 'submitted_at' => now(),
        ]);
        $this->actingAs($sales)->patch(route('sales-agendas.submitted-plan.update', $agenda), [
            'sales_activity_category' => 'Canvassing', 'title' => 'Terlalu panjang', 'start_time' => '09:00', 'end_time' => '18:00',
            'reason' => 'Alasan perubahan agenda yang cukup', 'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
        ])->assertSessionHasErrors('agenda');
    }

    public function test_submitted_agenda_can_be_completed_and_receive_evidence(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, 60);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $agenda->scheduled_date,
            'target_minutes' => 420,
            'normal_minutes_at_submission' => 420,
            'submitted_at' => now(),
        ]);

        $this->assertFalse(app(SalesAgendaReceiptService::class)->isScheduleEditable($sales, $agenda));
        $this->assertFalse($agenda->fresh()->isFinished());
    }

    public function test_owner_can_defer_an_agenda_to_the_next_day_as_a_linked_copy(): void
    {
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, 60);

        $this->actingAs($sales)
            ->post(route('sales-agendas.reschedule', $agenda), [
                'scheduled_date' => '2026-11-01',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-31']));

        $this->assertSame('rescheduled', $agenda->fresh()->status);
        $this->assertDatabaseHas('content_items', [
            'rescheduled_from_id' => $agenda->id,
            'scheduled_date' => '2026-11-01 00:00:00',
            'status' => 'planned',
        ]);
    }

    public function test_owner_can_complete_an_agenda_without_losing_the_selected_date(): void
    {
        Storage::fake('agenda_evidence');
        [$sales, $project] = $this->salesContext();
        $agenda = $this->agenda($sales, $project, 60, '2026-10-31');

        $this->actingAs($sales)->post(route('sales-agendas.evidence.store', $agenda), [
            'photo' => UploadedFile::fake()->image('selected-date.jpg'),
        ])->assertRedirect();

        $this->actingAs($sales)
            ->patch(route('sales-agendas.update', $agenda), [
                'activity_result' => 'Selesai ditindaklanjuti.',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => '2026-10-31']));
    }

    public function test_other_sales_user_cannot_complete_or_upload_to_an_agenda(): void
    {
        Storage::fake('agenda_evidence');
        [$sales, $project] = $this->salesContext();
        $otherSales = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $project->branch_id,
            'password_changed_at' => now(),
        ]);
        $agenda = $this->agenda($sales, $project, 60);

        $this->actingAs($otherSales)
            ->patch(route('sales-agendas.update', $agenda), [
                'activity_result' => 'Tidak boleh.',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->actingAs($otherSales)
            ->post(route('sales-agendas.evidence.store', $agenda), [
                'photo' => UploadedFile::fake()->image('forbidden.jpg'),
            ])
            ->assertForbidden();
    }

    private function salesContext(): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Oasis Solo', 'is_active' => true]);
        $role = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);
        $sales = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $sales->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        app(SalesPocketbookOnboardingService::class)->skip($sales);

        return [$sales, $project];
    }

    private function agenda(User $sales, LeadMaster $project, int $duration, string $scheduledDate = '2026-10-31'): ContentItem
    {
        $agenda = ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda awal',
            'sales_activity_category' => 'Follow-up',
            'scheduled_date' => $scheduledDate,
            'start_time' => '09:00',
            'end_time' => sprintf('%02d:00', 9 + intdiv($duration, 60)),
            'duration_minutes' => $duration,
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
        $agenda->assignees()->sync([$sales->id]);

        return $agenda;
    }

    private function agendaAt(User $sales, LeadMaster $project, string $date, string $start, string $end): ContentItem
    {
        $agenda = ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda '.$start,
            'sales_activity_category' => 'Follow-up',
            'scheduled_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => ((int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2)) - ((int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2)),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
        $agenda->assignees()->sync([$sales->id]);

        return $agenda;
    }
}
