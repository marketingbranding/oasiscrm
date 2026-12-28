<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Konfirmasi persetujuan OJT ke Inhouse dan konsistensi badge proposal';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Persetujuan pengajuan OJT ke Inhouse kini meminta konfirmasi dengan detail Sales, cabang, tanggal mulai, dan pengaju. Badge proposal tertunda mencakup pengajuan OJT ke Inhouse dan konsisten pada tab proposal serta Manajemen Pengguna.',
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
