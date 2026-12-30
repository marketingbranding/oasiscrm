<?php

use App\Enums\SalesAttendanceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('attendance_date');
            $table->timestamp('check_in_at')->nullable();
            $table->decimal('check_in_latitude', 10, 7)->nullable();
            $table->decimal('check_in_longitude', 10, 7)->nullable();
            $table->decimal('check_in_accuracy_meter', 10, 2)->nullable();
            $table->decimal('check_in_distance_meter', 10, 2)->nullable();
            $table->enum('check_in_status', array_map(fn (SalesAttendanceStatus $status): string => $status->value, SalesAttendanceStatus::cases()))->nullable();
            $table->string('check_in_photo_path', 2048)->nullable();
            $table->string('check_in_location_name', 160)->nullable();
            $table->unsignedSmallInteger('check_in_radius_meter')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->decimal('check_out_latitude', 10, 7)->nullable();
            $table->decimal('check_out_longitude', 10, 7)->nullable();
            $table->decimal('check_out_accuracy_meter', 10, 2)->nullable();
            $table->decimal('check_out_distance_meter', 10, 2)->nullable();
            $table->enum('check_out_status', array_map(fn (SalesAttendanceStatus $status): string => $status->value, SalesAttendanceStatus::cases()))->nullable();
            $table->string('check_out_photo_path', 2048)->nullable();
            $table->string('check_out_location_name', 160)->nullable();
            $table->unsignedSmallInteger('check_out_radius_meter')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'attendance_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_attendances');
    }
};
