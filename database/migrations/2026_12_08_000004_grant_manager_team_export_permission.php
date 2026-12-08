<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ROLES = ['manager', 'branch_manager'];

    private const PERMISSION = 'sales_pocketbook.export_team';

    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');

        if (! $permissionId) {
            return;
        }

        foreach (self::ROLES as $roleSlug) {
            $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');

            if ($roleId) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');

        if (! $permissionId) {
            return;
        }

        DB::table('role_permission')
            ->whereIn('role_id', DB::table('roles')->whereIn('slug', self::ROLES)->pluck('id'))
            ->where('permission_id', $permissionId)
            ->delete();
    }
};
