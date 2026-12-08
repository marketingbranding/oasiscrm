<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Perbaikan status kosong dan validasi filter tanggal Lead Saya';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Menampilkan periode pada status kosong Lead Saya, menyediakan aksi untuk menampilkan semua lead, dan mengembalikan filter tanggal custom yang tidak valid ke Semua dengan pesan validasi berbahasa Indonesia.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
    }
};
