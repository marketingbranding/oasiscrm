<?php

namespace Tests\Unit;

use App\Enums\SalesAttendanceStatus;
use App\Services\SalesAgendaEvidenceImageService;
use App\Services\SalesAttendanceService;
use App\Services\SalesWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class SalesAttendanceServiceTest extends TestCase
{
    public function test_br_attendance_haversine_distance_is_calculated_in_meters(): void
    {
        $service = $this->service();

        $this->assertEqualsWithDelta(
            111.19,
            $service->distanceInMeters(0.0, 0.0, 0.0, 0.001),
            0.2,
        );
    }

    public function test_br_attendance_gps_accuracy_boundary_is_inclusive_at_100_meters(): void
    {
        $service = $this->service();

        $this->assertTrue($service->isAccuracyAllowed(100.0));
        $this->assertFalse($service->isAccuracyAllowed(100.01));
    }

    public function test_br_attendance_rejects_coordinates_outside_geographic_ranges(): void
    {
        $service = $this->service();

        $this->expectException(ValidationException::class);
        $service->validateCoordinates(91.0, 106.8);
    }

    public function test_br_attendance_exact_start_and_end_minutes_are_on_time(): void
    {
        $service = $this->service();
        $date = CarbonImmutable::parse('2026-12-29 08:00:00', 'Asia/Jakarta');

        $this->assertSame(SalesAttendanceStatus::OnTime, $service->checkInStatus($date, '08:00'));
        $this->assertSame(SalesAttendanceStatus::OnTime, $service->checkOutStatus($date->setTime(17, 0), '17:00'));
        $this->assertSame(SalesAttendanceStatus::Late, $service->checkInStatus($date->setTime(8, 1), '08:00'));
        $this->assertSame(SalesAttendanceStatus::EarlyLeave, $service->checkOutStatus($date->setTime(16, 59), '17:00'));
    }

    public function test_br_attendance_free_days_have_null_status_and_additional_attendance_label(): void
    {
        $service = $this->service();

        $this->assertNull($service->checkInStatus(CarbonImmutable::parse('2026-12-26 08:00:00', 'Asia/Jakarta'), null));
        $this->assertNull($service->checkOutStatus(CarbonImmutable::parse('2026-12-26 17:00:00', 'Asia/Jakarta'), null));
        $this->assertSame('Absen tambahan', $service->statusLabel(null, true));
    }

    private function service(): SalesAttendanceService
    {
        return new SalesAttendanceService(
            Mockery::mock(SalesWorkCalendarService::class),
            Mockery::mock(SalesAgendaEvidenceImageService::class),
        );
    }
}
