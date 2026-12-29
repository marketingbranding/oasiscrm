<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Label Sales Langsung di Bagan Tim';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Sales yang tidak memiliki Koordinator Tim tetapi memiliki Atasan Langsung Supervisor, Branch Manager, atau Manager yang aktif, terverifikasi, dan berada pada cabang utama yang sama tidak lagi ditandai sebagai Tanpa koordinator. Nama Atasan tetap ditampilkan pada Bagan Tim.',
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
