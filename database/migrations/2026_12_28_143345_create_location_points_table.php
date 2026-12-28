<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Pengaturan Titik Lokasi Absen';

    public function up(): void
    {
        Schema::create('location_points', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedSmallInteger('radius_meter')->default(150);
            $table->boolean('is_active')->default(true)->index();
            $table->string('maps_url', 2048)->nullable();
            $table->timestamps();
        });

        Schema::create('branch_location_point', function (Blueprint $table): void {
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('location_point_id')->constrained('location_points')->restrictOnDelete();
            $table->primary(['branch_id', 'location_point_id']);
        });

        Schema::create('lead_master_location_point', function (Blueprint $table): void {
            $table->foreignId('lead_master_id')->constrained('lead_master')->restrictOnDelete();
            $table->foreignId('location_point_id')->constrained('location_points')->restrictOnDelete();
            $table->primary(['lead_master_id', 'location_point_id']);
        });

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'added',
                'description' => 'Superadmin dapat mengelola titik lokasi absen, mengaitkannya secara terpisah dengan kantor cabang dan proyek, serta menonaktifkannya tanpa menghapus data.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
        Schema::dropIfExists('lead_master_location_point');
        Schema::dropIfExists('branch_location_point');
        Schema::dropIfExists('location_points');
    }
};
