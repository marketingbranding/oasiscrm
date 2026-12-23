<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Modal ubah lead mempertahankan pilihan dan hasil simpan';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Modal ubah lead kini menampilkan pilihan sumber, kanal, dan aktivitas sesuai data tersimpan, mempertahankan nilai historis, serta menutup modal dan memperbarui daftar setelah penyimpanan berhasil.',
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
