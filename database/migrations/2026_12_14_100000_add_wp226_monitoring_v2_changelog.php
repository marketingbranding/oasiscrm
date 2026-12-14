<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Monitoring Tim SPV v2 dua tab'],
            [
                'description' => 'Halaman Monitoring Tim SPV kini dibagi dua tab: Rencana harian dengan pengelompokan status dan penggaris jam termasuk arsir istirahat, serta Kinerja periode berisi disiplin rencana dan lead yang bergerak per sales dengan hitungan yang sama seperti Laporan Aktivitas Sales. Panel detail sales kini memiliki tab Ringkasan dan Lead dengan pencarian, filter tahap, dan tautan ke detail lead.',
                'category' => 'changed',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Monitoring Tim SPV v2 dua tab')
            ->delete();
    }
};
