<?php

use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ROLE_SLUGS = ['branch_manager', 'supervisor', 'admin'];

    private const MODULES = ['bridge_fund', 'expenses'];

    private const CHANGELOG_TITLE = 'Akses Dana Talangan dan Pengeluaran untuk BM, SPV, dan Admin Cabang';

    private const PRE_WP_MAPPINGS = [
        'branch_manager' => [
            'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
            'bridge_fund.view_branch', 'bridge_fund.manage_branch', 'bridge_fund.export_branch', 'bridge_fund.sync_branch',
        ],
        'supervisor' => [
            'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
            'bridge_fund.view_assigned', 'bridge_fund.manage_assigned', 'bridge_fund.export_assigned', 'bridge_fund.sync_assigned',
            'expenses.view_assigned', 'expenses.manage_assigned', 'expenses.export_assigned',
        ],
        'admin' => [
            'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
            'bridge_fund.view_branch', 'bridge_fund.manage_branch', 'bridge_fund.export_branch', 'bridge_fund.sync_branch',
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('role_permission') || ! Schema::hasTable('activity_log')) {
            return;
        }

        $permissionIds = DB::table('permissions')->pluck('id', 'slug');
        $catalog = PermissionCatalog::rolePermissions();

        foreach (self::ROLE_SLUGS as $roleSlug) {
            $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
            if (! $roleId) {
                continue;
            }

            $current = DB::table('role_permission')
                ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->where('role_permission.role_id', $roleId)
                ->where(function ($query): void {
                    foreach (self::MODULES as $module) {
                        $query->orWhere('permissions.slug', $module)
                            ->orWhere('permissions.slug', 'like', $module.'.%');
                    }
                })
                ->pluck('permissions.slug')
                ->all();

            $target = collect($catalog[$roleSlug] ?? [])
                ->filter(fn (string $slug): bool => collect(self::MODULES)->contains(fn (string $module): bool => str_starts_with($slug, $module.'.')))
                ->values();
            $revoked = array_values(array_diff($current, $target->all()));

            DB::table('role_permission')
                ->where('role_id', $roleId)
                ->whereIn('permission_id', $permissionIds->only(array_merge(self::MODULES, $current, $target->all()))->values())
                ->delete();

            foreach ($target as $slug) {
                if (! isset($permissionIds[$slug])) {
                    continue;
                }

                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionIds[$slug],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($revoked !== []) {
                DB::table('activity_log')->insert([
                    'causer_id' => null,
                    'subject_type' => Role::class,
                    'subject_id' => $roleId,
                    'event' => 'wp245_permissions_revoked',
                    'description' => 'Permission Dana Talangan dan Pengeluaran dicabut saat penyesuaian akses WP-2.45.',
                    'properties' => json_encode(['role_slug' => $roleSlug, 'revoked_slugs' => $revoked], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'changed',
                    'description' => 'Branch Manager dan Supervisor kini hanya dapat melihat serta mengekspor Dana Talangan dan Pengeluaran sesuai scope. Admin Cabang dapat mencatat, mengubah, membatalkan, dan mengekspor Pengeluaran di cabangnya.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('role_permission')) {
            $permissionIds = DB::table('permissions')->pluck('id', 'slug');

            foreach (self::ROLE_SLUGS as $roleSlug) {
                $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
                if (! $roleId) {
                    continue;
                }

                $moduleIds = $permissionIds->filter(fn ($id, string $slug): bool => collect(self::MODULES)->contains(fn (string $module): bool => str_starts_with($slug, $module.'.')))->values();
                DB::table('role_permission')->where('role_id', $roleId)->whereIn('permission_id', $moduleIds)->delete();

                foreach (self::PRE_WP_MAPPINGS[$roleSlug] ?? [] as $slug) {
                    if (! isset($permissionIds[$slug])) {
                        continue;
                    }

                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => $roleId,
                        'permission_id' => $permissionIds[$slug],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
        }
    }
};
