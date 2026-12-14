<?php

namespace Tests\Feature;

use Tests\TestCase;

class CoordinatorAgendaTeamTest extends TestCase
{
    public function test_coordinator_agenda_workspace_supports_team_create_update_and_monitoring_scope(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));
        $sheets = file_get_contents(resource_path('views/crm/sales-pocketbook/partials/team-action-sheets.blade.php'));
        $service = file_get_contents(app_path('Services/CoordinatorSalesMonitoringService.php'));

        // WP-2.27 G: lembar "+ Kegiatan untuk sales" memakai form agenda sales
        // yang sama (kategori chip, jam mulai/selesai, tombol durasi).
        $this->assertStringContainsString('Buku Saku Tim', $view);
        $this->assertStringContainsString('sales_activity_category', $sheets);
        $this->assertStringContainsString("route('sales-agendas.store')", $sheets);
        $this->assertStringContainsString('name="start_time"', $sheets);
        $this->assertStringContainsString('name="end_time"', $sheets);
        $this->assertStringContainsString('+30 mnt', $sheets);
        $this->assertStringContainsString('Dari atasan. Sales tetap mengisi hasil dan bukti.', $sheets);
        $this->assertStringNotContainsString("route('sales-agendas.reschedule')", $view);
        $this->assertStringNotContainsString("route('sales-agendas.reschedule')", $sheets);
        $this->assertStringContainsString("->whereIn('owner_user_id', \$salesIds)", $service);
        $this->assertStringContainsString("->whereIn('branch_id', \$scope['branch_ids'])", $service);
        $this->assertStringContainsString("->whereIn('sales_project_id', \$scope['project_ids'])", $service);
        $this->assertStringContainsString("->whereDate('scheduled_date', '>='", $service);
        $this->assertStringContainsString("->whereDate('scheduled_date', '<='", $service);
        $this->assertStringContainsString('abort_if($salesId && ! $filterSalesUsers->contains', $service);
        $this->assertStringContainsString('canManageAgenda', $service);
    }

    public function test_coordinator_agenda_has_a_mobile_card_composition_and_separate_update_queue(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));
        $board = file_get_contents(resource_path('views/crm/sales-pocketbook/partials/team-day-board.blade.php'));
        $sheets = file_get_contents(resource_path('views/crm/sales-pocketbook/partials/team-action-sheets.blade.php'));

        // WP-2.27: daftar sales dikelompokkan per status dengan penggaris bersama
        // (koordinator mendapat tombol Ingatkan/+ Kegiatan per baris), dan bar
        // bawah HP berubah menjadi "N dipilih" saat lead dicentang.
        foreach ([
            'coordinator-lead-cards',
            'coordinator-bottom-nav',
            'partials.team-day-board',
            'partials.team-action-sheets',
            'dipilih',
            'Alihkan ke',
        ] as $contract) {
            $this->assertStringContainsString($contract, $view);
        }
        $this->assertStringContainsString('coordinator-activity-ruler', $sheets);
        $this->assertStringContainsString('coordinator-activity-slots', $sheets);
        $this->assertStringContainsString('team-remind', $board);
        $this->assertStringContainsString('team-activity', $board);
        $this->assertStringContainsString('Ingatkan', $board);
        $this->assertStringContainsString('+ Kegiatan', $board);
    }
}
