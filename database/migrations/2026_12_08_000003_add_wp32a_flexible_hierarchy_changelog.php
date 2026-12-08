<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Hierarki Tim Sales Fleksibel';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'changed',
                'description' => 'Sales dapat ditempatkan langsung di bawah Supervisor, BM, atau Manager pada cabang yang sama. Monitoring, ekspor, dan validasi penempatan mempertahankan scope workspace serta prioritas mapping Koordinator Tim.',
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
