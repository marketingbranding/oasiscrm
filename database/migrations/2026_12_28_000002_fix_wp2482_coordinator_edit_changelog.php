<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Koordinator Tim tidak terlepas saat akun sales diedit';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Form edit pengguna kini menampilkan koordinator tim tersimpan dengan benar, termasuk koordinator historis yang tidak lagi ada di daftar pilihan, dan menyimpannya tanpa perubahan tidak lagi melepas penugasan koordinator.',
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
