<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Form agenda tambahan hari terkirim dapat dibuka'],
            [
                'description' => 'Tombol tambah rencana pada hari yang sudah terkirim kini langsung membuka form agenda tambahan, termasuk pada tampilan ponsel.',
                'category' => 'fixed',
                'created_by' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Form agenda tambahan hari terkirim dapat dibuka')
            ->delete();
    }
};
