<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Pilihan promo lead mengikuti proyek dan tanggal lead';

    public function up(): void
    {
        if (! Schema::hasTable('changelogs')) {
            return;
        }

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'changed',
                'description' => 'Form tambah dan ubah lead menampilkan promo yang berlaku untuk proyek serta Tanggal Lead. Promo tersimpan tetap dipertahankan selama proyek tidak diganti, dan daftar promo memuat keterangan serta Tanggal Selesai.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('changelogs')) {
            return;
        }

        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', self::CHANGELOG_TITLE)
            ->delete();
    }
};
