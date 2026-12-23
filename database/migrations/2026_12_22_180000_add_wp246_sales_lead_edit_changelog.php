<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Perbaikan ubah lead oleh sales tidak bergeser sendiri';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Saat sales mengubah lead, Tanggal Lead dan Proyek memakai nilai yang dikirim atau nilai tersimpan, bukan tanggal hari ini atau proyek utama. Cabang diturunkan dari proyek yang dipilih. Perubahan tanggal lead dan proyek dicatat dengan nilai lama dan baru pada riwayat lead tanpa data konsumen pribadi.',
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
