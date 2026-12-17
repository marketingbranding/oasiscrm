<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITLE = 'Jam istirahat tidak dihitung dan aksi kegiatan koordinator';

    private const PREVIOUS = 'Mulai tanggal live, menit yang beririsan dengan jam istirahat tidak dihitung ke target harian. Koordinator (dan SPV/BM fallback) kini dapat memindahkan tanggal serta menghapus kegiatan dari menu per kegiatan, dan agenda dibatalkan tidak lagi tampil sebagai baris pada jadwal harian.';

    private const CURRENT = 'Mulai tanggal live, menit yang beririsan dengan jam istirahat tidak dihitung ke target harian dan catatannya tampil pada panel koordinator, SPV, dan BM. Koordinator (dan SPV/BM fallback) serta Superadmin/Pusat dapat memindahkan tanggal serta menghapus kegiatan dari menu per kegiatan pada jadwal maupun tampilan monitoring admin. Agenda dibatalkan tidak lagi tampil sebagai baris pada jadwal harian.';

    public function up(): void
    {
        if (! Schema::hasTable('changelogs')) {
            return;
        }

        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', self::TITLE)
            ->update(['description' => self::CURRENT, 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('changelogs')) {
            return;
        }

        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', self::TITLE)
            ->where('description', self::CURRENT)
            ->update(['description' => self::PREVIOUS, 'updated_at' => now()]);
    }
};
