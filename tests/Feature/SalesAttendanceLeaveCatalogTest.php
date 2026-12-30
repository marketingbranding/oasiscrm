<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\SalesAttendanceLeave;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesAttendanceLeaveCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const GRANTS = [
        'sales_attendance.request_leave' => ['sales'],
        'sales_attendance.approve_leave' => ['branch_manager', 'sales_coordinator', 'supervisor'],
    ];

    public function test_catalog_limits_request_and_approval_to_their_respective_roles(): void
    {
        $slugs = array_column(PermissionCatalog::permissions(), 'slug');
        foreach (self::GRANTS as $slug => $expected) {
            $this->assertContains($slug, $slugs);
            $actual = collect(PermissionCatalog::rolePermissions())
                ->filter(fn (array $permissions): bool => in_array($slug, $permissions, true))
                ->keys()->sort()->values()->all();
            $this->assertSame($expected, $actual, $slug);
        }
    }

    public function test_migration_installs_permissions_and_one_changelog_on_existing_roles_even_when_repeated(): void
    {
        $title = 'Pengajuan izin dan sakit Sales OJT';
        $existing = DB::table('permissions')->whereIn('slug', array_keys(self::GRANTS))->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $existing)->delete();
        DB::table('permissions')->whereIn('id', $existing)->delete();
        $changelog = DB::table('changelogs')->whereNull('version')->where('title', $title);
        $changelog->delete();

        $migration = require database_path('migrations/2026_12_30_140100_add_sales_attendance_leave_permissions_and_changelog.php');
        $migration->up();
        $migration->up();

        foreach (self::GRANTS as $slug => $expected) {
            $roles = DB::table('role_permission')
                ->join('roles', 'roles.id', '=', 'role_permission.role_id')
                ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->where('permissions.slug', $slug)->orderBy('roles.slug')->pluck('roles.slug')->all();
            $this->assertSame($expected, $roles, $slug);
        }
        $this->assertSame(1, $changelog->count());
        $migration->down();
        $this->assertFalse($changelog->exists());
        $this->assertSame([], DB::table('permissions')->whereIn('slug', array_keys(self::GRANTS))->pluck('slug')->all());
    }

    public function test_superadmin_can_change_calendar_backdate_and_workday_duration_limits(): void
    {
        $settings = app(AppSettingResolver::class);
        $this->assertSame(3, $settings->int('sales_attendance.leave_backdate_days'));
        $this->assertSame(14, $settings->int('sales_attendance.leave_max_days'));
        $admin = User::factory()->create([
            'role_id' => Role::where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
            'account_status' => 'active',
        ]);

        $page = $this->actingAs($admin)->get(route('admin.app-settings.index'));
        $page->assertSeeInOrder([
            'name="settings[sales_attendance__leave_backdate_days]"', 'type="number"', 'min="0"',
            'name="settings[sales_attendance__leave_max_days]"', 'type="number"', 'min="1"',
        ], false);
        $this->put(route('admin.app-settings.update'), ['settings' => [
            'sales_attendance__leave_backdate_days' => '0',
            'sales_attendance__leave_max_days' => '5',
        ]])->assertSessionHasNoErrors()->assertRedirect(route('admin.app-settings.index'));

        $this->assertSame(0, $settings->int('sales_attendance.leave_backdate_days'));
        $this->assertSame(5, $settings->int('sales_attendance.leave_max_days'));
        $this->put(route('admin.app-settings.update'), ['settings' => [
            'sales_attendance__leave_backdate_days' => '-1',
            'sales_attendance__leave_max_days' => '0',
        ]])->assertSessionHasErrors(['settings.sales_attendance__leave_backdate_days', 'settings.sales_attendance__leave_max_days']);
    }

    public function test_active_leave_covers_both_endpoints_and_excludes_rejected_and_cancelled_requests(): void
    {
        $branch = Branch::create(['code' => 'IZN', 'name' => 'Cabang Izin', 'is_active' => true]);
        $labels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];
        foreach ($labels as $status => $label) {
            $user = User::factory()->create(['branch_id' => $branch->id]);
            $leave = SalesAttendanceLeave::create([
                'user_id' => $user->id,
                'branch_id' => $branch->id,
                'type' => 'izin',
                'start_date' => '2026-12-28',
                'end_date' => '2026-12-30',
                'reason' => 'Urusan keluarga',
                'status' => $status,
            ])->refresh();

            $this->assertSame($label, $leave->statusLabel());
            $this->assertSame([], array_intersect(['reason', 'photo_path', 'rejection_reason'], array_keys($leave->toArray())));
            $this->assertTrue($leave->user->is($user));
            $this->assertTrue($leave->branch->is($branch));
            $this->assertSame('2026-12-28', $leave->start_date->toDateString());
            $this->assertSame('2026-12-30', $leave->end_date->toDateString());
        }

        foreach (['2026-12-28', '2026-12-29', '2026-12-30'] as $date) {
            $this->assertSame(['approved', 'pending'], SalesAttendanceLeave::active()->covering($date)->orderBy('status')->pluck('status')->all());
        }
        $this->assertFalse(SalesAttendanceLeave::covering('2026-12-27')->exists());
        $this->assertFalse(SalesAttendanceLeave::covering('2026-12-31')->exists());
    }
}
