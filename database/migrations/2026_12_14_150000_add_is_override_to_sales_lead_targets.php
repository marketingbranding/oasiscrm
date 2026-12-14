<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sales_lead_targets', 'is_override')) {
            Schema::table('sales_lead_targets', function (Blueprint $table): void {
                $table->boolean('is_override')->default(false)->after('target_leads');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales_lead_targets', 'is_override')) {
            Schema::table('sales_lead_targets', function (Blueprint $table): void {
                $table->dropColumn('is_override');
            });
        }
    }
};
