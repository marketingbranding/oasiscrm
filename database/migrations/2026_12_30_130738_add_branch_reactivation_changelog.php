<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Akses cabang aktif kembali saat pengguna kembali ke cabang lama';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Pemindahan lewat form pengguna atau bagan organisasi kini mengaktifkan kembali cabang tujuan dengan hak penugasan baru. Cabang lain dalam riwayat hanya aktif kembali jika dicentang di form. Sales dapat mengedit lagi Lead yang masih menjadi miliknya tanpa mengubah pemilik Lead yang sudah dialihkan.',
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
