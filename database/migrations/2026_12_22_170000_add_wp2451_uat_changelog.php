<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Perbaikan hasil UAT akses Dana Talangan dan Pengeluaran';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Tombol Edit pada detail Dana Talangan hanya tampil bila pengguna boleh mengubah record. Kolom beku tabel Dana Talangan menyesuaikan saat kolom centang tidak dirender. Label tombol ekspor mengikuti aksi yang tersedia. Tulis Pengeluaran dan Kategori Pengeluaran ditolak selama sesi impersonasi.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
        }
    }
};
