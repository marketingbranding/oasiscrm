<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Koordinator lama tidak terbawa saat sales pindah cabang';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Saat akun sales dipindahkan ke cabang lain, koordinator dari cabang lama tidak lagi ikut terbawa. Pilih Koordinator Tim di cabang baru atau Atasan Langsung pada cabang baru sebelum menyimpan.',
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
