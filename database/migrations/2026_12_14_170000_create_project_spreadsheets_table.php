<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_spreadsheets')) {
            Schema::create('project_spreadsheets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('lead_master_id')->unique()->constrained('lead_master')->cascadeOnDelete();
                $table->string('spreadsheet_id')->nullable();
                $table->string('template_version')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_checked_at')->nullable();
                $table->string('last_status', 10)->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_spreadsheets');
    }
};
