<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Penyesuaian kartu Monitoring Tim untuk layar HP dan kolom total';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'changed',
                'description' => 'Baris Monitoring Tim menjadi kartu bertumpuk di layar HP, label penggaris hanya menampilkan jam awal dan akhir, serta kolom total dan status dipisahkan agar tidak bertumpuk.',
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
