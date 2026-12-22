<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Ketahanan kirim lead ke file proyek saat kuota Google penuh';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'fixed',
                    'description' => 'Pengiriman lead ke tab Lead file proyek kini menunggu lebih lama saat Google membatasi permintaan (429) sebelum mencoba lagi, kegagalan tulis pada satu batch tidak lagi menyembunyikan jumlah yang sudah tertulis pada batch sebelumnya, dan append yang gagal karena gangguan server tidak diulang agar tidak membuat baris ganda. Pencocokan nama sales_pic kini mengutamakan kecocokan persis. Halaman edit proyek juga meminta file dibagikan sebagai Editor dan label tombol simpan diperjelas.',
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
