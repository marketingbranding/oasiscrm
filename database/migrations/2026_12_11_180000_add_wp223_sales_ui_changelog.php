<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Rapikan tampilan Sales di ponsel';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'changed',
                'description' => 'Pengingat harian Buku Saku, peringatan rencana belum lengkap, status Semua kegiatan, banner Lead Saya, kartu Lead Saya di ponsel, huruf halaman sales, label progres lead, tombol Tandai selesai, dan teks bantu hasil agenda dirapikan pada tema lama.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', self::TITLE)
            ->delete();
    }
};
