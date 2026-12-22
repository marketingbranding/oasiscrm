<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class SchedulerTest extends TestCase
{
    public function test_presence_cleanup_is_scheduled_hourly_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'oasis:presence-cleanup'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_project_leads_push_overlap_lock_covers_quota_backoff_window(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'oasis:project-leads:push'));

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        // Backoff 429 per operasi bisa menjumlah 5+15+30+60 detik; untuk 13 proyek
        // kunci 30 menit terlalu pendek, jadi kunci harus menutup jendela itu.
        $this->assertSame(120, $event->expiresAt);
    }

    public function test_notification_cleanup_is_scheduled_weekly_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'oasis:notifications-cleanup'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * 0', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
