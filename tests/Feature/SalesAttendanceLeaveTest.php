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
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\AppSettingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesAttendanceLeaveTest extends TestCase
{
    use RefreshDatabase;

    private const INPUT = ['type' => 'izin', 'start_date' => '2026-12-28', 'end_date' => '2026-12-29', 'reason' => 'Keperluan keluarga'];

    private Branch $branch;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 00:05:00');
        $this->branch = Branch::create(['code' => 'IZN', 'name' => 'Cabang Asal', 'is_active' => true]);
        $this->sales = $this->user('sales');
        $this->enable($this->branch);
    }

    public function test_wp262_request_uses_owner_branch_and_pending_status_from_server_and_blocks_overlaps(): void
    {
        $url = route('sales-attendance.leaves.store');
        $this->actingAs($this->sales)->get(route('sales-attendance.index'))->assertSeeText('Ajukan izin/sakit');
        $this->post($url, self::INPUT + ['status' => 'approved', 'user_id' => 10000, 'branch_id' => 10000, 'photo_path' => 'bad'])
            ->assertRedirectToRoute('sales-attendance.leaves.index');
        $leave = SalesAttendanceLeave::sole();
        $this->assertSame($this->sales->id, $leave->user_id);
        $this->assertSame($this->branch->id, $leave->branch_id);
        $this->assertSame('pending', $leave->status);
        $this->assertNull($leave->photo_path);
        $this->get(route('sales-attendance.leaves.index'))->assertSeeText('Menunggu');
        $this->post($url, ['start_date' => '2026-12-29'] + self::INPUT)->assertInvalid('start_date');
        $this->assertDatabaseCount('sales_attendance_leaves', 1);
    }

    public function test_wp262_br08_br09_limits_calendar_backdate_and_working_days_with_current_settings(): void
    {
        $url = route('sales-attendance.leaves.store');
        $this->actingAs($this->sales);
        $this->post($url, ['start_date' => '2026-12-24'] + self::INPUT)->assertInvalid('start_date');
        $this->post($url, ['start_date' => '2026-12-26', 'end_date' => '2026-12-27'] + self::INPUT)->assertInvalid('end_date');
        $this->post($url, ['start_date' => '2026-12-25', 'end_date' => '2027-01-14'] + self::INPUT)->assertInvalid('end_date');
        $this->post($url, ['start_date' => '2026-12-25', 'end_date' => '2027-01-13'] + self::INPUT)->assertValid()->assertRedirect();
        $this->post(route('sales-attendance.leaves.cancel', SalesAttendanceLeave::sole()))->assertRedirect();

        foreach (['leave_backdate_days' => 1, 'leave_max_days' => 2] as $key => $value) {
            AppSetting::updateOrCreate(['key' => 'sales_attendance.'.$key], ['value' => $value, 'group' => 'sales_attendance']);
            app(AppSettingResolver::class)->forget('sales_attendance.'.$key);
        }
        $this->post($url, ['start_date' => '2026-12-26'] + self::INPUT)->assertInvalid('start_date');
        $input = ['start_date' => '2026-12-27', 'end_date' => '2026-12-30'] + self::INPUT;
        $this->post($url, $input)->assertInvalid('end_date');
        Holiday::create(['date' => '2026-12-29', 'name' => 'Libur cabang', 'branch_id' => $this->branch->id]);
        $this->post($url, $input)->assertValid()->assertRedirect();
        $this->assertDatabaseCount('sales_attendance_leaves', 2);
    }

    public function test_wp262_requires_valid_dates_reason_and_photo_for_sickness_and_rejects_existing_check_in(): void
    {
        $url = route('sales-attendance.leaves.store');
        $this->actingAs($this->sales)->post($url)->assertInvalid(['type', 'start_date', 'end_date', 'reason']);
        $this->post($url, ['type' => 'cuti', 'end_date' => '2026-12-27', 'reason' => ' '] + self::INPUT)->assertInvalid(['type', 'end_date', 'reason']);
        $this->post($url, ['type' => 'sakit'] + self::INPUT)->assertInvalid('photo');
        $this->post($url, ['photo' => UploadedFile::fake()->create('bad.pdf', 10, 'application/pdf')] + self::INPUT)->assertInvalid('photo');
        $this->post($url, ['photo' => UploadedFile::fake()->image('large.jpg')->size(10241)] + self::INPUT)->assertInvalid('photo');
        SalesAttendance::create(['user_id' => $this->sales->id, 'branch_id' => $this->branch->id, 'attendance_date' => '2026-12-28', 'check_in_at' => now()]);
        $this->post($url, self::INPUT)->assertInvalid('start_date');
        $this->assertDatabaseCount('sales_attendance_leaves', 0);
    }

    public function test_wp262_private_photo_and_first_coordinator_decision_wins(): void
    {
        Storage::fake('agenda_evidence');
        $first = $this->user('sales_coordinator');
        $second = $this->user('sales_coordinator');
        foreach ([$first, $second] as $coordinator) {
            SalesCoordinatorSales::create(['sales_user_id' => $this->sales->id, 'coordinator_user_id' => $coordinator->id]);
        }
        $this->actingAs($this->sales)->post(route('sales-attendance.leaves.store'), [
            'type' => 'sakit', 'photo' => UploadedFile::fake()->image('bukti.png'), 'reason' => '<b>Rahasia</b>',
        ] + self::INPUT)->assertValid()->assertRedirect();
        $leave = SalesAttendanceLeave::sole();
        Storage::disk('agenda_evidence')->assertExists($leave->photo_path);
        $photo = route('sales-attendance.leaves.photo', $leave);
        $this->get($photo)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->user('pusat'))->get($photo)->assertForbidden();
        $this->actingAs($this->user('sales'))->get($photo)->assertForbidden();
        $this->actingAs($this->user('supervisor'))->get($photo)->assertForbidden();
        $this->post(route('sales-attendance-approvals.approve', $leave))->assertForbidden();
        $this->actingAs($first)->get($photo)->assertOk();
        $this->get(route('sales-attendance-approvals.index'))->assertSee('<b>Rahasia</b>')->assertDontSee('<b>Rahasia</b>', false);
        $this->assertStringContainsString(route('sales-attendance-approvals.index'), view('crm.sales-pocketbook.partials.attendance-recap-link')->render());
        $this->post(route('sales-attendance-approvals.approve', $leave))->assertRedirectToRoute('sales-attendance-approvals.index');
        $this->actingAs($second)->postJson(route('sales-attendance-approvals.reject', $leave), ['rejection_reason' => 'Duplikat'])->assertUnprocessable();
        $this->actingAs($this->sales)->postJson(route('sales-attendance.leaves.cancel', $leave))->assertForbidden();
        $this->post(route('sales-attendance.leaves.store'), self::INPUT)->assertInvalid('start_date');
        $this->assertDatabaseHas('sales_attendance_leaves', ['id' => $leave->id, 'status' => 'approved', 'decided_by' => $first->id, 'rejection_reason' => null]);
    }

    public function test_wp262_superadmin_rejection_requires_reason_and_allows_resubmission(): void
    {
        $this->actingAs($this->sales)->post(route('sales-attendance.leaves.store'), self::INPUT)->assertRedirect();
        $leave = SalesAttendanceLeave::sole();
        $url = route('sales-attendance-approvals.reject', $leave);
        $this->actingAs($this->user('superadmin'))->post($url, ['rejection_reason' => '  '])->assertInvalid('rejection_reason');
        $this->assertSame('pending', $leave->fresh()->status);
        $this->post($url, ['rejection_reason' => 'Perbaiki tanggal'])->assertRedirectToRoute('sales-attendance-approvals.index');
        $this->assertSame('rejected', $leave->fresh()->status);
        $this->actingAs($this->sales)->get(route('sales-attendance.leaves.index'))->assertSeeText('Perbaiki tanggal');
        $this->post(route('sales-attendance.leaves.store'), self::INPUT)->assertValid()->assertRedirect();
        $this->assertDatabaseCount('sales_attendance_leaves', 2);
    }

    public function test_wp262_after_transfer_owner_can_cancel_even_when_origin_disabled_but_cannot_open_photo(): void
    {
        Storage::fake('agenda_evidence');
        $this->actingAs($this->sales)->post(route('sales-attendance.leaves.store'), self::INPUT + ['photo' => UploadedFile::fake()->image('bukti.jpg')])->assertRedirect();
        $leave = SalesAttendanceLeave::sole();
        $new = Branch::create(['code' => 'BAR', 'name' => 'Cabang Baru', 'is_active' => true]);
        $this->sales->update(['branch_id' => $new->id]);
        $this->enable($new);
        $this->actingAs($this->sales->fresh())->get(route('sales-attendance.leaves.index'))->assertSeeText('Menunggu');
        $this->get(route('sales-attendance.leaves.photo', $leave))->assertForbidden();
        $this->post(route('sales-attendance.leaves.store'), self::INPUT)->assertInvalid('start_date');
        $this->post(route('sales-attendance.leaves.cancel', $leave))->assertRedirectToRoute('sales-attendance.leaves.index');
        $this->assertDatabaseHas('sales_attendance_leaves', ['id' => $leave->id, 'branch_id' => $this->branch->id, 'status' => 'cancelled']);
    }

    public function test_wp262_blocks_unauthorized_routes_and_impersonated_writes(): void
    {
        $url = route('sales-attendance.leaves.store');
        $this->postJson($url, self::INPUT)->assertUnauthorized();
        $this->actingAs($this->user('manager'))->post($url, self::INPUT)->assertForbidden();
        $this->actingAs($this->sales)->post($url, self::INPUT)->assertRedirect();
        $leave = SalesAttendanceLeave::sole();
        $this->actingAs($this->user('sales'))->post(route('sales-attendance.leaves.cancel', $leave))->assertForbidden();
        $this->actingAs($this->user('pusat'))->get(route('sales-attendance-approvals.index'))->assertForbidden();
        $this->enable();
        $this->actingAs($this->sales)->get(route('sales-attendance.leaves.index'))->assertForbidden();
        $this->post($url)->assertForbidden();
        $this->enable($this->branch);
        $this->withSession(['impersonation.original_user_id' => $this->user('superadmin')->id]);
        $this->post($url, self::INPUT)->assertForbidden();
        $this->post(route('sales-attendance.leaves.cancel', $leave))->assertForbidden();
        $this->actingAs($this->user('superadmin'))->post(route('sales-attendance-approvals.approve', $leave))->assertForbidden();
        $this->post(route('sales-attendance-approvals.reject', $leave), ['rejection_reason' => 'Tidak sah'])->assertForbidden();
        $this->assertSame('pending', $leave->fresh()->status);
    }

    private function enable(?Branch $branch = null): void
    {
        AppSetting::updateOrCreate(['key' => 'sales_attendance_ojt'], [
            'value' => ['mode' => 'branches', 'branch_ids' => $branch ? [$branch->id] : []], 'group' => 'feature_flags',
        ]);
        app(AppSettingResolver::class)->forget('sales_attendance_ojt');
    }

    private function user(string $slug): User
    {
        return User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => $slug], ['name' => $slug])->id,
            'branch_id' => $this->branch->id,
            'sales_category' => $slug === 'sales' ? SalesCategory::Ojt : null,
            'account_status' => AccountStatus::Active, 'email_verified_at' => now(), 'password_changed_at' => now(),
            'must_change_password' => false, 'is_active' => true,
        ]);
    }
}
