<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Kirim lead OASIS ke tab Lead file proyek';

    public function up(): void
    {
        if (Schema::hasTable('project_spreadsheets')) {
            Schema::table('project_spreadsheets', function (Blueprint $table): void {
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_enabled')) {
                    $table->boolean('lead_push_enabled')->default(false);
                }
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_last_at')) {
                    $table->timestamp('lead_push_last_at')->nullable();
                }
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_appended_count')) {
                    $table->unsignedInteger('lead_push_appended_count')->default(0);
                }
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_updated_count')) {
                    $table->unsignedInteger('lead_push_updated_count')->default(0);
                }
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_skipped_count')) {
                    $table->unsignedInteger('lead_push_skipped_count')->default(0);
                }
                if (! Schema::hasColumn('project_spreadsheets', 'lead_push_last_error')) {
                    $table->text('lead_push_last_error')->nullable();
                }
            });
        }

        if (! Schema::hasTable('project_lead_pushes')) {
            Schema::create('project_lead_pushes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('project_spreadsheet_id')->constrained()->cascadeOnDelete();
                $table->foreignId('sales_lead_id')->constrained()->cascadeOnDelete();
                $table->string('sync_id', 36);
                $table->string('pushed_hash', 64);
                $table->timestamp('pushed_at');
                $table->unsignedInteger('sheet_row_number')->nullable();
                $table->timestamps();
                $table->unique(['project_spreadsheet_id', 'sales_lead_id'], 'project_lead_pushes_unique');
            });
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'added',
                    'description' => 'Lead OASIS kini dapat dikirim satu arah ke tab Lead pada file spreadsheet proyek masing-masing, terjadwal tiap 30 menit untuk lead yang berubah. Pengiriman per proyek dan saklar global defaultnya mati. Lead terhapus ditulis sebagai tombstone tanpa menghapus baris.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_lead_pushes');

        if (Schema::hasTable('project_spreadsheets')) {
            Schema::table('project_spreadsheets', function (Blueprint $table): void {
                $columns = [
                    'lead_push_enabled', 'lead_push_last_at', 'lead_push_appended_count',
                    'lead_push_updated_count', 'lead_push_skipped_count', 'lead_push_last_error',
                ];
                foreach ($columns as $column) {
                    if (Schema::hasColumn('project_spreadsheets', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
    }
};
