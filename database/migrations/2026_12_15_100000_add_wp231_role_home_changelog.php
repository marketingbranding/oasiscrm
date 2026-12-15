<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Beranda per peran untuk BM, SPV, dan Koordinator'],
            [
                'description' => 'Dashboard untuk Branch Manager, Supervisor, dan Koordinator kini berupa beranda singkat dengan salam, keadaan hari ini, daftar Yang perlu dikerjakan, kartu Antrean Lead, dan ringkasan periode yang mengarahkan ke Buku Saku. Angka beranda memakai data yang sama dengan Buku Saku. Peran lain tetap memakai dashboard lama.',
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
            ->where('title', 'Beranda per peran untuk BM, SPV, dan Koordinator')
            ->delete();
    }
};
