<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Monitoring tim Tinta & Stabilo untuk Koordinator, SPV, dan Admin Cabang';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'added',
                'description' => 'Monitoring tim bertema Tinta & Stabilo menampilkan rencana harian, rentang kegiatan, status target, filter, dan panel perhatian tanpa mengubah tampilan legacy saat tema nonaktif.',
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
