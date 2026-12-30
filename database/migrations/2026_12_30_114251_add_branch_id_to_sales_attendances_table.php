<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sales_attendances', 'branch_id')) {
            Schema::table('sales_attendances', function (Blueprint $table): void {
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            });
        }

        DB::table('sales_attendances')->select('id')->whereNull('branch_id')
            ->chunkById(500, function (Collection $rows): void {
                DB::table('sales_attendances')->whereIn('id', $rows->pluck('id'))->whereNull('branch_id')
                    ->update(['branch_id' => DB::table('users')->select('branch_id')->whereColumn('users.id', 'sales_attendances.user_id')]);
            });
    }

    public function down(): void
    {
        Schema::table('sales_attendances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
