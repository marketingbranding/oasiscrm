<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Rombak Monitoring Tim SPV tema lama'],
            [
                'description' => 'Halaman Monitoring Tim SPV tema lama kini menampilkan penggaris rencana harian semua supervisor, empat angka utama, tabel dan kartu sales dengan filter status, daftar perlu perhatian dan koordinator, serta panel detail sales berisi tujuh hari terakhir, kegiatan hari ini, dan lead per tahap. Tampilan tema tinta tidak berubah.',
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
            ->where('title', 'Rombak Monitoring Tim SPV tema lama')
            ->delete();
    }
};
