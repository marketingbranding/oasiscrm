<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Susunan form jam agenda disederhanakan'],
            [
                'description' => 'Jam mulai dan selesai tampil berdampingan dengan lebar sama, pilihan 23.30 tersedia, dan ringkasan total serta pesan lintas tengah malam tidak lagi berulang pada tema lama maupun Tinta.',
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
            ->where('title', 'Susunan form jam agenda disederhanakan')
            ->delete();
    }
};
