<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesAgendaTask;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\OptimisticLockService;
use App\Services\SalesLeadCompletionService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesPocketbookMobileContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_lead_completion_is_separate_from_funnel_status_and_indexed(): void
    {
        [$branch, $project, $sales] = $this->salesContext();

        $lead = SalesLead::create([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-10-28',
            'customer_name' => 'Lead Lama',
            'current_status' => 'discussion',
            'created_by' => $sales->id,
        ]);

        $indexes = collect(Schema::getIndexes('sales_leads'));

        $this->assertTrue(Schema::hasColumn('sales_leads', 'completed_at'));
        $this->assertTrue(Schema::hasColumn('sales_leads', 'completed_by_user_id'));
        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['columns'] === ['sales_user_id', 'completed_at']));
        $this->assertNull($lead->completed_at);
        $this->assertSame('discussion', $lead->fresh()->current_status->value);
    }

    public function test_sales_agenda_tasks_keep_a_foreign_key_to_the_agenda_and_are_exposed_by_the_relation(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $agenda = ContentItem::create([
            'branch_id' => $branch->id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => 'Agenda dengan checklist',
            'scheduled_date' => '2026-10-28',
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $task = SalesAgendaTask::create([
            'content_item_id' => $agenda->id,
            'title' => 'Kirim follow-up',
            'is_completed' => false,
            'sort_order' => 1,
            'created_by' => $sales->id,
        ]);

        $this->assertSame($agenda->id, $task->agenda->id);
        $this->assertTrue($agenda->fresh()->tasks->contains($task));
        $this->assertDatabaseHas('sales_agenda_tasks', [
            'id' => $task->id,
            'content_item_id' => $agenda->id,
            'is_completed' => false,
        ]);
    }

    public function test_sales_lead_completion_is_idempotent_without_changing_funnel_status(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $lead = SalesLead::create([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-10-28',
            'customer_name' => 'Lead Selesai',
            'current_status' => 'discussion',
            'created_by' => $sales->id,
        ]);
        $service = app(SalesLeadCompletionService::class);

        $first = $service->complete($lead, $sales);
        $second = $service->complete($lead->fresh(), $sales);

        $this->assertNotNull($first->completed_at);
        $this->assertSame($first->completed_at->toDateTimeString(), $second->completed_at->toDateTimeString());
        $this->assertSame('discussion', $second->current_status->value);
        $this->assertDatabaseHas('sales_leads', [
            'id' => $lead->id,
            'completed_by_user_id' => $sales->id,
        ]);
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_br01_br02_onboarding_uses_receipt_working_hours(): void
    {
        $steps = SalesPocketbookOnboardingService::STEPS;

        $this->assertStringContainsString('480 menit', $steps[1]['title']);
        $this->assertStringContainsString('08:00–17:00', $steps[1]['description']);
        $this->assertStringContainsString('07:30–17:00', $steps[1]['description']);
    }

    public function test_sales_pocketbook_onboarding_skip_is_idempotent_per_user_flow_and_version(): void
    {
        $user = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales'])->id,
            'password_changed_at' => now(),
        ]);
        $service = app(SalesPocketbookOnboardingService::class);

        $first = $service->skip($user);
        $second = $service->skip($user);

        $this->assertSame($first->id, $second->id);
        $this->assertNotNull($second->skipped_at);
        $this->assertDatabaseCount('user_onboarding_progress', 1);
        $this->assertDatabaseHas('user_onboarding_progress', [
            'user_id' => $user->id,
            'flow_key' => SalesPocketbookOnboardingService::FLOW_KEY,
            'version' => SalesPocketbookOnboardingService::VERSION,
        ]);
    }

    public function test_mobile_redesign_changelog_is_idempotent(): void
    {
        $title = 'Buku Saku Sales memiliki alur mobile dan panduan onboarding';
        $migration = require database_path('migrations/2026_10_28_223711_add_sales_pocketbook_mobile_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
    }

    /** BR-04/BR-07: changelog WP-2.15 idempoten dan dapat dibatalkan. */
    public function test_br215_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Perbaikan pasca-rilis Buku Saku Sales dan Agenda';
        $migration = require database_path('migrations/2026_12_07_000001_add_wp215_bugfix_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'fixed',
            'created_by' => null,
        ]);
        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_personal_sales_phone_mode_changelog_is_idempotent_and_rendered(): void
    {
        $title = 'Buku Saku Sales tetap menggunakan tampilan ponsel saat dibuka di laptop';
        $migrationPaths = glob(database_path('migrations/*_add_sales_personal_phone_mode_changelog.php'));

        $this->assertCount(1, $migrationPaths);

        $migration = require $migrationPaths[0];
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'changed',
            'created_by' => null,
        ]);

        $superadmin = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($superadmin)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);

        $migration->down();

        $this->assertDatabaseMissing('changelogs', [
            'version' => null,
            'title' => $title,
        ]);
    }

    public function test_sales_pocketbook_onboarding_disabled_changelog_is_idempotent_and_rendered(): void
    {
        $title = 'Onboarding Buku Saku Sales dinonaktifkan sementara';
        $migrationPaths = glob(database_path('migrations/*_add_sales_pocketbook_onboarding_disabled_changelog.php'));

        $this->assertCount(1, $migrationPaths);

        $migration = require $migrationPaths[0];
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'changed',
            'created_by' => null,
        ]);

        $superadmin = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($superadmin)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);

        $migration->down();

        $this->assertDatabaseMissing('changelogs', [
            'version' => null,
            'title' => $title,
        ]);
    }

    public function test_mobile_lead_and_agenda_layout_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Perbaikan tampilan form lead dan aksi agenda di mobile';
        $migrationPaths = glob(database_path('migrations/*_add_sales_lead_agenda_mobile_layout_changelog.php'));

        $this->assertCount(1, $migrationPaths);

        $migration = require $migrationPaths[0];
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'changed',
            'created_by' => null,
        ]);

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_short_viewport_lead_form_scroll_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Form lead Buku Saku Sales dapat discroll di layar pendek';
        $migration = require database_path('migrations/2026_11_16_115655_add_sales_lead_mobile_scroll_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $this->assertDatabaseHas('changelogs', [
            'version' => null,
            'title' => $title,
            'category' => 'fixed',
            'created_by' => null,
        ]);

        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_sales_agenda_stores_time_range_and_duration_without_a_daily_minutes_cap(): void
    {
        [$branch, $project, $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => today()->toDateString(),
            'start_time' => '09:15',
            'end_time' => '13:45',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Agenda panjang',
        ])->assertRedirect();

        $agenda = ContentItem::query()->where('title', 'Agenda panjang')->sole();

        $this->assertSame($branch->id, $agenda->branch_id);
        $this->assertSame('09:15', $agenda->start_time);
        $this->assertSame('13:45', $agenda->end_time);
        $this->assertSame(270, $agenda->duration_minutes);
    }

    public function test_sales_agenda_rejects_an_end_time_before_the_start_time(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-agendas.store'), [
            'scheduled_date' => today()->toDateString(),
            'start_time' => '14:00',
            'end_time' => '13:00',
            'sales_activity_category' => 'Cek Lokasi',
            'title' => 'Waktu tidak valid',
        ])->assertSessionHasErrors('end_time');

        $this->assertDatabaseMissing('content_items', ['title' => 'Waktu tidak valid']);
    }

    public function test_personal_agenda_exposes_yesterday_today_and_planned_contexts(): void
    {
        $today = CarbonImmutable::today();
        [, $project, $sales] = $this->salesContext();
        $this->makeAgenda($sales, $project, 'Agenda kemarin', $today->subDay());
        $this->makeAgenda($sales, $project, 'Agenda hari ini', $today);
        $this->makeAgenda($sales, $project, 'Agenda rencana', $today->addDay());

        $response = $this->actingAs($sales)->get(route('sales-agendas.index'));
        $groups = $response->assertOk()->viewData('agendaGroups');

        $this->assertSame(['yesterday', 'today', 'planned'], $groups->keys()->all());
        $this->assertSame('Agenda kemarin', $groups['yesterday']['items']->first()->title);
        $this->assertSame('Agenda hari ini', $groups['today']['items']->first()->title);
        $this->assertSame('Agenda rencana', $groups['planned']['items']->first()->title);
    }

    public function test_sales_agenda_detail_rejects_an_agenda_owned_by_another_sales(): void
    {
        [$branch, $project, $sales] = $this->salesContext();
        $other = $this->sales($branch, $project, 'Sales Lain');
        $agenda = $this->makeAgenda($other, $project, 'Agenda rahasia', CarbonImmutable::today());

        $this->actingAs($sales)->get(route('sales-agendas.show', $agenda))->assertForbidden();
    }

    public function test_sales_agenda_detail_renders_with_shared_detail_composition(): void
    {
        [, $project, $sales] = $this->salesContext();
        $agenda = $this->makeAgenda($sales, $project, 'Agenda detail render', CarbonImmutable::today());

        $this->actingAs($sales)->get(route('sales-agendas.show', $agenda))
            ->assertOk()
            ->assertSee('sales-pocketbook-detail-hero', false)
            ->assertDontSee('Checklist tugas')
            ->assertDontSee('agenda-checklist', false)
            ->assertSee('Bukti foto')
            ->assertSee('Hasil aktivitas');
    }

    public function test_mobile_sales_agenda_completion_form_keeps_clearance_for_fixed_action(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/\.sales-mobile-detail-page \.sales-agenda-detail form\.sales-agenda-completion-form \{[^}]*padding: 0 0 120px !important;/s',
            $css,
        );
    }

    public function test_personal_sales_workspace_keeps_phone_mode_at_laptop_width(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/body\.sales-personal-page \.crm-page-shell \{[^}]*width: min\(100%, 480px\) !important;[^}]*padding: 0 20px 100px !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/body\.sales-personal-page \.sales-reference-header \{[^}]*display: block !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/body\.sales-personal-page \.sales-pocketbook-tabs \{[^}]*display: grid !important;[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\) !important;[^}]*\}/s',
            $css,
        );
    }

    public function test_mobile_lead_form_actions_do_not_cover_scrollable_fields_and_agenda_actions_wrap(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-entry-scroll \{[^}]*overflow-y: auto !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \{[^}]*min-height: 0 !important;[^}]*overflow: hidden !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \{[^}]*position: relative !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \.sales-lead-form-actions \{[^}]*position: fixed !important;[^}]*bottom: 0 !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \.sales-lead-entry-scroll \{[^}]*padding-bottom: calc\(86px \+ env\(safe-area-inset-bottom\)\) !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/body\.sales-personal-page \.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \.sales-lead-entry-scroll \{[^}]*flex: 0 0 auto !important;[^}]*height: min\(328px, max\(0px, calc\(100dvh - 118px\)\)\) !important;[^}]*max-height: min\(328px, max\(0px, calc\(100dvh - 118px\)\)\) !important;[^}]*overflow-y: auto !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/body\.sales-personal-page \.sales-lead-entry-panel\[open\] \{[^}]*height: min\(478px, calc\(100dvh - 24px\)\) !important;[^}]*max-height: min\(478px, calc\(100dvh - 24px\)\) !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-lead-form-actions \{[^}]*position: static !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-receipt-paper-row \{[^}]*flex-wrap: wrap !important;[^}]*\}/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.sales-receipt-paper-row-actions \{[^}]*flex: 0 0 100% !important;[^}]*\}/s',
            $css,
        );
    }

    public function test_sales_agenda_validation_uses_understandable_indonesian_messages(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)
            ->post(route('sales-agendas.store'), [
                'scheduled_date' => today()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'sales_activity_category' => 'Kategori aktivitas Sales wajib dipilih.',
                'title' => 'Judul agenda wajib diisi.',
            ]);
    }

    public function test_sales_can_create_toggle_and_delete_agenda_tasks(): void
    {
        [, $project, $sales] = $this->salesContext();
        $agenda = $this->makeAgenda($sales, $project, 'Agenda checklist', CarbonImmutable::today());

        $this->actingAs($sales)->post(route('sales-agendas.tasks.store', $agenda), [
            'title' => 'Kirim follow-up',
        ])->assertRedirect();
        $task = SalesAgendaTask::sole();

        $this->actingAs($sales)->patch(route('sales-agendas.tasks.update', [$agenda, $task]), [
            'is_completed' => true,
            'expected_updated_at' => app(OptimisticLockService::class)->token($task),
        ])->assertRedirect();
        $this->assertTrue($task->fresh()->is_completed);

        $this->actingAs($sales)->delete(route('sales-agendas.tasks.destroy', [$agenda, $task]))->assertRedirect();
        $this->assertDatabaseMissing('sales_agenda_tasks', ['id' => $task->id]);
    }

    /** BR-04: metadata Lead wajib ditampilkan dan diberi label wajib pada kartu input Sales. */
    public function test_br04_sales_lead_input_marks_metadata_as_required_on_mobile(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Sumber Lead <span class="sales-required-mark"', false)
            ->assertSee('Kanal Masuk <span class="sales-required-mark"', false)
            ->assertSee('Aktivitas Lead <span class="sales-required-mark"', false)
            ->assertSee('name="source"', false)
            ->assertSee('name="platform" required', false)
            ->assertSee('name="campaign_name" required', false);

        $this->assertMatchesRegularExpression('/name="source"[^>]*required/', $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))->getContent());
    }

    public function test_wp247_primary_sales_uses_the_selected_assigned_project_and_rejects_unassigned_projects(): void
    {
        [, $project, $sales] = $this->salesContext();
        $secondProject = LeadMaster::create(['branch_id' => $project->branch_id, 'project_name' => 'Proyek Kedua', 'is_active' => true]);
        $sales->assignedProjects()->attach($secondProject, ['is_primary' => false, 'is_active' => true]);
        $spoofedProject = LeadMaster::create(['branch_id' => $project->branch_id, 'project_name' => 'Proyek Spoof', 'is_active' => true]);
        $selectedDate = today()->toDateString();
        $sales->assignedProjects()->updateExistingPivot($project->id, [
            'assignment_start_date' => today()->subDay()->toDateString(),
            'assignment_end_date' => today()->addDays(3)->toDateString(),
        ]);

        $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Mobile',
            'phone' => '081234567890',
            'lead_date' => $selectedDate,
            'project_id' => $secondProject->id,
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'operation_uuid' => (string) Str::uuid(),
        ])->assertRedirect();

        $lead = SalesLead::sole();
        $this->assertSame($secondProject->id, $lead->project_id);
        $this->assertSame($selectedDate, $lead->lead_date->toDateString());
        $this->assertSame('no_response', $lead->current_status->value);
        $this->assertSame('Referral', $lead->source);
        $this->assertSame('WhatsApp', $lead->platform);
        $this->assertSame('Referral', $lead->campaign_name);

        $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Spoof Mobile',
            'phone' => '081234567891',
            'lead_date' => $selectedDate,
            'project_id' => $spoofedProject->id,
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'operation_uuid' => (string) Str::uuid(),
        ])->assertSessionHasErrors('project_id');
        $this->assertSame(1, SalesLead::query()->count());
    }

    public function test_primary_sales_rejects_a_lead_date_after_the_project_assignment_window(): void
    {
        [, $project, $sales] = $this->salesContext();
        $sales->assignedProjects()->updateExistingPivot($project->id, [
            'assignment_end_date' => today()->subDay()->toDateString(),
        ]);

        $selectedDate = today()->toDateString();
        $response = $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Di Luar Penugasan',
            'phone' => '081234567890',
            'lead_date' => $selectedDate,
            'operation_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect()->assertSessionHasErrors('project_id');
        $this->assertDatabaseCount('sales_leads', 0);
    }

    public function test_primary_sales_rejects_a_lead_date_before_the_project_assignment_window(): void
    {
        [, $project, $sales] = $this->salesContext();
        $sales->assignedProjects()->updateExistingPivot($project->id, [
            'assignment_start_date' => today()->subDay()->toDateString(),
            'assignment_end_date' => today()->addDays(3)->toDateString(),
        ]);

        $selectedDate = today()->subDays(2)->toDateString();
        $response = $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Sebelum Penugasan',
            'phone' => '081234567890',
            'lead_date' => $selectedDate,
            'operation_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect()->assertSessionHasErrors('project_id');
        $this->assertDatabaseCount('sales_leads', 0);
    }

    public function test_primary_sales_returns_validation_error_for_an_invalid_lead_date(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Tanggal Rusak',
            'phone' => '081234567890',
            'lead_date' => 'not-a-date',
            'promo_name' => 'No Promo',
            'operation_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect()->assertSessionHasErrors();
        $this->followRedirects($response)->assertOk();
        $this->assertDatabaseCount('sales_leads', 0);
    }

    public function test_primary_sales_defaults_missing_lead_date_to_today(): void
    {
        [, $project, $sales] = $this->salesContext();

        $this->actingAs($sales)->post(route('sales-leads.store'), [
            'customer_name' => 'Lead Tanpa Tanggal',
            'phone' => '081234567890',
            'source' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Referral',
            'operation_uuid' => (string) Str::uuid(),
        ])->assertRedirect();

        $lead = SalesLead::sole();

        $this->assertSame($project->id, $lead->project_id);
        $this->assertSame(today()->toDateString(), $lead->lead_date->toDateString());
    }

    public function test_mobile_lead_cards_use_yellow_manual_statuses_and_visible_detail_actions(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->leadForMobile($sales, $project, 'Lead Diskusi Mobile');
        $completed = $this->leadForMobile($sales, $project, 'Lead Selesai Mobile');
        $completed->update(['completed_at' => now(), 'completed_by_user_id' => $sales->id]);
        $system = $this->leadForMobile($sales, $project, 'Lead Akad Mobile');
        $system->update(['current_status' => 'akad']);

        $openResponse = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_status' => 'open']));
        $completedResponse = $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_status' => 'completed']));

        $openResponse
            ->assertOk()
            ->assertSee('crm-status-badge--pending', false)
            ->assertSee('sales-lead-mobile-card-top', false)
            ->assertSee('Lead Diskusi Mobile')
            ->assertSee('Diskusi')
            ->assertSee('Lead Akad Mobile')
            ->assertSee('Akad')
            ->assertSee('crm-status-badge--neutral', false);

        $completedResponse
            ->assertOk()
            ->assertSee('crm-status-badge--success', false)
            ->assertSee('Lead Selesai Mobile');

        $openHtml = $openResponse->getContent();

        $this->assertIsString($openHtml);
        $this->assertMatchesRegularExpression('/<article[^>]*sales-lead-mobile-card[^>]*>.*?Lead Akad Mobile.*?crm-status-badge crm-status-badge--neutral.*?<\/article>/s', $openHtml);

        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression('/\.sales-lead-mobile-card-actions \{[^}]*position: static !important;/s', $css);
        $this->assertDoesNotMatchRegularExpression('/\.sales-lead-mobile-card \.flex \{[^}]*position: absolute;/s', $css);
    }

    public function test_mobile_lead_entry_matches_reference_form_contract(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Tambah lead')
            ->assertSee('sales-required-mark', false)
            ->assertSee('type="date" name="lead_date" value="'.today()->toDateString().'"', false)
            ->assertDontSee('type="hidden" name="lead_date"', false)
            ->assertDontSee('(opsional untuk input cepat)', false)
            ->assertSee('No. WhatsApp / Telepon')
            ->assertSee('Asal lead')
            ->assertDontSee('Sumber dan proses')
            ->assertSee('Simpan')
            ->assertSee('Simpan &amp; Tambah Lagi', false)
            ->assertSee('class="sales-lead-entry-close"', false)
            ->assertSee('type="button"', false)
            ->assertSee('aria-label="Tutup form tambah lead"', false)
            ->assertSee('@click="$el.closest(\'details\').open = false; $el.closest(\'details\').querySelector(\'summary\').focus()"', false)
            ->assertSee('name="submit_action" value="save"', false)
            ->assertSee('name="submit_action" value="add_another"', false)
            ->assertDontSee('class="sales-lead-form-group sales-lead-optional-fields" open', false);

        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression('/\.sales-lead-form-actions \{[^}]*position: static !important;[^}]*padding: [^}]*env\(safe-area-inset-bottom\)/s', $css);
        $this->assertMatchesRegularExpression('/\.sales-lead-entry-close \{[^}]*display: none/s', $css);
        $this->assertMatchesRegularExpression('/\.sales-lead-entry-close \{[^}]*display: inline-flex !important/s', $css);
        $this->assertMatchesRegularExpression('/\.sales-lead-entry-heading-copy \{[^}]*gap: var\(--oasis-space-1\)/s', $css);
        $this->assertMatchesRegularExpression('/\.sales-lead-entry-scroll \{[^}]*overflow-y: auto !important/s', $css);
        $this->assertMatchesRegularExpression('/\.sales-lead-entry-scroll \{[^}]*padding: 8px 0 12px !important/s', $css);
    }

    public function test_invalid_array_lead_date_query_does_not_break_lead_workspace_rendering(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_date' => ['invalid']]))
            ->assertOk();
    }

    public function test_invalid_array_lead_date_submission_can_render_validation_feedback(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), [
                'customer_name' => 'Lead Tanggal Array',
                'phone' => '081234567890',
                'lead_date' => ['invalid'],
                'operation_uuid' => (string) Str::uuid(),
            ]);

        $response->assertRedirect()->assertSessionHasErrors('lead_date');
        $this->followRedirects($response)->assertOk();
    }

    public function test_mobile_lead_entry_shows_fields_without_fold_when_validation_fails(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), [
                'customer_name' => 'Lead Sumber Tidak Valid',
                'phone' => '081234567890',
                'source' => 'Sumber Tidak Terdaftar',
                'operation_uuid' => (string) Str::uuid(),
            ]);

        $response
            ->assertRedirect(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertSessionHasErrors('source');

        $html = $this->followRedirects($response)->assertOk()->getContent();

        $this->assertIsString($html);
        $this->assertStringNotContainsString('sales-lead-optional-fields', $html);
        $this->assertStringContainsString('name="source"', $html);
        $this->assertStringContainsString('Tambah lead', $html);
    }

    public function test_primary_sales_cannot_submit_a_lead_without_a_phone_number(): void
    {
        [, , $sales] = $this->salesContext();
        $message = 'No. WhatsApp / Telepon wajib diisi untuk lead baru atau perubahan melalui formulir.';

        $response = $this->actingAs($sales)
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), [
                'customer_name' => 'Lead Tanpa Nomor',
                'source' => 'Online',
                'operation_uuid' => (string) Str::uuid(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['phone' => $message]);

        $html = $this->followRedirects($response)->assertOk()->getContent();

        $this->assertIsString($html);
        $this->assertStringNotContainsString('sales-lead-optional-fields', $html);
        $this->assertStringContainsString('name="phone"', $html);
    }

    public function test_primary_sales_can_complete_a_lead_without_changing_funnel_status_and_retry_is_idempotent(): void
    {
        [, $project, $sales] = $this->salesContext();
        $lead = $this->leadForMobile($sales, $project, 'Lead untuk selesai');
        $token = app(OptimisticLockService::class)->token($lead);

        $this->actingAs($sales)->patch(route('sales-leads.complete', $lead), [
            'expected_updated_at' => $token,
        ])->assertRedirect();
        $completedAt = $lead->fresh()->completed_at;

        $this->actingAs($sales)->patch(route('sales-leads.complete', $lead->fresh()), [
            'expected_updated_at' => app(OptimisticLockService::class)->token($lead->fresh()),
        ])->assertRedirect();

        $this->assertNotNull($completedAt);
        $this->assertSame($completedAt->toDateTimeString(), $lead->fresh()->completed_at->toDateTimeString());
        $this->assertSame('discussion', $lead->fresh()->current_status->value);
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_primary_sales_lead_workspace_separates_open_and_completed_tabs(): void
    {
        [, $project, $sales] = $this->salesContext();
        $open = $this->leadForMobile($sales, $project, 'Lead Belum Selesai');
        $completed = $this->leadForMobile($sales, $project, 'Lead Sudah Selesai');
        $completed->update(['completed_at' => now(), 'completed_by_user_id' => $sales->id]);

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads']))
            ->assertOk()
            ->assertSee('Lead Belum Selesai')
            ->assertDontSee('Lead Sudah Selesai')
            ->assertSee('Belum selesai (1)')
            ->assertSee('Selesai (1)');

        $this->actingAs($sales)->get(route('sales-agendas.index', ['tab' => 'leads', 'lead_status' => 'completed']))
            ->assertOk()
            ->assertSee('Lead Sudah Selesai')
            ->assertDontSee('Lead Belum Selesai');
    }

    public function test_lead_validation_feedback_stays_inside_the_scrollable_form_region(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)
            ->followingRedirects()
            ->from(route('sales-agendas.index', ['tab' => 'leads']))
            ->post(route('sales-leads.store'), ['operation_uuid' => (string) Str::uuid()])
            ->assertOk();

        $response->assertSee('Data belum tersimpan.');
        $html = $response->getContent();
        $scrollRegionPosition = strpos($html, 'class="sales-lead-entry-scroll"');
        $feedbackPosition = strpos($html, 'Data belum tersimpan.', $scrollRegionPosition);
        $firstFieldPosition = strpos($html, '<fieldset class="sales-lead-form-group">');

        $this->assertIsInt($scrollRegionPosition);
        $this->assertIsInt($feedbackPosition);
        $this->assertIsInt($firstFieldPosition);
        $this->assertGreaterThan($scrollRegionPosition, $feedbackPosition);
        $this->assertLessThan($firstFieldPosition, $feedbackPosition);
    }

    public function test_first_personal_workspace_visit_bypasses_disabled_sales_pocketbook_onboarding(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => false]);
        [, , $sales] = $this->salesContext(false);

        $this->actingAs($sales)->get(route('sales-agendas.index'))
            ->assertOk();
    }

    public function test_disabled_sales_pocketbook_onboarding_blocks_all_tour_endpoints(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => false]);
        [, , $sales] = $this->salesContext(false);

        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.skip'))
            ->assertForbidden();
        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.complete'), ['current_step' => 4])
            ->assertForbidden();
        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.replay'))
            ->assertForbidden();
    }

    public function test_reenabling_sales_pocketbook_onboarding_restores_first_workspace_redirect(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => true]);
        [, , $sales] = $this->salesContext(false);

        $this->actingAs($sales)->get(route('sales-agendas.index'))
            ->assertRedirect(route('sales-pocketbook.onboarding.show'));
    }

    public function test_disabled_sales_pocketbook_onboarding_cannot_be_opened_directly(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => false]);
        [, , $sales] = $this->salesContext(false);

        $this->actingAs($sales)->get(route('sales-pocketbook.onboarding.show'))
            ->assertForbidden();
    }

    public function test_onboarding_visual_system_has_pdf_composition_and_accessibility_states(): void
    {
        $source = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('--oasis-onboarding-paper', $source);
        $this->assertStringContainsString('.sales-pocketbook-onboarding-visual--book', $source);
        $this->assertStringContainsString('.sales-pocketbook-onboarding-visual--agenda', $source);
        $this->assertStringContainsString('.sales-pocketbook-onboarding-visual--tear', $source);
        $this->assertStringContainsString('.sales-pocketbook-onboarding-visual--lead', $source);
        $this->assertStringContainsString('.sales-pocketbook-onboarding button:focus-visible', $source);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $source);
        $this->assertStringContainsString('overflow-x: clip', $source);

        $onboarding = file_get_contents(resource_path('views/crm/sales-pocketbook/onboarding.blade.php'));
        $onboardingScript = file_get_contents(resource_path('js/sales-pocketbook-onboarding.js'));

        $this->assertStringContainsString('data-onboarding-step="{{ $index + 1 }}"', $onboarding);
        $this->assertStringContainsString('data-onboarding-step="${this.step}"', $onboardingScript);
        $this->assertStringNotContainsString('<main class="sales-pocketbook-onboarding"', $onboarding);
        $this->assertStringContainsString('@if($index > 0) hidden @endif', $onboarding);
        $this->assertStringContainsString(':hidden="step <= 1"', $onboarding);
        $this->assertStringContainsString(':hidden="step !== {{ count($steps) }}"', $onboarding);
        $this->assertStringContainsString('body.sales-pocketbook-onboarding-shell > .fixed', $source);
        $this->assertStringContainsString('body.sales-pocketbook-onboarding-shell .crm-global-toasts', $source);
        $this->assertStringContainsString('body.sales-pocketbook-onboarding-shell .crm-global-conflict', $source);
        $this->assertStringContainsString('[x-data="oasisPwa()"]', $source);
    }

    public function test_onboarding_mobile_actions_remain_visible_in_the_viewport(): void
    {
        $source = file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression(
            '/\.sales-pocketbook-onboarding-actions\s*\{\s*position: fixed;[^}]*bottom: 0;/s',
            $source,
        );
    }

    public function test_full_workflow_redesign_exposes_shared_screen_compositions(): void
    {
        $source = file_get_contents(resource_path('css/app.css'));

        foreach ([
            '.sales-pocketbook-workspace',
            '.sales-pocketbook-context-strip',
            '.sales-pocketbook-composer',
            '.sales-pocketbook-record',
            '.sales-pocketbook-detail-hero',
            '.sales-pocketbook-screen-section',
            '.sales-pocketbook-focus-ring',
        ] as $selector) {
            $this->assertStringContainsString($selector, $source);
        }

        $views = [
            'sales-agenda.blade.php',
            'index.blade.php',
            'coordinator-leads.blade.php',
            'sales-agenda-detail.blade.php',
            'lead-detail.blade.php',
        ];

        foreach ($views as $view) {
            $viewSource = file_get_contents(resource_path("views/crm/sales-pocketbook/$view"));

            $this->assertStringContainsString('sales-pocketbook-workspace', $viewSource, $view);
            $this->assertStringContainsString('sales-pocketbook-screen-section', $viewSource, $view);
        }

        $this->assertStringContainsString('sales-pocketbook-composer', file_get_contents(resource_path('views/crm/sales-pocketbook/sales-agenda.blade.php')));
        $this->assertStringNotContainsString('class="sales-pocketbook-workspace sales-pocketbook-screen-section', file_get_contents(resource_path('views/crm/sales-pocketbook/sales-agenda.blade.php')));
        $this->assertStringContainsString('sales-pocketbook-composer', file_get_contents(resource_path('views/crm/sales-pocketbook/index.blade.php')));
        $this->assertStringContainsString('sales-pocketbook-detail-hero', file_get_contents(resource_path('views/crm/sales-pocketbook/sales-agenda-detail.blade.php')));
        $this->assertStringContainsString('sales-pocketbook-detail-hero', file_get_contents(resource_path('views/crm/sales-pocketbook/lead-detail.blade.php')));
    }

    public function test_mobile_lead_detail_uses_dedicated_reference_layout_contract(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/lead-detail.blade.php'));

        foreach ([
            'sales-lead-detail-mobile',
            'sales-lead-detail-progress',
            'sales-lead-detail-information',
            'sales-lead-detail-history',
            'sales-lead-detail-actions',
        ] as $className) {
            $this->assertStringContainsString($className, $view);
            $this->assertStringContainsString($className, $css);
        }

        $this->assertStringContainsString('env(safe-area-inset-bottom)', $css);
    }

    public function test_full_workflow_redesign_changelog_is_idempotent_and_rendered(): void
    {
        $title = 'Buku Saku Sales memiliki tampilan operasional terpadu';
        $migration = require database_path('migrations/2026_10_29_000000_add_sales_pocketbook_full_redesign_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $role = Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Super Admin', 'is_superadmin' => true]);
        $superadmin = User::factory()->create(['role_id' => $role->id, 'password_changed_at' => now()]);

        $this->actingAs($superadmin)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_sales_pocketbook_onboarding_can_be_skipped_completed_and_replayed_idempotently(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => true]);
        [, , $sales] = $this->salesContext(false);

        $this->actingAs($sales)->get(route('sales-pocketbook.onboarding.show'))->assertOk()
            ->assertSee('Satu buku saku untuk kerjamu')
            ->assertSee('aria-label="Progress onboarding"', false)
            ->assertSee('Lewati')
            ->assertSee('sales-pocketbook-onboarding-shell', false)
            ->assertSee('sales-pocketbook-onboarding-visual--book', false)
            ->assertSee('sales-pocketbook-onboarding-visual--agenda', false)
            ->assertSee('sales-pocketbook-onboarding-visual--tear', false)
            ->assertSee('sales-pocketbook-onboarding-visual--lead', false);

        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.skip'))->assertRedirect(route('sales-agendas.index'));
        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.skip'))->assertRedirect(route('sales-agendas.index'));
        $this->assertDatabaseCount('user_onboarding_progress', 1);

        $this->actingAs($sales)->get(route('sales-agendas.index'))->assertOk();
        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.replay'))->assertRedirect(route('sales-pocketbook.onboarding.show'));
        $this->actingAs($sales)->get(route('sales-pocketbook.onboarding.show'))->assertOk();

        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.complete'), ['current_step' => 4])->assertRedirect(route('sales-agendas.index'));
        $this->actingAs($sales)->post(route('sales-pocketbook.onboarding.complete'), ['current_step' => 4])->assertRedirect(route('sales-agendas.index'));
        $this->assertDatabaseCount('user_onboarding_progress', 1);
        $this->assertNotNull(DB::table('user_onboarding_progress')->where('user_id', $sales->id)->value('completed_at'));
    }

    public function test_non_sales_user_cannot_open_personal_sales_pocketbook_onboarding(): void
    {
        config(['oasis.sales_pocketbook_onboarding_enabled' => true]);
        [$branch] = $this->salesContext();
        $role = Role::firstOrCreate(['slug' => 'sales_coordinator'], ['name' => 'Koordinator Sales']);
        $coordinator = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);

        $this->actingAs($coordinator)->get(route('sales-pocketbook.onboarding.show'))->assertForbidden();
    }

    public function test_wp216_lead_date_filters_use_monday_to_sunday_ranges_and_active_counts(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00', 'Asia/Jakarta'));

        $this->leadForMobile($sales, $project, 'Lead Senin Minggu Ini')->update(['lead_date' => '2026-11-16']);
        $this->leadForMobile($sales, $project, 'Lead Minggu Minggu Ini')->update(['lead_date' => '2026-11-22']);
        $this->leadForMobile($sales, $project, 'Lead Minggu Lalu')->update(['lead_date' => '2026-11-15']);
        $this->leadForMobile($sales, $project, 'Lead Bulan Lalu')->update(['lead_date' => '2026-10-31']);

        $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'this_week',
        ]))->assertOk()
            ->assertSee('Lead Senin Minggu Ini')
            ->assertSee('Lead Minggu Minggu Ini')
            ->assertDontSee('Lead Minggu Lalu')
            ->assertSee('Belum selesai (2)')
            ->assertSee('Selesai (0)');

        $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'last_week',
        ]))->assertOk()
            ->assertSee('Lead Minggu Lalu')
            ->assertDontSee('Lead Senin Minggu Ini');
    }

    public function test_wp216_lead_date_filters_cover_month_boundaries_and_custom_sunday(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00', 'Asia/Jakarta'));

        $this->leadForMobile($sales, $project, 'Lead Awal Bulan')->update(['lead_date' => '2026-11-01']);
        $this->leadForMobile($sales, $project, 'Lead Akhir Bulan')->update(['lead_date' => '2026-11-30']);
        $this->leadForMobile($sales, $project, 'Lead Luar Bulan')->update(['lead_date' => '2026-10-31']);

        $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'this_month',
        ]))->assertOk()
            ->assertSee('Lead Awal Bulan')
            ->assertSee('Lead Akhir Bulan')
            ->assertDontSee('Lead Luar Bulan');

        $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'custom',
            'lead_date_from' => '2026-10-31',
            'lead_date_to' => '2026-11-01',
        ]))->assertOk()
            ->assertSee('Lead Awal Bulan')
            ->assertSee('Lead Luar Bulan');
    }

    public function test_wp216_lead_date_filter_combines_with_status_search_and_pagination_query_string(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00', 'Asia/Jakarta'));
        $lead = $this->leadForMobile($sales, $project, 'Lead Cari Minggu Ini');
        $lead->update(['lead_date' => '2026-11-17', 'phone' => '081234567890']);
        $other = $this->leadForMobile($sales, $project, 'Lead Cari Selesai');
        $other->update(['lead_date' => '2026-11-17', 'completed_at' => now(), 'completed_by_user_id' => $sales->id]);
        $this->leadForMobile($sales, $project, 'Lead Tidak Cocok')->update(['lead_date' => '2026-11-17']);

        $response = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_status' => 'completed',
            'q' => 'Selesai',
            'lead_period' => 'this_week',
        ]))->assertOk()
            ->assertSee('Lead Cari Selesai')
            ->assertDontSee('Lead Cari Minggu Ini')
            ->assertDontSee('Lead Tidak Cocok')
            ->assertSee('Selesai (1)');

        $this->assertStringContainsString('lead_period=this_week', (string) $response->viewData('leads')->url(2));
        $this->assertStringContainsString('lead_status=completed', (string) $response->viewData('leads')->url(2));
        $this->assertStringContainsString('q=Selesai', (string) $response->viewData('leads')->url(2));
    }

    public function test_wp216_invalid_custom_lead_dates_render_indonesian_validation_messages(): void
    {
        [, , $sales] = $this->salesContext();

        $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'custom',
            'lead_date_from' => '18-11-2026',
            'lead_date_to' => '2026-11-17',
        ]))->assertRedirect()
            ->assertSessionHasErrors(['lead_date_from', 'lead_date_to']);
    }

    public function test_wp216_lead_filter_controls_keep_query_contract_and_mobile_touch_targets(): void
    {
        [, , $sales] = $this->salesContext();

        $html = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'this_week',
            'lead_status' => 'completed',
            'q' => 'Dewi',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('Perlu tindak lanjut (', $html);
        $this->assertStringContainsString('Minggu ini', $html);
        $this->assertStringContainsString('Dari – Sampai', $html);
        $this->assertStringContainsString('sales-lead-period-sheet', $html);
        $this->assertStringContainsString('name="lead_period"', $html);
        $this->assertStringContainsString('name="lead_date_from"', $html);
        $this->assertStringContainsString('name="lead_date_to"', $html);
        $this->assertStringContainsString('lead_status', $html);
        $this->assertStringContainsString('value="Dewi"', $html);

        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('.sales-lead-date-filter', $css);
        $this->assertStringContainsString('min-height: 44px', $css);
    }

    public function test_wp216_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Filter tanggal Lead Saya di Buku Saku Sales';
        $migration = require database_path('migrations/2026_12_08_000001_add_wp216_lead_date_filter_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $this->assertDatabaseHas('changelogs', ['title' => $title, 'category' => 'added', 'created_by' => null]);

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_wp216_filtered_empty_state_names_period_and_resets_to_all_leads(): void
    {
        [, $project, $sales] = $this->salesContext();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00', 'Asia/Jakarta'));
        $this->leadForMobile($sales, $project, 'Lead Bulan Lalu')->update(['lead_date' => '2026-10-31']);

        $html = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'this_week',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('Tidak ada lead pada Minggu ini', $html);
        $this->assertStringContainsString('Tampilkan semua lead', $html);
        $this->assertStringNotContainsString('Lead Anda akan tampil di sini.', $html);
        $this->assertStringContainsString('lead_period=all', $html);
        $this->assertStringContainsString("remember('all')", $html);
    }

    public function test_wp216_invalid_custom_lead_dates_reset_to_all_and_show_errors_near_filter(): void
    {
        [, , $sales] = $this->salesContext();

        $response = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'custom',
            'lead_date_from' => '2026-11-18',
            'lead_date_to' => '2026-11-17',
        ]));

        $response->assertRedirect();
        $this->assertStringContainsString('lead_period=all', (string) $response->headers->get('Location'));
        $this->assertStringNotContainsString('lead_date_from', (string) $response->headers->get('Location'));
        $this->assertStringNotContainsString('lead_date_to', (string) $response->headers->get('Location'));

        $response = $this->actingAs($sales)->get(route('sales-agendas.index', [
            'tab' => 'leads',
            'lead_period' => 'custom',
            'lead_date_from' => '',
            'lead_date_to' => '',
        ]));

        $response->assertRedirect()->assertSessionHasErrors([
            'lead_date_from' => 'Tanggal mulai wajib diisi untuk pilihan tanggal.',
            'lead_date_to' => 'Tanggal selesai wajib diisi untuk pilihan tanggal.',
        ]);

        $html = $this->followRedirects($response)->getContent();
        $this->assertStringContainsString('Tanggal mulai wajib diisi untuk pilihan tanggal.', $html);
        $this->assertStringContainsString('Filter tanggal belum diterapkan.', $html);
        $this->assertStringContainsString('Semua', $html);
    }

    public function test_wp216_lead_filter_script_remembers_selection_without_overriding_shared_urls(): void
    {
        $script = file_get_contents(resource_path('js/sales-pocketbook.js'));

        $this->assertStringContainsString('salesLeadDateFilter', $script);
        $this->assertStringContainsString('localStorage', $script);
        $this->assertStringContainsString('lead_period', $script);
        $this->assertStringContainsString('window.location.search', $script);
    }

    private function salesContext(bool $completeOnboarding = true): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Solo Project', 'is_active' => true]);
        $role = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);
        $sales = User::factory()->create([
            'name' => 'Solo Sales',
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        if ($completeOnboarding) {
            app(SalesPocketbookOnboardingService::class)->skip($sales);
        }

        return [$branch, $project, $sales];
    }

    private function sales(Branch $branch, LeadMaster $project, string $name): User
    {
        $role = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);
        $sales = User::factory()->create([
            'name' => $name,
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $sales->assignedProjects()->attach($project, ['is_primary' => false, 'is_active' => true]);

        return $sales;
    }

    private function makeAgenda(User $sales, LeadMaster $project, string $title, CarbonImmutable $date): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => $title,
            'scheduled_date' => $date->toDateString(),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }

    private function leadForMobile(User $sales, LeadMaster $project, string $name): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => today(),
            'customer_name' => $name,
            'phone' => '081234567890',
            'current_status' => 'discussion',
            'created_by' => $sales->id,
        ]);
    }
}
