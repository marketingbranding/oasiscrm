<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Buku Saku Cabang untuk Branch Manager'],
            [
                'description' => 'Branch Manager kini memiliki layar Buku Saku Cabang hanya lihat dengan tab Ringkasan cabang, Hari ini, dan Kinerja periode yang dapat disaring per proyek. Ringkasan menampilkan peta cabang, kartu per proyek berisi target lead, laju hari berjalan, rencana terkirim, lead tanpa kabar, daftar Perlu keputusan BM, dan corong lead per tahap; Hari ini dikelompokkan per proyek lalu koordinator; Kinerja periode memakai tabel tim dengan subtotal per proyek. Tabel kinerja SPV kini menampilkan nama koordinator sebagai sub-teks sales, bukan nama cabang.',
                'category' => 'added',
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
            ->where('title', 'Buku Saku Cabang untuk Branch Manager')
            ->delete();
    }
};
