<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Aksi koordinator oleh SPV dan BM untuk sales tanpa koordinator'],
            [
                'description' => 'Supervisor kini dapat mengingatkan, menambah kegiatan, dan meminta ubah kegiatan untuk Sales aktif yang langsung di bawahnya tanpa koordinator aktif. Branch Manager mendapat aksi yang sama untuk Sales di cabangnya yang langsung ke BM, yaitu tanpa koordinator dan tanpa SPV aktif. Sales yang sudah punya koordinator tetap hanya dapat dilihat. Pengingat dan permintaan ubah menampilkan nama serta jabatan pengirim pada pita pengingat, notifikasi, dan pesan WhatsApp.',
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
            ->where('title', 'Aksi koordinator oleh SPV dan BM untuk sales tanpa koordinator')
            ->delete();
    }
};
