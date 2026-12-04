<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Siklus pengajuan onboarding Sales diperbarui';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'changed',
                'description' => 'Admin Cabang memakai wizard onboarding bersama untuk mengajukan Sales, membatalkan pengajuan pending, dan mengirim ulang pengajuan yang ditolak. Daftar proposal kini berscope dan memiliki konfirmasi tindakan.',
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
