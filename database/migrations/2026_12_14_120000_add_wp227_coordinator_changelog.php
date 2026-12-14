<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Buku Saku Tim koordinator dengan pengingat sales'],
            [
                'description' => 'Layar koordinator kini satu lapis tab Hari ini, Lead tim, dan Laporan. Tanggal dipilih lewat kalender bulanan dengan titik status kirim tim (dipakai juga SPV), daftar sales memakai penggaris bersama dengan arsir istirahat, dan kartu Perlu tindakan menyediakan pengingat rencana/hasil per alasan dengan batas 24 jam per alasan. Koordinator dapat menambahkan kegiatan untuk sales dengan jam mulai/selesai yang tampil di penggaris Rencana Harian sales berlabel Dari koordinator, serta meminta ubah kegiatan buatan sales lewat catatan yang muncul sebagai pita di Buku Saku sales.',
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
            ->where('title', 'Buku Saku Tim koordinator dengan pengingat sales')
            ->delete();
    }
};
