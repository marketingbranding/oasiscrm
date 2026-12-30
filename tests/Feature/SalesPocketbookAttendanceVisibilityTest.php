<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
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
        $this->travelTo('2026-12-28 16:59:59');
        $this->assertFalse($service->state($user)['attendanceNeedsAction']);

        $this->travelTo('2026-12-28 17:00:00');
        $state = $service->state($user);
        $this->assertSame('Absen pulang', $state['attendanceAction']);
        $this->assertTrue($state['attendanceNeedsAction']);

        SalesAttendance::query()->where('user_id', $user->id)->update(['check_out_at' => '2026-12-28 17:00:00']);
        $state = $service->state($user);
        $this->assertFalse($state['attendanceNeedsAction']);
        $this->assertNotContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);
    }

    public function test_wp262_active_leave_suppresses_only_check_in_even_after_transfer_and_origin_flag_off(): void
    {
        $this->travelTo('2026-12-28 17:00:00');
        $user = $this->ojtSales();
        $leave = SalesAttendanceLeave::create([
            'user_id' => $user->id,
            'branch_id' => $user->branch_id,
            'type' => 'sakit',
            'status' => 'pending',
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-28',
            'reason' => 'Istirahat',
            'photo_path' => 'bukti.jpg',
        ]);
        $service = app(SalesDailyReminderService::class);
        $this->assertSame([SalesDailyReminderService::KEY], $service->state($user)['reminderKeys']);

        $destination = Branch::create(['code' => 'BRNEW', 'name' => 'Cabang Baru', 'is_active' => true]);
        $user->update(['branch_id' => $destination->id]);
        AppSetting::where('key', 'sales_attendance_ojt')->update(['value' => ['mode' => 'branches', 'branch_ids' => [$destination->id]]]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
        $this->assertSame([SalesDailyReminderService::KEY], $service->state($user)['reminderKeys']);
        $leave->update(['status' => 'approved']);
        $this->assertFalse($service->state($user)['attendanceNeedsAction']);

        SalesAttendance::create([
            'user_id' => $user->id,
            'branch_id' => $destination->id,
            'attendance_date' => '2026-12-28',
            'check_in_at' => '2026-12-28 08:00:00',
        ]);
        $state = $service->state($user);
        $this->assertSame('Absen pulang', $state['attendanceAction']);
        $this->assertContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);
        $this->travelTo('2026-12-29 08:00:00');
        $this->assertTrue($service->state($user)['attendanceNeedsAction']);
    }

    public function test_wp262_reminder_uses_snapshot_branch_calendar_after_transfer(): void
    {
        $this->travelTo('2026-12-28 08:00:00');
        $user = $this->ojtSales();
        $origin = $user->branch_id;
        Holiday::create(['date' => '2026-12-28', 'name' => 'Libur cabang asal', 'branch_id' => $origin]);
        SalesAttendanceLeave::create([
            'user_id' => $user->id,
            'branch_id' => $origin,
            'type' => 'izin',
            'status' => 'approved',
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-28',
            'reason' => 'Keperluan keluarga',
        ]);

        $destination = Branch::create(['code' => 'BRNEW', 'name' => 'Cabang Tujuan', 'is_active' => true]);
        $user->update(['branch_id' => $destination->id]);
        AppSetting::where('key', 'sales_attendance_ojt')->update([
            'value' => ['mode' => 'branches', 'branch_ids' => [$destination->id]],
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');

        $state = app(SalesDailyReminderService::class)->state($user->fresh());
        $this->assertTrue($state['attendanceVisible']);
        $this->assertTrue($state['attendanceNeedsAction']);
        $this->assertContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);
    }

    public function test_wp262_rejected_and_cancelled_leave_do_not_hide_check_in_reminder(): void
    {
        $this->travelTo('2026-12-28 08:00:00');
        $user = $this->ojtSales();
        foreach (['rejected', 'cancelled'] as $status) {
            SalesAttendanceLeave::create([
                'user_id' => $user->id,
                'branch_id' => $user->branch_id,
                'type' => 'izin',
                'status' => $status,
                'start_date' => '2026-12-28',
                'end_date' => '2026-12-28',
                'reason' => 'Keperluan keluarga',
            ]);
        }

        $state = app(SalesDailyReminderService::class)->state($user);
        $this->assertSame('Absen masuk', $state['attendanceAction']);
        $this->assertContains(SalesDailyReminderService::ATTENDANCE_KEY, $state['reminderKeys']);
    }

    public function test_br01_br02_checkout_reminder_follows_configured_end_time_but_missing_check_in_stays_visible(): void
    {
        $user = $this->ojtSales();
        $service = app(SalesDailyReminderService::class);
        foreach (['2026-12-28' => 'weekday', '2027-01-08' => 'friday'] as $date => $type) {
            $key = "sales_agenda.{$type}_end_time";
            AppSetting::updateOrCreate(['key' => $key], ['value' => '18:15', 'group' => 'sales_agenda']);
            app(AppSettingResolver::class)->forget($key);
            $this->travelTo("{$date} 23:59:00");
            $state = $service->state($user);
            $this->assertTrue($state['attendanceNeedsAction']);
            $this->assertSame('Absen masuk', $state['attendanceAction']);

            SalesAttendance::create(['user_id' => $user->id, 'attendance_date' => $date, 'check_in_at' => "{$date} 08:00:00"]);
            $this->travelTo("{$date} 18:14:59");
            $this->assertNotContains(SalesDailyReminderService::ATTENDANCE_KEY, $service->state($user)['reminderKeys']);
            $this->travelTo("{$date} 18:15:00");
            $this->assertContains(SalesDailyReminderService::ATTENDANCE_KEY, $service->state($user)['reminderKeys']);
        }
    }

    public function test_br_attendance_dismissing_lead_and_agenda_keeps_only_attendance_visible(): void
    {
        $this->travelTo('2026-12-28 08:00:00');
        $user = $this->ojtSales();
        app(SalesPocketbookOnboardingService::class)->skip($user);
        $this->actingAs($user)->postJson(route('sales-reminders.dismiss'), [
            'reminder_key' => SalesDailyReminderService::KEY,
        ])->assertOk();

        $state = app(SalesDailyReminderService::class)->state($user);
        $this->assertTrue($state['shouldShow']);
        $this->assertSame([SalesDailyReminderService::ATTENDANCE_KEY], $state['reminderKeys']);
        $this->get(route('sales-pocketbook.index'))->assertSeeText('Absensi belum lengkap')->assertDontSee('data-agenda-input-url');

        $this->travelTo('2026-12-29 08:00:00');
        $this->assertContains(SalesDailyReminderService::KEY, app(SalesDailyReminderService::class)->state($user)['reminderKeys']);
    }

    public function test_br_attendance_dismissal_is_separate_and_date_scoped(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 08:00:00', config('app.timezone')));
        $user = $this->ojtSales();

        $this->actingAs($user)->postJson(route('sales-reminders.dismiss'), [
            'reminder_key' => SalesDailyReminderService::ATTENDANCE_KEY,
        ])->assertOk();

        $state = app(SalesDailyReminderService::class)->state($user);
        $this->assertTrue($state['shouldShow']);
        $this->assertFalse($state['attendanceNeedsAction']);
        $this->assertContains(SalesDailyReminderService::KEY, $state['reminderKeys']);
        $this->get(route('sales-pocketbook.index'))->assertSee('data-agenda-input-url')->assertDontSeeText('Absensi belum lengkap');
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

    public function test_br_attendance_card_on_buku_saku_shows_schedule_and_check_in_on_every_tab(): void
    {
        $this->travelTo('2026-12-28 07:30:00');
        $user = $this->ojtSales();
        app(SalesPocketbookOnboardingService::class)->skip($user);

        foreach ([[], ['tab' => 'leads']] as $query) {
            $this->actingAs($user)->get(route('sales-agendas.index', $query))
                ->assertOk()
                ->assertSeeText('Absensi hari ini')
                ->assertSeeText('08:00')
                ->assertSeeText('Absen masuk')
                ->assertSee('href="'.e(route('sales-attendance.index')).'"', false);
        }

        $this->actingAs($user)->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSeeText('Absensi hari ini');
        $this->actingAs($user)->get(route('sales-agendas.index', ['work_date' => '2026-12-27']))
            ->assertOk()
            ->assertSeeText('Jadwal masuk 08:00');
    }

    public function test_br_attendance_card_tracks_check_in_checkout_and_free_day(): void
    {
        $this->travelTo('2026-12-28 08:05:00');
        $user = $this->ojtSales();
        app(SalesPocketbookOnboardingService::class)->skip($user);
        SalesAttendance::create([
            'user_id' => $user->id,
            'attendance_date' => '2026-12-28',
            'check_in_at' => '2026-12-28 08:05:00',
            'check_in_status' => 'terlambat',
        ]);

        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Absensi hari ini')
            ->assertSeeText('08:05')
            ->assertSeeText('Terlambat')
            ->assertSeeText('Absen pulang');

        SalesAttendance::query()->where('user_id', $user->id)->update([
            'check_out_at' => '2026-12-28 17:00:00',
            'check_out_status' => 'tepat_waktu',
        ]);
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Absensi hari ini')
            ->assertSeeText('08:05')
            ->assertSeeText('17:00')
            ->assertSeeText('Tepat waktu')
            ->assertDontSeeText('Absen pulang')
            ->assertDontSeeText('Absen masuk');

        Holiday::create(['date' => '2026-12-29', 'name' => 'Libur kartu absensi']);
        $this->travelTo('2026-12-29 09:00:00');
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Absensi hari ini')
            ->assertSeeText('Absen tambahan')
            ->assertSeeText('Absen masuk');

        SalesAttendance::create([
            'user_id' => $user->id,
            'attendance_date' => '2026-12-29',
            'check_in_at' => '2026-12-29 09:00:00',
        ]);
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Absen tambahan')
            ->assertSeeText('09:00')
            ->assertSeeText('Absen pulang');

        $this->travelTo('2027-01-08 07:00:00');
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Jadwal masuk 07:30')
            ->assertSeeText('Absen masuk');
    }

    public function test_br_attendance_card_stays_after_reminder_dismissed_and_hides_when_ineligible(): void
    {
        $this->travelTo('2026-12-28 07:30:00');
        $user = $this->ojtSales();
        app(SalesPocketbookOnboardingService::class)->skip($user);
        $this->actingAs($user)->postJson(route('sales-reminders.dismiss'), [
            'reminder_key' => SalesDailyReminderService::ATTENDANCE_KEY,
        ])->assertOk();
        $this->postJson(route('sales-reminders.dismiss'), [
            'reminder_key' => SalesDailyReminderService::KEY,
        ])->assertOk();

        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertSeeText('Absensi hari ini')
            ->assertSeeText('Absen masuk')
            ->assertDontSeeText('Absensi belum lengkap');

        $user->update(['sales_category' => SalesCategory::Inhouse->value]);
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertDontSeeText('Absensi hari ini');

        $user->update(['sales_category' => SalesCategory::Ojt->value]);
        AppSetting::query()->where('key', 'sales_attendance_ojt')->update(['value' => ['mode' => 'branches', 'branch_ids' => [999999]]]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
        $this->actingAs($user)->get(route('sales-agendas.index'))
            ->assertOk()
            ->assertDontSeeText('Absensi hari ini');
    }

    public function test_legacy_account_sees_attendance_unless_password_change_is_required(): void
    {
        $user = $this->ojtSales();
        $user->update(['password_changed_at' => null, 'must_change_password' => false]);
        $this->assertContains('Absensi Sales OJT', $this->navigationLabels($user));
        $this->actingAs($user)->get(route('sales-attendance.index'))->assertOk();

        $user->update(['password_changed_at' => now(), 'must_change_password' => true]);
        $this->assertNotContains('Absensi Sales OJT', $this->navigationLabels($user));
        $this->get(route('sales-attendance.index'))->assertRedirect(route('password.change'));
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
