<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITLE = 'Pengajuan sales menyimpan status dan semua proyek';

    public function up(): void
    {
        Schema::table('sales_onboarding_proposals', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_onboarding_proposals', 'sales_category')) {
                $table->string('sales_category')->nullable();
            }
            if (! Schema::hasColumn('sales_onboarding_proposals', 'project_ids')) {
                $table->json('project_ids')->nullable();
            }
        });

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'added',
                'description' => 'Form tambah pengguna kini meminta Status Sales Inhouse/OJT untuk peran Sales, dan pengajuan onboarding sales menyimpan status tersebut beserta seluruh proyek yang dipilih.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
        Schema::table('sales_onboarding_proposals', function (Blueprint $table): void {
            foreach (['sales_category', 'project_ids'] as $column) {
                if (Schema::hasColumn('sales_onboarding_proposals', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
