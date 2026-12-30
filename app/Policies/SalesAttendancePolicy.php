<?php

namespace App\Policies;

use App\Models\SalesAttendance;
use App\Models\User;
use App\Services\SalesAttendanceRecapService;
use App\Services\SalesAttendanceService;
use Carbon\CarbonImmutable;

class SalesAttendancePolicy
{
    public function __construct(
        private readonly SalesAttendanceService $attendance,
        private readonly SalesAttendanceRecapService $recap,
    ) {}

    public function view(User $user): bool
    {
        return $this->attendance->isEligible($user);
    }

    public function checkIn(User $user): bool
    {
        return $this->attendance->isEligible($user);
    }

    public function checkOut(User $user, SalesAttendance $attendance): bool
    {
        return $this->attendance->isEligible($user)
            && $attendance->user_id === $user->id
            && $attendance->attendance_date?->toDateString() === CarbonImmutable::now(config('app.timezone'))->toDateString();
    }

    public function photo(User $user, SalesAttendance $attendance): bool
    {
        return $this->attendance->isEligible($user) && $attendance->user_id === $user->id;
    }

    public function viewRecap(User $user): bool
    {
        return $this->recap->canAccessRecap($user);
    }

    public function viewPhoto(User $user, SalesAttendance $attendance): bool
    {
        return $this->recap->canViewAttendance($user, $attendance);
    }
}
