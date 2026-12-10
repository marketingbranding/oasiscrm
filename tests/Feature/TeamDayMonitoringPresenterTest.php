<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\SalesAgendaDaySubmission;
use App\Models\User;
use App\Services\TeamDayMonitoringPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamDayMonitoringPresenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_presenter_builds_statuses_and_excludes_cancelled_agendas(): void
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
            [['title' => 'Tim Presenter', 'sales' => collect([$sales])]],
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
}
