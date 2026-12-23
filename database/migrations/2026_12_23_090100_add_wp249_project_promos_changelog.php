<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Daftar promo per proyek dari spreadsheet proyek';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'added',
                    'description' => 'Menu Promo memiliki tab "Per proyek (dari spreadsheet)" yang menampilkan nama promo, periode, keterangan, dan status setiap proyek. Daftar dibaca dari tab Promo pada file spreadsheet proyek, diperbarui terjadwal, dan hanya bisa dilihat. Promo yang hilang dari spreadsheet ditandai berakhir, tidak dihapus.',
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
