<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Konsistensi pilihan promo pada form lead';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Pilihan promo pada form lead kini mengikuti proyek dan tanggal aktif, mempertahankan promo tersimpan saat edit, mereset pilihan saat konteks berubah, serta menampilkan status loading dan error yang dapat diumumkan pembaca layar.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', self::TITLE)
            ->delete();
    }
};
