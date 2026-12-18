<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Perbaikan pengaman 405 agar pesan aman tampil untuk pengguna login';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Tautan lama di tab HP kini diarahkan lewat halaman kembali yang aktif bersesi, sehingga pengguna login sampai di halaman utama perannya dengan pesan bahwa data tersimpan aman. Halaman error menampilkan satu tombol netral "Kembali ke OASIS" dan tidak lagi keliru menampilkan tombol masuk untuk pengguna yang sudah login.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
    }
};
