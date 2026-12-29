<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Bagan Tim pada Struktur Organisasi';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'added',
                'description' => 'Halaman Struktur Organisasi kini membuka Bagan Tim sebagai tampilan bawaan. Bagan menampilkan susunan pimpinan cabang, supervisor, koordinator, dan sales per cabang utama, termasuk tim sales dari penugasan koordinator yang masih berlaku. Sales tanpa koordinator, koordinator tanpa anggota, koordinator atau supervisor tanpa atasan, dan relasi cabang berbeda ditandai agar mudah diperiksa. Kanvas struktur lama tetap tersedia sebagai pilihan kedua dan tidak berubah perilakunya. Bagan Tim hanya untuk melihat dan mengikuti hak akses organisasi yang sudah ada.',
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
