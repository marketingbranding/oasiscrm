<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITLE = 'Jam istirahat tidak dihitung dan aksi kegiatan koordinator';

    public function up(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')->updateOrInsert(
                ['key' => 'sales_agenda.break_excluded_from'],
                [
                    'value' => json_encode(CarbonImmutable::now(config('app.timezone'))->toDateString()),
                    'group' => 'sales_agenda',
                    'updated_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::TITLE],
                [
                    'category' => 'changed',
                    'description' => 'Mulai tanggal live, menit yang beririsan dengan jam istirahat tidak dihitung ke target harian. Koordinator (dan SPV/BM fallback) kini dapat memindahkan tanggal serta menghapus kegiatan dari menu per kegiatan, dan agenda dibatalkan tidak lagi tampil sebagai baris pada jadwal harian.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')->where('key', 'sales_agenda.break_excluded_from')->delete();
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
        }
    }
};
