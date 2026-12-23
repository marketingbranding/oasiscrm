<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('konsumen-progress:sync')->everyTenMinutes()->withoutOverlapping(30)->name('konsumen-progress-sync');
Schedule::command('dana-talangan:sync')->everyTenMinutes()->withoutOverlapping(30)->name('dana-talangan-sync');
Schedule::command('sales-lead-lifecycle:sync')->everyTenMinutes()->withoutOverlapping(30)->name('sales-lead-lifecycle-sync');
// Kunci 120 menit: satu episode 429 penuh menjeda 5+15+30+60 detik; untuk 13 proyek
// jendela jeda itu saja mencapai ~24 menit (belum latensi panggilan), sehingga kunci
// 30 menit lama bisa kedaluwarsa saat run masih berjalan dan dua run bisa tumpang
// tindih. Kunci dilepas saat command selesai, jadi nilai besar hanya menahan run
// yang benar-benar masih berjalan (atau proses yang menggantung).
Schedule::command('oasis:project-leads:push')->everyThirtyMinutes()->withoutOverlapping(120)->onOneServer()->name('project-leads-push');
Schedule::command('oasis:project-promos:sync')->cron('10,40 * * * *')->withoutOverlapping(30)->onOneServer()->name('project-promos-sync');
Schedule::command('oasis:sales-agenda-reminders')->everyMinute()->withoutOverlapping(2)->name('sales-agenda-reminders');
Schedule::command('oasis:attention-summaries')->everyMinute()->withoutOverlapping(2)->name('attention-summaries');
Schedule::command('agenda-evidence:archive-weekly')->weeklyOn(0, '02:00')->withoutOverlapping(120)->name('agenda-evidence-archive-weekly');
Schedule::command('oasis:presence-cleanup')->hourly()->withoutOverlapping(120)->name('presence-cleanup');
Schedule::command('oasis:notifications-cleanup')->weekly()->withoutOverlapping(120)->name('notifications-cleanup');
Schedule::command('oasis:user-import-cleanup')->daily()->withoutOverlapping(120)->name('user-import-cleanup');
