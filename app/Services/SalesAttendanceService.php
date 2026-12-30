<?php

namespace App\Services;

use App\Enums\SalesAttendanceStatus;
use App\Enums\SalesCategory;
use App\Models\ActivityLog;
use App\Models\LocationPoint;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SalesAttendanceService
{
    private const MAX_ACCURACY_METERS = 100.0;

    private const EARTH_RADIUS_METERS = 6_371_000.0;

    public function __construct(
        private readonly SalesWorkCalendarService $calendar,
        private readonly SalesAgendaEvidenceImageService $images,
    ) {}

    public function isEligible(User $user): bool
    {
        return $user->isAccountActive()
            && $user->is_active
            && $user->email_verified_at !== null
            && ! $user->must_change_password
            && $user->isSales()
            && $user->sales_category === SalesCategory::Ojt
            && $user->hasPermission('sales_attendance.manage_own')
            && FeatureFlag::enabledForBranch('sales_attendance_ojt', $user->branch_id);
    }

    /**
     * @return array{attendance:?SalesAttendance,schedule:array<string,mixed>,is_free_day:bool,status_label:?string,location_points:list<array<string,mixed>>}
     */
    public function state(User $user, CarbonImmutable $date): array
    {
        $date = $date->setTimezone(config('app.timezone'));
        $day = $this->dayState($user, $date);

        return [
            ...$day,
            'status_label' => ! $day['attendance']?->check_in_at ? 'Belum ada absensi' : ($day['is_free_day'] ? 'Absen tambahan' : null),
            'location_points' => $this->eligiblePoints($user, $date)
                ->map(fn (LocationPoint $point): array => [
                    'name' => $point->name,
                    'latitude' => (string) $point->latitude,
                    'longitude' => (string) $point->longitude,
                    'radius_meter' => $point->radius_meter,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Ringkasan absensi hari ini untuk kartu Buku Saku. Null bila pengguna
     * tidak lolos eligibility (termasuk cabang di luar flag).
     *
     * @return array{attendance:?SalesAttendance,schedule:array<string,mixed>,is_free_day:bool}|null
     */
    public function todayCardState(User $user): ?array
    {
        if (! $this->isEligible($user)) {
            return null;
        }

        return $this->dayState($user, CarbonImmutable::now(config('app.timezone')));
    }

    /** @return array{attendance:?SalesAttendance,schedule:array<string,mixed>,is_free_day:bool} */
    private function dayState(User $user, CarbonImmutable $date): array
    {
        $attendance = SalesAttendance::query()
            ->where('user_id', $user->id)
            ->whereDate('attendance_date', $date->toDateString())
            ->first();
        $schedule = $this->calendar->schedule($date, $attendance?->branch_id ?? $user->branch_id);

        return [
            'attendance' => $attendance,
            'schedule' => $schedule,
            'is_free_day' => $schedule['is_free_day'],
        ];
    }

    public function distanceInMeters(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $latitudeDelta = deg2rad($latitudeB - $latitudeA);
        $longitudeDelta = deg2rad($longitudeB - $longitudeA);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitudeA)) * cos(deg2rad($latitudeB)) * sin($longitudeDelta / 2) ** 2;

        return self::EARTH_RADIUS_METERS * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public function isAccuracyAllowed(float $accuracy): bool
    {
        return is_finite($accuracy) && $accuracy >= 0 && $accuracy <= self::MAX_ACCURACY_METERS;
    }

    public function validateCoordinates(float $latitude, float $longitude): void
    {
        if (! is_finite($latitude) || ! is_finite($longitude) || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw ValidationException::withMessages([
                'latitude' => 'Koordinat GPS tidak valid.',
            ]);
        }
    }

    public function checkInStatus(CarbonImmutable $at, ?string $startTime): ?SalesAttendanceStatus
    {
        if ($startTime === null) {
            return null;
        }

        return $this->minutesSinceMidnight($at) <= $this->timeToMinutes($startTime)
            ? SalesAttendanceStatus::OnTime
            : SalesAttendanceStatus::Late;
    }

    public function checkOutStatus(CarbonImmutable $at, ?string $endTime): ?SalesAttendanceStatus
    {
        if ($endTime === null) {
            return null;
        }

        return $this->minutesSinceMidnight($at) >= $this->timeToMinutes($endTime)
            ? SalesAttendanceStatus::OnTime
            : SalesAttendanceStatus::EarlyLeave;
    }

    public function statusLabel(?SalesAttendanceStatus $status, bool $isFreeDay = false): ?string
    {
        if ($isFreeDay) {
            return 'Absen tambahan';
        }

        return $status?->label();
    }

    /**
     * @return array{point:LocationPoint,distance_meter:float,within_radius:bool}|null
     */
    public function nearestEligiblePoint(User $user, CarbonImmutable $date, float $latitude, float $longitude): ?array
    {
        $this->validateCoordinates($latitude, $longitude);
        $nearest = null;
        $nearestWithinRadius = null;

        foreach ($this->eligiblePoints($user, $date) as $point) {
            $distance = $this->distanceInMeters($latitude, $longitude, (float) $point->latitude, (float) $point->longitude);
            $candidate = [
                'point' => $point,
                'distance_meter' => $distance,
                'within_radius' => $distance <= $point->radius_meter,
            ];
            $isCloser = $nearest === null
                || $distance < $nearest['distance_meter']
                || ($distance === $nearest['distance_meter'] && $point->id < $nearest['point']->id);

            if ($isCloser) {
                $nearest = $candidate;
            }

            if ($candidate['within_radius'] && ($nearestWithinRadius === null || $isCloser || $distance < $nearestWithinRadius['distance_meter'])) {
                $nearestWithinRadius = $candidate;
            }
        }

        return $nearestWithinRadius ?? $nearest;
    }

    public function checkIn(User $user, array $input, UploadedFile $photo): SalesAttendance
    {
        $date = CarbonImmutable::now(config('app.timezone'));
        $storedPath = null;

        try {
            return DB::transaction(function () use ($user, $input, $photo, $date, &$storedPath): SalesAttendance {
                $this->validateGpsInput($input);
                // Kunci yang sama dengan pengajuan izin agar pemeriksaan bentrok tidak mendahului absen yang sedang disimpan.
                User::query()->lockForUpdate()->findOrFail($user->id, ['id']);
                $attendance = SalesAttendance::query()
                    ->where('user_id', $user->id)
                    ->whereDate('attendance_date', $date->toDateString())
                    ->lockForUpdate()
                    ->first();

                if ($attendance?->check_in_at !== null) {
                    throw ValidationException::withMessages(['attendance' => 'Absen masuk untuk hari ini sudah tercatat.']);
                }

                $location = $this->validatedLocation($user, $date, $input);
                $stored = $this->images->store($photo);
                $storedPath = $stored['storage_path'] ?? $stored['file_path'] ?? null;
                $schedule = $this->calendar->schedule($date, $user->branch_id);
                $status = $this->checkInStatus($date, $schedule['start_time']);

                $attendance ??= new SalesAttendance([
                    'user_id' => $user->id,
                    'attendance_date' => $date->toDateString(),
                ]);
                $attendance->branch_id = $user->branch_id;
                $attendance->fill($this->snapshotAttributes('check_in', $date, $input, $location, $status, $storedPath));
                $attendance->save();

                $this->audit($user, $attendance, 'sales_attendance_checked_in');

                return $attendance->fresh();
            });
        } catch (\Throwable $exception) {
            $this->deleteStoredPhoto($storedPath);
            throw $exception;
        }
    }

    public function checkOut(User $user, SalesAttendance $attendance, array $input, UploadedFile $photo): SalesAttendance
    {
        $date = CarbonImmutable::now(config('app.timezone'));
        $storedPath = null;

        try {
            return DB::transaction(function () use ($user, $attendance, $input, $photo, $date, &$storedPath): SalesAttendance {
                $this->validateGpsInput($input);
                $locked = SalesAttendance::query()
                    ->whereKey($attendance->id)
                    ->where('user_id', $user->id)
                    ->whereDate('attendance_date', $date->toDateString())
                    ->lockForUpdate()
                    ->first();

                if (! $locked) {
                    throw ValidationException::withMessages(['attendance' => 'Data absen tidak ditemukan untuk hari ini.']);
                }
                if ($locked->check_in_at === null) {
                    throw ValidationException::withMessages(['attendance' => 'Absen masuk harus dicatat sebelum absen pulang.']);
                }
                if ($locked->check_out_at !== null) {
                    throw ValidationException::withMessages(['attendance' => 'Absen pulang untuk hari ini sudah tercatat.']);
                }

                $location = $this->validatedLocation($user, $date, $input);
                $stored = $this->images->store($photo);
                $storedPath = $stored['storage_path'] ?? $stored['file_path'] ?? null;
                $schedule = $this->calendar->schedule($date, $locked->branch_id ?? $user->branch_id);
                $status = $this->checkOutStatus($date, $schedule['end_time']);
                $locked->fill($this->snapshotAttributes('check_out', $date, $input, $location, $status, $storedPath));
                $locked->save();

                $this->audit($user, $locked, 'sales_attendance_checked_out');

                return $locked->fresh();
            });
        } catch (\Throwable $exception) {
            $this->deleteStoredPhoto($storedPath);
            throw $exception;
        }
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{point:LocationPoint,distance_meter:float,within_radius:bool}
     */
    private function validatedLocation(User $user, CarbonImmutable $date, array $input): array
    {
        $location = $this->nearestEligiblePoint($user, $date, (float) $input['latitude'], (float) $input['longitude']);
        if ($location === null) {
            throw ValidationException::withMessages(['location' => 'Tidak ada titik lokasi absen aktif yang terhubung dengan cabang atau proyek Anda.']);
        }
        if (! $location['within_radius']) {
            $point = $location['point'];
            throw ValidationException::withMessages([
                'location' => sprintf('Posisi berada %.2f meter dari titik %s, melebihi radius %d meter.', $location['distance_meter'], $point->name, $point->radius_meter),
            ]);
        }

        return $location;
    }

    /** @param array<string,mixed> $input */
    private function validateGpsInput(array $input): void
    {
        $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $accuracy = filter_var($input['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($latitude === false || $longitude === false || $accuracy === false) {
            throw ValidationException::withMessages(['location' => 'Lokasi GPS tidak lengkap.']);
        }

        $this->validateCoordinates((float) $latitude, (float) $longitude);
        if (! $this->isAccuracyAllowed((float) $accuracy)) {
            throw ValidationException::withMessages(['accuracy' => 'Akurasi GPS harus 100 meter atau lebih baik.']);
        }
    }

    /** @return array<string,mixed> */
    private function snapshotAttributes(string $phase, CarbonImmutable $date, array $input, array $location, ?SalesAttendanceStatus $status, ?string $photoPath): array
    {
        $prefix = $phase === 'check_in' ? 'check_in' : 'check_out';

        return [
            $prefix.'_at' => $date,
            $prefix.'_latitude' => $input['latitude'],
            $prefix.'_longitude' => $input['longitude'],
            $prefix.'_accuracy_meter' => $input['accuracy'],
            $prefix.'_distance_meter' => $location['distance_meter'],
            $prefix.'_status' => $status,
            $prefix.'_photo_path' => $photoPath,
            $prefix.'_location_name' => $location['point']->name,
            $prefix.'_radius_meter' => $location['point']->radius_meter,
        ];
    }

    private function audit(User $user, SalesAttendance $attendance, string $event): void
    {
        ActivityLog::create([
            'causer_id' => $user->id,
            'subject_type' => SalesAttendance::class,
            'subject_id' => $attendance->id,
            'event' => $event,
            'description' => $event === 'sales_attendance_checked_in' ? 'Sales mencatat absen masuk.' : 'Sales mencatat absen pulang.',
            'properties' => ['attendance_id' => $attendance->id],
        ]);
    }

    private function deleteStoredPhoto(?string $path): void
    {
        if ($path !== null) {
            Storage::disk('agenda_evidence')->delete($path);
        }
    }

    /** @return Collection<int,LocationPoint> */
    private function eligiblePoints(User $user, CarbonImmutable $date)
    {
        return LocationPoint::query()
            ->where('is_active', true)
            ->where(function (Builder $query) use ($user, $date): void {
                if ($user->branch_id !== null) {
                    $query->whereHas('branches', function (Builder $branchQuery) use ($user): void {
                        $branchQuery->whereKey($user->branch_id)->where('is_active', true);
                    });
                }

                $query->orWhereHas('projects', function (Builder $projectQuery) use ($user, $date): void {
                    $projectQuery
                        ->where('lead_master.is_active', true)
                        ->whereExists(function ($assignmentQuery) use ($user, $date): void {
                            $assignmentQuery
                                ->selectRaw('1')
                                ->from('project_user')
                                ->whereColumn('project_user.project_id', 'lead_master.id')
                                ->where('project_user.user_id', $user->id)
                                ->where('project_user.is_active', true)
                                ->where(function ($dateQuery) use ($date): void {
                                    $dateQuery->whereNull('project_user.assignment_start_date')
                                        ->orWhereDate('project_user.assignment_start_date', '<=', $date->toDateString());
                                })
                                ->where(function ($dateQuery) use ($date): void {
                                    $dateQuery->whereNull('project_user.assignment_end_date')
                                        ->orWhereDate('project_user.assignment_end_date', '>=', $date->toDateString());
                                });
                        });
                });
            })
            ->orderBy('id')
            ->get();
    }

    private function minutesSinceMidnight(CarbonImmutable $date): int
    {
        return ($date->hour * 60) + $date->minute;
    }

    private function timeToMinutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    }
}
