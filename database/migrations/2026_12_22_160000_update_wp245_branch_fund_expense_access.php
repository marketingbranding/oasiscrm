<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ROLE_SLUGS = ['branch_manager', 'supervisor', 'admin'];

    private const MODULES = ['bridge_fund', 'expenses'];

    private const TARGET_MAPPINGS = [
        'branch_manager' => [
            'bridge_fund.view', 'bridge_fund.export', 'bridge_fund.view_branch', 'bridge_fund.export_branch',
            'expenses.view', 'expenses.export', 'expenses.view_branch', 'expenses.export_branch',
        ],
        'supervisor' => [
            'bridge_fund.view', 'bridge_fund.export', 'bridge_fund.view_assigned', 'bridge_fund.export_assigned',
            'expenses.view', 'expenses.export', 'expenses.view_assigned', 'expenses.export_assigned',
        ],
        'admin' => [
            'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
            'bridge_fund.view_branch', 'bridge_fund.manage_branch', 'bridge_fund.export_branch', 'bridge_fund.sync_branch',
            'expenses.view', 'expenses.create', 'expenses.update', 'expenses.cancel', 'expenses.export',
            'expenses.view_branch', 'expenses.manage_branch', 'expenses.export_branch',
        ],
    ];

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

    private const REVOKE_MAPPINGS = [
        'branch_manager' => [
            'bridge_fund.manage', 'bridge_fund.manage_assigned', 'bridge_fund.manage_project', 'bridge_fund.manage_branch', 'bridge_fund.manage_all',
            'bridge_fund.sync_assigned', 'bridge_fund.sync_project', 'bridge_fund.sync_branch', 'bridge_fund.sync_all',
            'bridge_fund.view_assigned', 'bridge_fund.view_project', 'bridge_fund.view_all',
            'bridge_fund.export_assigned', 'bridge_fund.export_project', 'bridge_fund.export_all',
            'bridge_fund.configure', 'bridge_fund.delete_permanently',
            'expenses.create', 'expenses.update', 'expenses.cancel', 'expenses.manage', 'expenses.manage_assigned', 'expenses.manage_project', 'expenses.manage_branch', 'expenses.manage_all',
            'expenses.view_assigned', 'expenses.view_project', 'expenses.view_all',
            'expenses.export_assigned', 'expenses.export_project', 'expenses.export_all',
            'expenses.manage_categories', 'expenses.configure', 'expenses.delete_permanently',
        ],
        'supervisor' => [
            'bridge_fund.manage', 'bridge_fund.manage_assigned', 'bridge_fund.manage_project', 'bridge_fund.manage_branch', 'bridge_fund.manage_all',
            'bridge_fund.sync_assigned', 'bridge_fund.sync_project', 'bridge_fund.sync_branch', 'bridge_fund.sync_all',
            'bridge_fund.view_project', 'bridge_fund.view_branch', 'bridge_fund.view_all',
            'bridge_fund.export_project', 'bridge_fund.export_branch', 'bridge_fund.export_all',
            'bridge_fund.configure', 'bridge_fund.delete_permanently',
            'expenses.create', 'expenses.update', 'expenses.cancel', 'expenses.manage', 'expenses.manage_assigned', 'expenses.manage_project', 'expenses.manage_branch', 'expenses.manage_all',
            'expenses.view_project', 'expenses.view_branch', 'expenses.view_all',
            'expenses.export_project', 'expenses.export_branch', 'expenses.export_all',
            'expenses.manage_categories', 'expenses.configure', 'expenses.delete_permanently',
        ],
        'admin' => [],
    ];

    private const CHANGELOG_TITLE = 'Akses Dana Talangan dan Pengeluaran untuk BM, SPV, dan Admin Cabang';

    private const REVOCATION_EVENT = 'wp245_permissions_revoked';

    public function up(): void
    {
        if (! Schema::hasTable('role_permission') || ! Schema::hasTable('activity_log')) {
            return;
        }

        $permissionIds = DB::table('permissions')->pluck('id', 'slug');

        foreach (self::ROLE_SLUGS as $roleSlug) {
            $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
            if (! $roleId) {
                continue;
            }

            $current = $this->financeSlugs($roleId);
            $target = self::TARGET_MAPPINGS[$roleSlug] ?? [];
            $revoked = array_values(array_intersect($current, self::REVOKE_MAPPINGS[$roleSlug] ?? []));

            if ($revoked !== []) {
                DB::table('role_permission')
                    ->where('role_id', $roleId)
                    ->whereIn('permission_id', $permissionIds->only($revoked)->values())
                    ->delete();

                $alreadyAudited = DB::table('activity_log')
                    ->where('event', self::REVOCATION_EVENT)
                    ->where('subject_type', Role::class)
                    ->where('subject_id', $roleId)
                    ->exists();
                if (! $alreadyAudited) {
                    DB::table('activity_log')->insert([
                        'causer_id' => null,
                        'subject_type' => Role::class,
                        'subject_id' => $roleId,
                        'event' => self::REVOCATION_EVENT,
                        'description' => 'Permission Dana Talangan dan Pengeluaran dicabut saat penyesuaian akses WP-2.45.',
                        'properties' => json_encode(['role_slug' => $roleSlug, 'revoked_slugs' => $revoked], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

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

    /**
     * Rollback restores the documented pre-WP mappings and is intended for use
     * immediately after up(). Permission changes granted later are not tracked.
     */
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

    /** @return list<string> */
    private function financeSlugs(int $roleId): array
    {
        return DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('role_permission.role_id', $roleId)
            ->where(function ($query): void {
                foreach (self::MODULES as $module) {
                    $query->orWhere('permissions.slug', 'like', $module.'.%');
                }
            })
            ->pluck('permissions.slug')
            ->all();
    }
};
