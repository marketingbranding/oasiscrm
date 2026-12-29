<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Pindah Sales dan Ganti Koordinator di Bagan Tim';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'added',
                'description' => 'Tab Bagan Tim pada Struktur Organisasi kini dapat memindahkan Sales ke koordinator lain dengan tombol Pindah atau menyeret kartu Sales ke kartu koordinator, dan dapat mengganti koordinator sehingga seluruh anggota tim berpindah sekaligus. Setiap perpindahan selalu melewati dialog konfirmasi berisi nama Sales, koordinator lama, dan koordinator baru; tujuan hanya koordinator aktif pada cabang utama yang sama. Penugasan lama ditutup tanpa dihapus dan tercatat siapa yang memindahkannya, peran/status/cabang/proyek/Atasan Langsung/pemilik lead/target tidak berubah, dan bila susunan sudah berubah data ditolak dengan ajakan memuat ulang.',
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
