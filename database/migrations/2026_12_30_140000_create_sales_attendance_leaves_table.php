<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_attendance_leaves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->text('reason');
            $table->string('photo_path', 2048)->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'end_date']);
            $table->index(['branch_id', 'status', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_attendance_leaves');
    }
};
