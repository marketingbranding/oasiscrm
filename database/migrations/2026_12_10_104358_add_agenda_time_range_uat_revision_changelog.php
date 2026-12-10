<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Form jam agenda diperbaiki berdasarkan UAT staging'],
            [
                'description' => 'Pilihan jam agenda kini menampilkan jam selesai, chip durasi, total durasi, validasi lintas tengah malam, dan daftar draft yang lebih mudah dibaca.',
                'category' => 'fixed',
                'created_by' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Form jam agenda diperbaiki berdasarkan UAT staging')
            ->delete();
    }
};
