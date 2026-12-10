<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Perbaiki formulir agenda dan kartu draft rencana';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            ['description' => 'Form tambah dan ubah agenda tidak lagi meminta hasil awal; kartu draft menampilkan agenda hari itu dan tetap menyediakan aksi kirim.', 'category' => 'fixed', 'created_by' => null, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
    }
};
