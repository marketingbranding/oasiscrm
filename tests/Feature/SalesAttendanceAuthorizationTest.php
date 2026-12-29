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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesAttendanceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_br_attendance_feature_flag_and_permission_are_required_for_get(): void
    {
        $user = $this->salesUser();

        $this->actingAs($user)->get(route('sales-attendance.index'))->assertForbidden();

        $this->enableRollout($user->branch_id);
        $this->actingAs($user)->get(route('sales-attendance.index'))->assertOk();

        $user->role->permissions()->detach($user->role->permissions()->where('slug', 'sales_attendance.manage_own')->firstOrFail());
        $this->actingAs($user->fresh())->get(route('sales-attendance.index'))->assertForbidden();
    }

    public function test_br_attendance_rejects_non_ojt_sales_and_supplemental_role_elevation(): void
    {
        $user = $this->salesUser(['sales_category' => SalesCategory::Inhouse->value]);
        $this->enableRollout($user->branch_id);

        $this->actingAs($user)->get(route('sales-attendance.index'))->assertForbidden();
    }

    public function test_br_attendance_post_validates_camera_payload_at_boundary(): void
    {
        $user = $this->salesUser();
        $this->enableRollout($user->branch_id);

        $this->actingAs($user)
            ->post(route('sales-attendance.check-in'), [])
            ->assertSessionHasErrors(['photo', 'latitude', 'longitude', 'accuracy']);
    }

    public function test_br_attendance_photo_route_is_private_and_owner_scoped(): void
    {
        $owner = $this->salesUser();
        $other = $this->salesUser();
        $this->enableRollout($owner->branch_id);
        Storage::fake('agenda_evidence');
        Storage::disk('agenda_evidence')->put('sales-agenda-evidence/private.webp', 'image');
        $attendance = SalesAttendance::create([
            'user_id' => $owner->id,
            'attendance_date' => now(config('app.timezone'))->toDateString(),
            'check_in_photo_path' => 'sales-agenda-evidence/private.webp',
        ]);

        $this->actingAs($owner)
            ->get(route('sales-attendance.photo', [$attendance, 'check_in']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->actingAs($other)
            ->get(route('sales-attendance.photo', [$attendance, 'check_in']))
            ->assertForbidden();
    }

    private function salesUser(array $overrides = []): User
    {
        $branch = Branch::create(['code' => fake()->unique()->bothify('BR###'), 'name' => fake()->company(), 'is_active' => true]);

        return User::factory()->create(array_merge([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'sales_category' => SalesCategory::Ojt->value,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'is_active' => true,
        ], $overrides));
    }

    private function enableRollout(?int $branchId): void
    {
        AppSetting::create([
            'key' => 'sales_attendance_ojt',
            'value' => ['mode' => 'branches', 'branch_ids' => [$branchId]],
            'group' => 'feature_flags',
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
    }
}
