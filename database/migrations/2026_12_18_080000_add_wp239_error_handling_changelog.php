<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Halaman error berbahasa Indonesia dan pengaman tautan lama di HP';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Tautan lama yang tertinggal di tab HP (mis. setelah unggah foto agenda) kini diarahkan aman ke halaman utama Buku Saku dengan pesan bahwa data tersimpan aman, bukan halaman 405. Error 405 dan 419 dicatat ke log harian tanpa isi form. Halaman error 403, 404, 405, 419, 500, dan 503 kini berbahasa Indonesia yang mudah dipahami.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
    }
};
