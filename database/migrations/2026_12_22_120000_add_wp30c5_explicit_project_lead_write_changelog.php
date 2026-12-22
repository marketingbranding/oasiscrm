<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Penulisan lead proyek idempoten ke rentang eksplisit';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Pengiriman lead ke tab Lead file proyek kini menulis ke rentang baris eksplisit dan kolom oasis_sync_id tanpa menyisipkan baris, sehingga percobaan ulang tidak membuat duplikasi. Payload Google dinormalisasi agar setiap baris menjadi array JSON berurutan tanpa nilai null.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
        }
    }
};
