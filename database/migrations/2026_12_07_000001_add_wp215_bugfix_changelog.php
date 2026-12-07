<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Perbaikan pasca-rilis Buku Saku Sales dan Agenda';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Memperbaiki metadata Lead Sales, progres Lead lama, tampilan mobile, pencegahan submit ganda, pengelolaan Agenda dengan bukti, penanganan foto HEIC, notifikasi, dan label alur Buku Saku Sales.',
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
