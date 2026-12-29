<?php

namespace App\Policies;

use App\Enums\SalesCategory;
use App\Models\SalesAttendance;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;

class SalesAttendancePolicy
{
    public function view(User $user): bool
    {
        return $this->eligible($user);
    }

    public function checkIn(User $user): bool
    {
        return $this->eligible($user);
    }

    public function checkOut(User $user, SalesAttendance $attendance): bool
    {
        return $this->eligible($user)
            && $attendance->user_id === $user->id
            && $attendance->attendance_date?->toDateString() === CarbonImmutable::now(config('app.timezone'))->toDateString();
    }

    public function photo(User $user, SalesAttendance $attendance): bool
    {
        return $this->eligible($user) && $attendance->user_id === $user->id;
    }

    private function eligible(User $user): bool
    {
        return $user->isAccountActive()
            && $user->is_active
            && $user->email_verified_at !== null
            && $user->password_changed_at !== null
            && $user->isSales()
            && $user->sales_category === SalesCategory::Ojt
            && $user->hasPermission('sales_attendance.manage_own')
            && FeatureFlag::enabledForBranch('sales_attendance_ojt', $user->branch_id);
    }
}
