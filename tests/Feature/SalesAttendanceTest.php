<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesAttendanceStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\LocationPoint;
use App\Models\Role;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Services\SalesAgendaEvidenceImageService;
use App\Services\SalesAttendanceService;
use App\Services\SalesWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class SalesAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_br_attendance_selects_nearest_active_branch_or_current_assigned_project_point(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Cabang Jakarta', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Aktif', 'is_active' => true]);
        $user->assignedProjects()->attach($project, [
            'is_primary' => true,
            'is_active' => true,
            'assignment_start_date' => '2026-01-01',
            'assignment_end_date' => null,
        ]);

        $branchPoint = LocationPoint::create(['name' => 'Kantor Cabang', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $branchPoint->branches()->attach($branch);
        $projectPoint = LocationPoint::create(['name' => 'Proyek Aktif', 'latitude' => 0, 'longitude' => 0.002, 'radius_meter' => 150, 'is_active' => true]);
        $projectPoint->projects()->attach($project);
        $inactive = LocationPoint::create(['name' => 'Titik Nonaktif', 'latitude' => 0, 'longitude' => 0.0001, 'radius_meter' => 150, 'is_active' => false]);
        $inactive->branches()->attach($branch);

        $location = $this->service()->nearestEligiblePoint($user, CarbonImmutable::parse('2026-12-29', 'Asia/Jakarta'), 0, 0.0019);

        $this->assertSame($projectPoint->id, $location['point']->id);
        $this->assertTrue($location['within_radius']);
        $this->assertSame('Proyek Aktif', $location['point']->name);
    }

    public function test_br_attendance_chooses_farther_point_when_nearer_point_is_outside_radius(): void
    {
        $branch = Branch::create(['code' => 'BGR', 'name' => 'Cabang Bogor', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $nearOutside = LocationPoint::create(['name' => 'Titik Dekat di Luar Radius', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 100, 'is_active' => true]);
        $nearOutside->branches()->attach($branch);
        $farInside = LocationPoint::create(['name' => 'Titik Lebih Jauh di Dalam Radius', 'latitude' => 0, 'longitude' => 0.002, 'radius_meter' => 150, 'is_active' => true]);
        $farInside->branches()->attach($branch);

        $location = $this->service()->nearestEligiblePoint($user, CarbonImmutable::parse('2026-12-29', 'Asia/Jakarta'), 0, 0.0009);

        $this->assertSame($farInside->id, $location['point']->id);
        $this->assertTrue($location['within_radius']);
    }

    public function test_br_attendance_ignores_inactive_or_expired_project_assignments(): void
    {
        $user = $this->salesUser();
        $project = LeadMaster::create(['project_name' => 'Proyek Lama', 'is_active' => true]);
        $user->assignedProjects()->attach($project, [
            'is_primary' => true,
            'is_active' => false,
            'assignment_start_date' => '2026-01-01',
            'assignment_end_date' => '2026-12-01',
        ]);
        $point = LocationPoint::create(['name' => 'Titik Proyek Lama', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->projects()->attach($project);

        $this->assertNull($this->service()->nearestEligiblePoint($user, CarbonImmutable::parse('2026-12-29', 'Asia/Jakarta'), 0, 0));
    }

    public function test_br_attendance_rejects_outside_radius_with_point_and_radius_message(): void
    {
        $branch = Branch::create(['code' => 'BDG', 'name' => 'Cabang Bandung', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $point = LocationPoint::create(['name' => 'Kantor Bandung', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($branch);
        $service = $this->service();

        $this->expectException(ValidationException::class);
        try {
            $service->checkIn($user, ['latitude' => 0, 'longitude' => 0.003, 'accuracy' => 10], $this->photo());
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Kantor Bandung', $exception->errors()['location'][0]);
            $this->assertStringContainsString('150 meter', $exception->errors()['location'][0]);
            throw $exception;
        }
    }

    public function test_br_attendance_check_in_and_check_out_store_server_time_and_independent_location_snapshots(): void
    {
        $branch = Branch::create(['code' => 'SMG', 'name' => 'Cabang Semarang', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $firstPoint = LocationPoint::create(['name' => 'Kantor Semarang', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $firstPoint->branches()->attach($branch);
        $secondPoint = LocationPoint::create(['name' => 'Loket Semarang', 'latitude' => 0, 'longitude' => 0.001, 'radius_meter' => 150, 'is_active' => true]);
        $secondPoint->branches()->attach($branch);
        $service = $this->service();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 07:59:00', 'Asia/Jakarta'));

        $checkedIn = $service->checkIn($user, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());

        $this->assertSame($branch->id, $checkedIn->branch_id);
        $this->assertSame('2026-12-29', $checkedIn->attendance_date->toDateString());
        $this->assertSame(SalesAttendanceStatus::OnTime, $checkedIn->check_in_status);
        $this->assertSame('Kantor Semarang', $checkedIn->check_in_location_name);
        $this->assertSame(150, $checkedIn->check_in_radius_meter);
        $this->assertNotNull($checkedIn->check_in_photo_path);

        $this->travelTo(CarbonImmutable::parse('2026-12-29 17:00:00', 'Asia/Jakarta'));
        $checkedOut = $service->checkOut($user, $checkedIn, ['latitude' => 0, 'longitude' => 0.001, 'accuracy' => 10], $this->photo());

        $this->assertSame(SalesAttendanceStatus::OnTime, $checkedOut->check_out_status);
        $this->assertSame('Loket Semarang', $checkedOut->check_out_location_name);
        $this->assertSame('Kantor Semarang', $checkedOut->check_in_location_name);
        $this->assertNotSame($checkedOut->check_in_photo_path, $checkedOut->check_out_photo_path);
        $this->assertSame(1, SalesAttendance::query()->where('user_id', $user->id)->count());
    }

    public function test_br_attendance_rejects_duplicate_check_in_without_storing_a_second_photo(): void
    {
        $branch = Branch::create(['code' => 'YGY', 'name' => 'Cabang Yogyakarta', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $point = LocationPoint::create(['name' => 'Kantor Yogyakarta', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($branch);
        $images = Mockery::mock(SalesAgendaEvidenceImageService::class);
        $images->shouldReceive('store')->once()->andReturn(['storage_path' => 'sales-agenda-evidence/1.webp']);
        $service = $this->service($images);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 08:00:00', 'Asia/Jakarta'));
        $service->checkIn($user, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());

        $this->expectException(ValidationException::class);
        $service->checkIn($user, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());
    }

    public function test_br_attendance_rejects_checkout_before_check_in_without_storing_a_photo(): void
    {
        $branch = Branch::create(['code' => 'SLO', 'name' => 'Cabang Solo', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $point = LocationPoint::create(['name' => 'Kantor Solo', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($branch);
        $attendance = SalesAttendance::create(['user_id' => $user->id, 'attendance_date' => '2026-12-29']);
        $images = Mockery::mock(SalesAgendaEvidenceImageService::class);
        $images->shouldReceive('store')->never();
        $service = $this->service($images);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 08:00:00', 'Asia/Jakarta'));

        $this->expectException(ValidationException::class);
        $service->checkOut($user, $attendance, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());
    }

    public function test_br_attendance_rejects_duplicate_checkout_without_storing_a_third_photo(): void
    {
        $branch = Branch::create(['code' => 'DPS', 'name' => 'Cabang Denpasar', 'is_active' => true]);
        $user = $this->salesUser($branch);
        $point = LocationPoint::create(['name' => 'Kantor Denpasar', 'latitude' => 0, 'longitude' => 0, 'radius_meter' => 150, 'is_active' => true]);
        $point->branches()->attach($branch);
        $images = Mockery::mock(SalesAgendaEvidenceImageService::class);
        $images->shouldReceive('store')->twice()->andReturnUsing(static function (): array {
            static $index = 0;
            $index++;

            return ['storage_path' => "sales-agenda-evidence/{$index}.webp"];
        });
        $service = $this->service($images);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 08:00:00', 'Asia/Jakarta'));
        $attendance = $service->checkIn($user, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());
        $service->checkOut($user, $attendance, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());

        $this->expectException(ValidationException::class);
        $service->checkOut($user, $attendance, ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10], $this->photo());
    }

    private function salesUser(?Branch $branch = null): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $branch?->id,
            'sales_category' => SalesCategory::Ojt->value,
            'account_status' => AccountStatus::Active->value,
            'email_verified_at' => now(),
            'password_changed_at' => now(),
            'is_active' => true,
        ]);
    }

    private function service(?SalesAgendaEvidenceImageService $images = null): SalesAttendanceService
    {
        $calendar = Mockery::mock(SalesWorkCalendarService::class);
        $calendar->shouldReceive('schedule')->andReturn([
            'is_weekend' => false,
            'is_free_day' => false,
            'start_time' => '08:00',
            'end_time' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'target_minutes' => 480,
            'requires_target' => true,
            'break_excluded_from' => null,
            'break_excluded' => false,
        ]);
        $images ??= Mockery::mock(SalesAgendaEvidenceImageService::class);
        $photoIndex = 0;
        $images->shouldReceive('store')->byDefault()->andReturnUsing(function () use (&$photoIndex): array {
            $photoIndex++;

            return ['storage_path' => "sales-agenda-evidence/test-{$photoIndex}.webp"];
        });
        Storage::fake('agenda_evidence');

        return new SalesAttendanceService($calendar, $images);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('camera-capture.jpg');
    }
}
