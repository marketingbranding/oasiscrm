<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITLE = 'Edit agenda terkirim dengan alasan dan riwayat perubahan';

    public function up(): void
    {
        Schema::create('sales_agenda_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_item_id')->nullable()->constrained('content_items')->nullOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->timestamps();

            $table->index(['content_item_id', 'created_at']);
        });

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'changed',
                'description' => 'Pemilik dapat mengoreksi agenda hari ini yang sudah dikirim dengan alasan; perubahan tersimpan dalam riwayat dan diberitahukan kepada pihak yang memantau.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
        Schema::dropIfExists('sales_agenda_revisions');
    }
};
