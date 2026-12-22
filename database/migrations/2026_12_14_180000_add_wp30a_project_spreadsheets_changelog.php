<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Daftar file spreadsheet per proyek dan pemeriksa judul kolom'],
            [
                'description' => 'Superadmin dapat mengisi ID spreadsheet per proyek di halaman edit proyek, dan memeriksa file tersebut lewat tombol Periksa file atau perintah oasis:sheets:inspect. Pemeriksaan hanya membaca nama tab dan baris judul tiap tab, tanpa membaca isi baris data dan tanpa menulis ke spreadsheet. File lama per cabang dan sinkronnya tidak diubah.',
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
            ->where('title', 'Daftar file spreadsheet per proyek dan pemeriksa judul kolom')
            ->delete();
    }
};
