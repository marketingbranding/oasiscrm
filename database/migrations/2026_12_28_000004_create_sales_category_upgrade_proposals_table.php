<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITLE = 'Pengajuan perubahan status Sales OJT ke Inhouse';

    public function up(): void
    {
        Schema::create('sales_category_upgrade_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->date('effective_date');
            $table->text('notes')->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->uuid('decision_token')->unique();
            $table->foreignId('pending_sales_user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'added',
                'description' => 'Admin Cabang dapat mengajukan perubahan status Sales dari OJT ke Inhouse untuk disetujui Superadmin. Pengajuan menyimpan tanggal mulai, catatan, pengaju, penyetuju, dan riwayat keputusan.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
        Schema::dropIfExists('sales_category_upgrade_proposals');
    }
};
