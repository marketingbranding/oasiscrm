<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Pemisahan proyek ke cabang baru'],
            [
                'category' => 'added',
                'description' => 'Menambahkan perintah pemisahan proyek ke cabang baru dengan dry-run, execute transaksional, laporan rollback, dan perlindungan data ambigu.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', 'Pemisahan proyek ke cabang baru')->delete();
    }
};
