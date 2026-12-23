<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Sales memilih proyek saat menambah lead dan tanggal lead dibatasi sampai hari ini';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'changed',
                    'description' => 'Sales yang punya lebih dari satu proyek memilih proyek tujuan saat menambah lead, dan tombol simpan menyebut nama proyeknya. Proyek di luar penugasan aktif atau proyek nonaktif ditolak. Tanggal lead tidak boleh lebih dari hari ini, baik saat menambah maupun mengubah lead.',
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
