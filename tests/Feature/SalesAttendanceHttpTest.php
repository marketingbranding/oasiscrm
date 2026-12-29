<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\SalesAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
        $service->shouldReceive('isVisibleToday')->zeroOrMoreTimes()->andReturnFalse();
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
        $routes = collect(app('router')->getRoutes()->getRoutesByName())
            ->filter(fn ($route, string $name): bool => str_starts_with($name, 'sales-attendance.'));

        $this->assertSame([
            'sales-attendance.check-in',
            'sales-attendance.check-out',
            'sales-attendance.index',
            'sales-attendance.photo',
        ], $routes->keys()->sort()->values()->all());
        $this->assertSame([], $routes->filter(fn ($route): bool => ! in_array('permission:sales_attendance.manage_own', $route->middleware(), true))->all());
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
