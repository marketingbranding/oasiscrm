<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\NavigationService;
use App\Services\SalesDailyReminderService;
use App\Services\SalesPocketbookOnboardingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesPocketbookAttendanceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_br_attendance_workday_reminder_tracks_check_in_then_check_out_and_hides_when_complete(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        $user = $this->ojtSales();
        $service = app(SalesDailyReminderService::class);

        $state = $service->state($user);
        $this->assertTrue($state['attendanceVisible']);
        $this->assertTrue($state['attendanceNeedsAction']);
        $this->assertSame('Absen masuk', $state['attendanceAction']);
        $this->assertContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);

        SalesAttendance::create([
            'user_id' => $user->id,
            'attendance_date' => '2026-12-28',
            'check_in_at' => '2026-12-28 08:00:00',
        ]);
        $state = $service->state($user);
        $this->assertSame('Absen pulang', $state['attendanceAction']);
        $this->assertTrue($state['attendanceNeedsAction']);

        SalesAttendance::query()->where('user_id', $user->id)->update(['check_out_at' => '2026-12-28 17:00:00']);
        $state = $service->state($user);
        $this->assertFalse($state['attendanceNeedsAction']);
        $this->assertNotContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);
    }

    public function test_br_attendance_dismissal_is_separate_and_date_scoped(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        $user = $this->ojtSales();

        $this->actingAs($user)->postJson(route('sales-reminders.dismiss'), [
            'reminder_key' => SalesDailyReminderService::ATTENDANCE_KEY,
        ])->assertOk();

        $state = app(SalesDailyReminderService::class)->state($user);
        $this->assertFalse($state['attendanceNeedsAction']);
        $this->assertContains(SalesDailyReminderService::KEY, $state['reminderKeys']);
        $this->assertNotContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 08:00:00', config('app.timezone')));
        $nextDay = app(SalesDailyReminderService::class)->state($user);
        $this->assertTrue($nextDay['attendanceNeedsAction']);
    }

    public function test_br_attendance_ineligible_user_does_not_receive_link_in_buku_saku_html(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        $user = $this->ojtSales();
        $user->update(['sales_category' => SalesCategory::Inhouse->value]);
        app(SalesPocketbookOnboardingService::class)->skip($user);

        $this->actingAs($user)->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertDontSee('Absensi Sales OJT')
            ->assertDontSee('sales-attendance.index', false);
    }

    public function test_br_attendance_non_ojt_flag_off_weekend_and_holiday_hide_reminder_and_menu(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        $user = $this->ojtSales();
        $navigation = app(NavigationService::class)->forUser($user);
        $this->assertContains('Absensi Sales OJT', collect($navigation)->flatMap(fn (array $group) => $group['children'])->pluck('label')->all());

        $user->update(['sales_category' => SalesCategory::Inhouse->value]);
        $this->assertFalse(app(SalesDailyReminderService::class)->state($user)['attendanceVisible']);
        $this->assertNotContains('Absensi Sales OJT', $this->navigationLabels($user));

        $user->update(['sales_category' => SalesCategory::Ojt->value]);
        AppSetting::query()->where('key', 'sales_attendance_ojt')->update(['value' => ['mode' => 'off', 'branch_ids' => []]]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
        $this->assertFalse(app(SalesDailyReminderService::class)->state($user)['attendanceVisible']);
        $this->assertNotContains('Absensi Sales OJT', $this->navigationLabels($user));

        AppSetting::query()->where('key', 'sales_attendance_ojt')->update(['value' => ['mode' => 'all', 'branch_ids' => []]]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-27 08:00:00', config('app.timezone')));
        $this->assertFalse(app(SalesDailyReminderService::class)->state($user)['attendanceVisible']);
        $this->assertContains('Absensi Sales OJT', $this->navigationLabels($user));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur uji absensi']);
        $this->assertFalse(app(SalesDailyReminderService::class)->state($user)['attendanceVisible']);
        $this->assertContains('Absensi Sales OJT', $this->navigationLabels($user));
    }

    /** @return list<string> */
    private function navigationLabels(User $user): array
    {
        return collect(app(NavigationService::class)->forUser($user))
            ->flatMap(fn (array $group): array => $group['children'])
            ->pluck('label')
            ->all();
    }

    private function ojtSales(): User
    {
        $branch = Branch::create(['code' => fake()->unique()->bothify('BR###'), 'name' => 'Cabang OJT', 'is_active' => true]);
        $user = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'sales_category' => SalesCategory::Ojt->value,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'is_active' => true,
        ]);
        AppSetting::create([
            'key' => 'sales_attendance_ojt',
            'value' => ['mode' => 'branches', 'branch_ids' => [$branch->id]],
            'group' => 'feature_flags',
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');

        return $user;
    }
}
