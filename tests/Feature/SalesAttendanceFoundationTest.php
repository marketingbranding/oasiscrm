<?php

namespace Tests\Feature;

use App\Enums\SalesAttendanceStatus;
use App\Models\Permission;
use App\Models\Role;
use App\Support\AppSettingCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesAttendanceFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_br_attendance_statuses_have_stable_values_and_indonesian_labels(): void
    {
        $this->assertSame('tepat_waktu', SalesAttendanceStatus::OnTime->value);
        $this->assertSame('terlambat', SalesAttendanceStatus::Late->value);
        $this->assertSame('pulang_cepat', SalesAttendanceStatus::EarlyLeave->value);
        $this->assertSame('Tepat waktu', SalesAttendanceStatus::OnTime->label());
        $this->assertSame('Terlambat', SalesAttendanceStatus::Late->label());
        $this->assertSame('Pulang cepat', SalesAttendanceStatus::EarlyLeave->label());
    }

    public function test_br_attendance_schema_stores_one_wib_day_with_separate_check_in_and_check_out_snapshots(): void
    {
        $this->assertTrue(Schema::hasTable('sales_attendances'));
        $this->assertTrue(Schema::hasColumns('sales_attendances', [
            'user_id',
            'attendance_date',
            'check_in_at',
            'check_in_latitude',
            'check_in_longitude',
            'check_in_accuracy_meter',
            'check_in_distance_meter',
            'check_in_status',
            'check_in_photo_path',
            'check_in_location_name',
            'check_in_radius_meter',
            'check_out_at',
            'check_out_latitude',
            'check_out_longitude',
            'check_out_accuracy_meter',
            'check_out_distance_meter',
            'check_out_status',
            'check_out_photo_path',
            'check_out_location_name',
            'check_out_radius_meter',
        ]));

        $indexes = collect(Schema::getIndexes('sales_attendances'));

        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique']
            && $index['columns'] === ['user_id', 'attendance_date']));
    }

    public function test_br_attendance_rollout_and_permission_are_registered_without_broadening_sales_access(): void
    {
        $flag = AppSettingCatalog::definition('sales_attendance_ojt');

        $this->assertSame('scoped_feature_flag', $flag['type']);
        $this->assertTrue($flag['feature_flag']);
        $this->assertSame('off', $flag['default']['mode']);
        $this->assertSame('sales_attendance.manage_own', collect(PermissionCatalog::permissions())->firstWhere('slug', 'sales_attendance.manage_own')['slug']);
        $this->assertContains('sales_attendance.manage_own', PermissionCatalog::rolePermissions()['sales']);

        $middleware = file_get_contents(app_path('Http/Middleware/RestrictSalesModuleAccess.php'));

        $this->assertStringContainsString("'sales-attendance.*'", $middleware);
        $this->assertStringNotContainsString("'sales-admin.*'", $middleware);
    }

    public function test_br_attendance_permission_and_changelog_migration_is_idempotent(): void
    {
        $title = 'Absensi masuk dan pulang Sales OJT melalui kamera dan GPS';
        $permission = Permission::query()->where('slug', 'sales_attendance.manage_own')->firstOrFail();
        $salesRole = Role::query()->where('slug', 'sales')->firstOrFail();

        DB::table('role_permission')
            ->where('permission_id', $permission->id)
            ->where('role_id', $salesRole->id)
            ->delete();
        DB::table('changelogs')->where('title', $title)->delete();

        $migration = require database_path('migrations/2026_12_29_091000_add_sales_attendance_permission_and_changelog.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('role_permission')
            ->where('permission_id', $permission->id)
            ->where('role_id', $salesRole->id)
            ->count());
        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertSame(0, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
    }
}
