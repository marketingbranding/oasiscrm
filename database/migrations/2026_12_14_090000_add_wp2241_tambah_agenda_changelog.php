<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Perbaiki tombol tambah agenda yang hilang'],
            [
                'description' => 'Sales yang sudah menyelesaikan semua kegiatan hari ini kini kembali melihat tombol Tambah agenda di kotak rencana, lengkap dengan baris agenda dan tombol Ubah seperti pada draft, sehingga rencana tetap bisa dilengkapi dan dikirim ke koordinator.',
                'category' => 'fixed',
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
            ->where('title', 'Perbaiki tombol tambah agenda yang hilang')
            ->delete();
    }
};
