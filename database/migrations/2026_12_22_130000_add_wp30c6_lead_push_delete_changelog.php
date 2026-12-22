<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Perapian nomor HP dan penghapusan Lead saat sinkronisasi lama mati';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Push Lead proyek merapikan nomor HP hanya pada nilai yang dikirim ke file dan hash-nya tanpa mengubah data OASIS. Lead yang memiliki tujuan sinkronisasi lama dapat dihapus lokal saat sinkronisasi lama mati, dengan catatan aktivitas bahwa spreadsheet lama tidak ditandai; alur penandaan spreadsheet tetap berlaku saat sinkronisasi aktif.',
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
