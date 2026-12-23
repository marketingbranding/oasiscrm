<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_promos')) {
            Schema::create('project_promos', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('lead_master_id')->constrained('lead_master')->cascadeOnDelete();
                $table->string('code')->nullable();
                $table->string('name');
                $table->string('name_normalized');
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->text('description')->nullable();
                $table->unsignedInteger('row_number')->default(0);
                $table->timestamp('removed_at')->nullable();
                $table->timestamps();

                $table->unique(['lead_master_id', 'name_normalized'], 'project_promos_project_name_unique');
            });
        }

        if (Schema::hasTable('project_spreadsheets')) {
            Schema::table('project_spreadsheets', function (Blueprint $table): void {
                if (! Schema::hasColumn('project_spreadsheets', 'promo_synced_at')) {
                    $table->timestamp('promo_synced_at')->nullable();
                }
                if (! Schema::hasColumn('project_spreadsheets', 'promo_sync_error')) {
                    $table->text('promo_sync_error')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('project_spreadsheets')) {
            Schema::table('project_spreadsheets', function (Blueprint $table): void {
                if (Schema::hasColumn('project_spreadsheets', 'promo_synced_at')) {
                    $table->dropColumn('promo_synced_at');
                }
                if (Schema::hasColumn('project_spreadsheets', 'promo_sync_error')) {
                    $table->dropColumn('promo_sync_error');
                }
            });
        }

        Schema::dropIfExists('project_promos');
    }
};
