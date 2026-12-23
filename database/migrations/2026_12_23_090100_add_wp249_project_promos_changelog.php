<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Daftar promo per proyek dari spreadsheet proyek';

    public function up(): void
    {
        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'added',
                    'description' => 'Menu Promo memiliki tab "Per proyek (dari spreadsheet)" yang hanya menampilkan proyek berfile spreadsheet aktif, dengan nama promo, periode, keterangan multi-baris, dan status. Daftar dibaca dari tab Promo file proyek dan hanya bisa dilihat. Baris yang Nama Promo-nya error dilewati; error pada ID Promo, tanggal, atau keterangan membuat kolom itu kosong tanpa membuang promonya, dan semua hal yang perlu diperbaiki tampil sebagai peringatan pada halaman. Nama promo kembar digabung memakai Tanggal Mulai paling awal dan Tanggal Selesai paling akhir; penggabungan hanya dilaporkan oleh perintah sinkron. Promo yang hilang dari spreadsheet ditandai berakhir, tidak dihapus, kecuali saat pembacaan menemukan error nama. Setelah tambah, ubah, atau impor promo cabang, halaman kembali ke tab "Per cabang". Nama promo panjang dan keterangan kini turun baris tanpa terpotong, dan di layar HP setiap promo tampil sebagai kartu bertumpuk dengan nama, periode, status, lalu keterangan.',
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
