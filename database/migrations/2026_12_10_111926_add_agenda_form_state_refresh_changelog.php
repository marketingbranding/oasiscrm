<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => 'Ringkasan jam agenda diperbarui saat form dibuka'],
            [
                'description' => 'Ringkasan total durasi dan jam selesai kini langsung mengikuti agenda yang dipilih saat menambah atau mengubah agenda, tanpa menyisakan pesan validasi sebelumnya.',
                'category' => 'fixed',
                'created_by' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')
            ->whereNull('version')
            ->where('title', 'Ringkasan jam agenda diperbarui saat form dibuka')
            ->delete();
    }
};
