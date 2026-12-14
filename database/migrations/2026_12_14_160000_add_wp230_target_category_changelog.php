<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Target lead bulanan per kategori di Pengaturan Aturan'],
            [
                'description' => 'Pengaturan mengisi bawaan target lead per kategori (Inhouse, OJT) yang diterapkan lewat tombol Terapkan ke bulan tertentu, bukan otomatis. Sales dengan kategori Belum ditentukan tidak diberi target, dan pengecualian per sales tidak ditimpa saat penerapan ulang. Menu Target Lead Sales dipindah menjadi kartu di Pengaturan Aturan.',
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
            ->where('title', 'Target lead bulanan per kategori di Pengaturan Aturan')
            ->delete();
    }
};
