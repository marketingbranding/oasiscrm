<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\LocationPoint;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\SalesAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class SalesAttendanceHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_br_attendance_index_has_device_permissions_header_and_server_date(): void
    {
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        $service = Mockery::mock(SalesAttendanceService::class);
        $service->shouldReceive('isEligible')->zeroOrMoreTimes()->andReturnTrue();
        $service->shouldReceive('state')->once()->andReturn([
            'attendance' => null,
            'schedule' => ['is_free_day' => false, 'start_time' => '08:00', 'end_time' => '17:00'],
            'is_free_day' => false,
            'status_label' => null,
            'location_points' => [],
        ]);
        $this->app->instance(SalesAttendanceService::class, $service);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 08:00:00', 'Asia/Jakarta'));

        $this->actingAs($user)
            ->get(route('sales-attendance.index'))
            ->assertOk()
            ->assertHeader('Permissions-Policy', 'camera=(self), geolocation=(self)')
            ->assertSee('2026-12-29')
            ->assertSee('Absensi Sales OJT');
    }

    public function test_wp262_leave_dates_render_in_indonesian_on_owner_and_approval_pages(): void
    {
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        SalesAttendanceLeave::create([
            'user_id' => $user->id,
            'branch_id' => $user->branch_id,
            'type' => 'izin',
            'start_date' => '2026-12-31',
            'end_date' => '2026-12-31',
            'reason' => 'Keperluan keluarga',
            'status' => 'pending',
        ]);
        $admin = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'branch_id' => $user->branch_id,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($user)->get(route('sales-attendance.leaves.index'))
            ->assertOk()
            ->assertSeeText('31 Des 2026 – 31 Des 2026');
        $this->actingAs($admin)->get(route('sales-attendance-approvals.index'))
            ->assertOk()
            ->assertSeeText('31 Des 2026 – 31 Des 2026')
            ->assertDontSeeText('31 Dec 2026');
    }

    public function test_br_attendance_index_links_back_to_buku_saku(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);

        $this->actingAs($user)->get(route('sales-attendance.index'))
            ->assertOk()
            ->assertSeeText('Kembali ke Buku Saku')
            ->assertSee('href="'.e(route('sales-agendas.index')).'"', false);
    }

    public function test_br_attendance_preserves_late_arrival_after_on_time_checkout(): void
    {
        $this->travelTo('2026-12-29 17:30:00');
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        SalesAttendance::create([
            'user_id' => $user->id, 'attendance_date' => '2026-12-29',
            'check_in_at' => '2026-12-29 08:30:00', 'check_in_status' => 'terlambat',
            'check_out_at' => '2026-12-29 17:15:00', 'check_out_status' => 'tepat_waktu',
        ]);

        $this->actingAs($user)->get(route('sales-attendance.index'))
            ->assertSeeTextInOrder(['Masuk', '08:30', 'Terlambat', 'Pulang', '17:15', 'Tepat waktu', 'Jadwal']);
    }

    public function test_br08_br09_free_day_only_shows_additional_attendance_after_check_in(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        $this->actingAs($user)->get(route('sales-attendance.index'))
            ->assertSeeText('Belum ada absensi')->assertDontSeeText('Absen tambahan');

        SalesAttendance::create(['user_id' => $user->id, 'attendance_date' => '2026-12-27', 'check_in_at' => now()]);
        $this->get(route('sales-attendance.index'))->assertSeeText('Absen tambahan')->assertDontSeeText('Belum ada absensi');
    }

    public function test_br_attendance_jpeg_upload_is_stored_and_readable_as_private_webp(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        Storage::fake('agenda_evidence');
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        $point = LocationPoint::create(['name' => 'Kantor', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($user->branch_id);

        $this->actingAs($user)->postJson(route('sales-attendance.check-in'), [
            'photo' => UploadedFile::fake()->image('absensi-check_in.jpg', 640, 360),
            'latitude' => '0', 'longitude' => '0', 'accuracy' => '5',
        ])->assertOk();

        $attendance = SalesAttendance::where('user_id', $user->id)->sole();
        Storage::disk('agenda_evidence')->assertExists($attendance->check_in_photo_path);
        $this->get(route('sales-attendance.photo', [$attendance, 'check_in']))
            ->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_br_attendance_check_in_uses_validated_fields_and_redirects_to_index(): void
    {
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);
        $attendance = new SalesAttendance(['user_id' => $user->id, 'attendance_date' => '2026-12-29']);
        $service = Mockery::mock(SalesAttendanceService::class);
        $service->shouldReceive('isEligible')->once()->andReturnTrue();
        $service->shouldReceive('checkIn')->once()->withArgs(function (User $actual, array $input, UploadedFile $photo) use ($user): bool {
            return $actual->is($user)
                && $input === ['photo' => $input['photo'] ?? null, 'latitude' => '0', 'longitude' => '0', 'accuracy' => '10'];
        })->andReturn($attendance);
        $this->app->instance(SalesAttendanceService::class, $service);

        $this->actingAs($user)
            ->post(route('sales-attendance.check-in'), [
                'photo' => UploadedFile::fake()->image('camera.jpg'),
                'latitude' => '0',
                'longitude' => '0',
                'accuracy' => '10',
            ])
            ->assertRedirect(route('sales-attendance.index'));
    }

    public function test_br_attendance_routes_have_one_permission_contract_and_no_reporter_route(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutesByName());
        $attendanceRoutes = $routes->filter(fn ($route, string $name): bool => in_array($name, [
            'sales-attendance.check-in',
            'sales-attendance.check-out',
            'sales-attendance.index',
            'sales-attendance.photo',
        ], true));

        $this->assertSame([
            'sales-attendance.check-in',
            'sales-attendance.check-out',
            'sales-attendance.index',
            'sales-attendance.photo',
        ], $attendanceRoutes->keys()->sort()->values()->all());
        $this->assertSame([], $attendanceRoutes->filter(fn ($route): bool => ! in_array('permission:sales_attendance.manage_own', $route->middleware(), true))->all());
        $this->assertSame([
            'sales-attendance.leaves.cancel',
            'sales-attendance.leaves.index',
            'sales-attendance.leaves.photo',
            'sales-attendance.leaves.store',
        ], $routes->filter(fn ($route, string $name): bool => str_starts_with($name, 'sales-attendance.leaves.'))->keys()->sort()->values()->all());
    }

    private function salesUser(): User
    {
        $branch = Branch::create(['code' => fake()->unique()->bothify('BR###'), 'name' => fake()->company(), 'is_active' => true]);

        return User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'sales_category' => SalesCategory::Ojt->value,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'is_active' => true,
        ]);
    }

    private function enableRollout(int $branchId): void
    {
        AppSetting::create([
            'key' => 'sales_attendance_ojt',
            'value' => ['mode' => 'branches', 'branch_ids' => [$branchId]],
            'group' => 'feature_flags',
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
    }
}
