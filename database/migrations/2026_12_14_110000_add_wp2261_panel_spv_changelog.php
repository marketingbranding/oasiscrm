<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Panel detail sales SPV tanpa muat ulang'],
            [
                'description' => 'Membuka detail sales di Monitoring Tim SPV tidak lagi memuat ulang halaman. Panel langsung terbuka dengan kerangka nama sales, menyimpan alamat halaman di riwayat peramban, menutup lewat tombol tutup, klik latar, atau tombol Escape, dan memuat 20 lead berikutnya dengan menambah baris. Tampilan panel kini memakai kotak per bagian untuk jam kegiatan 7 hari dengan garis target, posisi lead per tahap, dan kegiatan hari ini.',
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
            ->where('title', 'Panel detail sales SPV tanpa muat ulang')
            ->delete();
    }
};
