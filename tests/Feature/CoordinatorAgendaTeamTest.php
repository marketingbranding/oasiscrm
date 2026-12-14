<?php

namespace Tests\Feature;

use Tests\TestCase;

class CoordinatorAgendaTeamTest extends TestCase
{
    public function test_coordinator_agenda_workspace_supports_team_create_update_and_monitoring_scope(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));
        $service = file_get_contents(app_path('Services/CoordinatorSalesMonitoringService.php'));

        // WP-2.27 G: lembar "+ Kegiatan untuk sales" memakai form agenda sales
        // yang sama (kategori chip, jam mulai/selesai, tombol durasi).
        $this->assertStringContainsString('Buku Saku Tim', $view);
        $this->assertStringContainsString('sales_activity_category', $view);
        $this->assertStringContainsString("route('sales-agendas.store')", $view);
        $this->assertStringContainsString('name="start_time"', $view);
        $this->assertStringContainsString('name="end_time"', $view);
        $this->assertStringContainsString('+30 mnt', $view);
        $this->assertStringContainsString('Dari koordinator. Sales tetap mengisi hasil dan bukti.', $view);
        $this->assertStringNotContainsString("route('sales-agendas.reschedule')", $view);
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

        // WP-2.27: daftar sales dikelompokkan per status dengan penggaris bersama
        // (koordinator mendapat tombol Ingatkan/+ Kegiatan per baris), dan bar
        // bawah HP berubah menjadi "N dipilih" saat lead dicentang.
        foreach ([
            'coordinator-lead-cards',
            'coordinator-bottom-nav',
            'coordinator-activity-ruler',
            'coordinator-activity-slots',
            'partials.team-day-board',
            'dipilih',
            'Alihkan ke',
        ] as $contract) {
            $this->assertStringContainsString($contract, $view);
        }
        $this->assertStringContainsString('team-remind', $board);
        $this->assertStringContainsString('team-activity', $board);
        $this->assertStringContainsString('Ingatkan', $board);
        $this->assertStringContainsString('+ Kegiatan', $board);
    }
}
