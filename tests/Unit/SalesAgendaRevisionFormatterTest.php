<?php

namespace Tests\Unit;

use App\Models\SalesAgendaRevision;
use App\Support\SalesAgendaRevisionFormatter;
use Tests\TestCase;

class SalesAgendaRevisionFormatterTest extends TestCase
{
    public function test_br_revision_history_contains_only_changed_fields_with_indonesian_labels_and_values(): void
    {
        $revision = new SalesAgendaRevision([
            'before_snapshot' => [
                'sales_activity_category' => 'Follow-up',
                'title' => 'Kegiatan lama',
                'start_time' => '09:00:00',
                'end_time' => '10:00:00',
                'duration_minutes' => 60,
                'location' => null,
            ],
            'after_snapshot' => [
                'sales_activity_category' => 'Follow-up',
                'title' => 'Kegiatan baru',
                'start_time' => '09:00:00',
                'end_time' => '10:30:00',
                'duration_minutes' => 90,
                'location' => 'Kantor',
            ],
        ]);

        $formatter = new SalesAgendaRevisionFormatter;
        $changes = $formatter->changedFields($revision);

        $this->assertSame(['title', 'end_time', 'duration_minutes', 'location'], array_column($changes, 'field'));
        $this->assertSame('Kegiatan', $changes[0]['label']);
        $this->assertSame('10:00', $formatter->value($changes[1]['before'], 'end_time'));
        $this->assertSame('90 menit', $formatter->value($changes[2]['after'], 'duration_minutes'));
        $this->assertSame('belum diisi', $formatter->value(null, 'location'));
    }
}
