<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Catat tahap dari daftar lead dan rapikan Rencana Harian'],
            [
                'description' => 'Tahap lead kini bisa dicatat langsung dari daftar Lead Saya lewat lembar bawah Catat tahap, detail lead menjadi halaman lihat dengan perjalanan lead dan koreksi tahap hanya untuk yang berhak. Rencana Harian menampilkan struk saat target tercapai, bar bawah kirim yang jelas, strip minggu tanpa tanda di hari ini, dan ringkasan minggu dalam tiga kotak angka.',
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
            ->where('title', 'Catat tahap dari daftar lead dan rapikan Rencana Harian')
            ->delete();
    }
};
