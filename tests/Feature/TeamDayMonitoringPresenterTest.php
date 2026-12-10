<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\Holiday;
use App\Models\LeadMaster;
use App\Models\SalesAgendaDaySubmission;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\TeamDayMonitoringPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamDayMonitoringPresenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_br_wp41b_monitoring_presenter_builds_statuses_and_excludes_cancelled_agendas(): void
    {
        $branch = Branch::create(['name' => 'Cabang Presenter', 'code' => 'PRS', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Presenter', 'is_active' => true]);
        $sales = User::factory()->create(['name' => 'Sales Presenter', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));

        ContentItem::create([
            'branch_id' => $branch->id,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda malam',
            'scheduled_date' => $date,
            'start_time' => '16:00',
            'end_time' => '21:00',
            'duration_minutes' => 300,
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $sales->id,
            'scheduled_date' => $date,
            'target_minutes' => 300,
            'normal_minutes_at_submission' => 300,
            'submitted_at' => now(),
        ]);
        ContentItem::create([
            'branch_id' => $branch->id,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda dibatalkan',
            'scheduled_date' => $date,
            'start_time' => '08:00',
            'end_time' => '09:00',
            'duration_minutes' => 60,
            'status' => 'cancelled',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Presenter', 'coordinator_id' => null, 'sales' => collect([$sales])]],
            $date,
        );

        $row = $result['groups']->first()['rows']->first();

        $this->assertSame('Sales Presenter', $row['name']);
        $this->assertSame('Tercapai', $row['status']);
        $this->assertSame(300, $row['minutes']);
        $this->assertCount(1, $row['agendas']);
        $this->assertSame('Agenda malam', $row['agendas']->first()->title);
        $this->assertSame('08:00', $result['ruler']['start']);
        $this->assertSame('21:00', $result['ruler']['end']);
    }

    public function test_br_wp41b_monitoring_presenter_applies_coordinator_and_status_filters(): void
    {
        $branch = Branch::create(['name' => 'Cabang Filter', 'code' => 'FLR', 'is_active' => true]);
        $first = User::factory()->create(['name' => 'Sales Tercapai', 'branch_id' => $branch->id]);
        $second = User::factory()->create(['name' => 'Sales Belum Kirim', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $first->id,
            'scheduled_date' => $date,
            'target_minutes' => 1,
            'normal_minutes_at_submission' => 1,
            'submitted_at' => now(),
        ]);

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [
                ['title' => 'Tim A', 'coordinator_id' => 101, 'sales' => collect([$first])],
                ['title' => 'Tim B', 'coordinator_id' => 102, 'sales' => collect([$second])],
            ],
            $date,
            ['monitor_coordinator_id' => 101, 'monitor_status' => 'kurang'],
        );

        $this->assertSame(['Tim A'], $result['groups']->pluck('title')->all());
        $this->assertSame(['Sales Tercapai'], $result['groups']->first()['rows']->pluck('name')->all());
    }

    public function test_br_wp41b_monitoring_presenter_uses_branch_schedule_bounds_for_ruler(): void
    {
        $branch = Branch::create(['name' => 'Cabang Ruler', 'code' => 'RUL', 'is_active' => true]);
        $secondBranch = Branch::create(['name' => 'Cabang Ruler Dua', 'code' => 'RUL2', 'is_active' => true]);
        $first = User::factory()->create(['branch_id' => $branch->id]);
        $second = User::factory()->create(['branch_id' => $secondBranch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        DB::table('app_settings')->updateOrInsert(['key' => 'sales_agenda.weekday_start_time'], ['value' => json_encode('07:30'), 'group' => 'sales_agenda', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->updateOrInsert(['key' => 'sales_agenda.weekday_end_time'], ['value' => json_encode('18:30'), 'group' => 'sales_agenda', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('sales_agenda.weekday_start_time');
        app(AppSettingResolver::class)->forget('sales_agenda.weekday_end_time');

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Ruler', 'coordinator_id' => null, 'sales' => collect([$first, $second])]],
            $date,
        );

        $this->assertSame('07:30', $result['ruler']['start']);
        $this->assertSame('18:30', $result['ruler']['end']);
    }

    public function test_br_wp41b_free_day_counts_outside_schedule_agendas_and_uses_neutral_status(): void
    {
        $branch = Branch::create(['name' => 'Cabang Libur', 'code' => 'LIB', 'is_active' => true]);
        $sales = User::factory()->create(['name' => 'Sales Libur', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-12', config('app.timezone'));
        Holiday::create(['date' => $date->toDateString(), 'name' => 'Libur Cabang', 'branch_id' => $branch->id]);
        ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda Hari Libur',
            'scheduled_date' => $date,
            'start_time' => '06:00',
            'end_time' => '07:00',
            'duration_minutes' => 60,
            'is_outside_schedule' => true,
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Libur', 'coordinator_id' => null, 'sales' => collect([$sales])]],
            $date,
        );

        $row = $result['groups']->first()['rows']->first();
        $this->assertSame('Hari bebas', $row['status']);
        $this->assertSame(1, $row['agenda_count']);
        $this->assertSame('Hari bebas, tanpa target.', $result['summary']);
        $this->assertSame(0, $result['status_counts']['belum_kirim']);
        $this->assertSame('06:00', $result['ruler']['start']);
        $this->assertSame('17:00', $result['ruler']['end']);
    }

    public function test_br_wp41b_monitoring_presenter_expands_ruler_to_early_agenda(): void
    {
        $branch = Branch::create(['name' => 'Cabang Pagi', 'code' => 'PAG', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Pagi', 'is_active' => true]);
        $sales = User::factory()->create(['name' => 'Sales Pagi', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        ContentItem::create([
            'branch_id' => $branch->id,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda Pagi',
            'scheduled_date' => $date,
            'start_time' => '06:00',
            'end_time' => '07:00',
            'duration_minutes' => 60,
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Pagi', 'coordinator_id' => null, 'sales' => collect([$sales])]],
            $date,
        );

        $this->assertSame('06:00', $result['ruler']['start']);
        $this->assertSame('17:00', $result['ruler']['end']);
    }

    public function test_br_wp41b_monitoring_presenter_applies_sales_filter_and_formats_total_status_counts(): void
    {
        $branch = Branch::create(['name' => 'Cabang Total', 'code' => 'TOT', 'is_active' => true]);
        $first = User::factory()->create(['name' => 'Sales Total', 'branch_id' => $branch->id]);
        $second = User::factory()->create(['name' => 'Sales Lain', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        SalesAgendaDaySubmission::create([
            'owner_user_id' => $first->id,
            'scheduled_date' => $date,
            'target_minutes' => 480,
            'normal_minutes_at_submission' => 60,
            'submitted_at' => now(),
        ]);
        ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda Total',
            'scheduled_date' => $date,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'duration_minutes' => 60,
            'status' => 'planned',
            'owner_user_id' => $first->id,
            'created_by' => $first->id,
        ]);

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Total', 'coordinator_id' => 501, 'sales' => collect([$first, $second])]],
            $date,
            ['sales_id' => $first->id],
        );

        $row = $result['groups']->first()['rows']->first();
        $this->assertSame(['Sales Total'], $result['groups']->first()['rows']->pluck('name')->all());
        $this->assertSame('1 jam', $row['total_label']);
        $this->assertSame('Kurang 7 jam', $row['status']);
        $this->assertSame(1, $result['status_counts']['kurang']);
    }

    public function test_br_wp41b_monitoring_presenter_limits_attention_names_and_filters_ruler_labels_near_end(): void
    {
        $branch = Branch::create(['name' => 'Cabang Perhatian', 'code' => 'ATT', 'is_active' => true]);
        $sales = collect(range(1, 7))->map(fn (int $number): User => User::factory()->create([
            'name' => 'Sales Perhatian '.$number,
            'branch_id' => $branch->id,
        ]));
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        $agenda = ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'team',
            'title' => 'Agenda sore',
            'scheduled_date' => $date,
            'start_time' => '20:00',
            'end_time' => '20:30',
            'duration_minutes' => 30,
            'status' => 'planned',
            'owner_user_id' => $sales->first()->id,
            'created_by' => $sales->first()->id,
        ]);
        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Perhatian', 'coordinator_id' => null, 'sales' => $sales]],
            $date,
        );

        $this->assertCount(5, $result['attention']['without_agenda_preview']);
        $this->assertSame(1, $result['attention']['without_agenda_remaining']);
        $this->assertSame(['Sales Perhatian 2', 'Sales Perhatian 3', 'Sales Perhatian 4', 'Sales Perhatian 5', 'Sales Perhatian 6'], $result['attention']['without_agenda_preview']->pluck('name')->all());
        $this->assertSame([480, 720, 960, 1230], $result['ruler']['labels']);
        $this->assertSame('Sales Perhatian 7', $result['attention']['without_agenda']->last()['name']);
    }

    public function test_br_wp41b_monitoring_presenter_drops_ruler_label_exactly_sixty_minutes_before_end(): void
    {
        $branch = Branch::create(['name' => 'Cabang Label', 'code' => 'LBL', 'is_active' => true]);
        $sales = User::factory()->create(['name' => 'Sales Label', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        DB::table('app_settings')->updateOrInsert(['key' => 'sales_agenda.weekday_start_time'], ['value' => json_encode('08:00'), 'group' => 'sales_agenda', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->updateOrInsert(['key' => 'sales_agenda.weekday_end_time'], ['value' => json_encode('21:00'), 'group' => 'sales_agenda', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('sales_agenda.weekday_start_time');
        app(AppSettingResolver::class)->forget('sales_agenda.weekday_end_time');

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Label', 'coordinator_id' => null, 'sales' => collect([$sales])]],
            $date,
        );

        $this->assertSame([480, 720, 960, 1260], $result['ruler']['labels']);
        $this->assertNotContains(1200, $result['ruler']['labels']);
    }

    public function test_br_wp41b_monitoring_presenter_exposes_team_target_label_for_status_chip(): void
    {
        $branch = Branch::create(['name' => 'Cabang Target', 'code' => 'TRG', 'is_active' => true]);
        $sales = User::factory()->create(['name' => 'Sales Target', 'branch_id' => $branch->id]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));

        $result = app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Target', 'coordinator_id' => null, 'sales' => collect([$sales])]],
            $date,
        );

        $this->assertSame('8 jam', $result['target_label']);
    }

    public function test_wp41b_monitoring_tinta_view_uses_compact_display_labels_and_vertical_attention_cards(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/partials/tema-tinta-monitoring-tim.blade.php'));
        $css = file_get_contents(resource_path('css/tema-tinta-monitoring.css'));

        $this->assertStringContainsString('Kurang dari', $view);
        $this->assertStringContainsString('<span>Total</span>', $view);
        $this->assertStringContainsString('sales belum punya agenda', $view);
        $this->assertStringContainsString('without_agenda_preview', $view);
        $this->assertStringContainsString('grid-template-columns: minmax(0, 1fr) 320px;', $css);
        $this->assertStringContainsString('grid-template-columns: 1fr;', $css);
        $this->assertStringContainsString('white-space: nowrap;', $css);
    }

    public function test_br_wp41b_monitoring_presenter_uses_one_agenda_query_for_thirty_sales(): void
    {
        $branch = Branch::create(['name' => 'Cabang Query', 'code' => 'QRY', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Query', 'is_active' => true]);
        $date = CarbonImmutable::parse('2026-08-11', config('app.timezone'));
        $sales = User::factory()->count(30)->create(['branch_id' => $branch->id]);
        $sales->each(fn (User $salesUser) => $salesUser->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]));
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'content_items')) {
                $queries++;
            }
        });

        app(TeamDayMonitoringPresenter::class)->present(
            User::factory()->create(['branch_id' => $branch->id]),
            [['title' => 'Tim Query', 'coordinator_id' => null, 'sales' => $sales]],
            $date,
        );

        $this->assertLessThanOrEqual(2, $queries);
    }

    public function test_br_wp41b_monitoring_changelog_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_10_120100_add_wp41b_monitoring_tim_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', 'Monitoring tim Tinta & Stabilo untuk Koordinator, SPV, dan Admin Cabang')->count());

        $migration->down();

        $this->assertSame(0, DB::table('changelogs')->whereNull('version')->where('title', 'Monitoring tim Tinta & Stabilo untuk Koordinator, SPV, dan Admin Cabang')->count());
    }
}
