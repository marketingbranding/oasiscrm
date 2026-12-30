<?php

namespace App\Policies;

use App\Models\SalesAttendanceLeave;
use App\Models\User;
use App\Services\SalesAttendanceLeaveAccess;
use App\Support\FeatureFlag;

class SalesAttendanceLeavePolicy
{
    public function __construct(private readonly SalesAttendanceLeaveAccess $access) {}

    public function create(User $user): bool
    {
        return $this->access->canRequest($user);
    }

    public function review(User $user): bool
    {
        return $this->access->canReview($user);
    }

    public function decide(User $user, SalesAttendanceLeave $leave): bool
    {
        return $this->access->canDecide($user, $leave);
    }

    public function cancel(User $user, SalesAttendanceLeave $leave): bool
    {
        return $leave->status === 'pending'
            && $leave->user_id === $user->id
            && $this->access->canRequest($user);
    }

    public function photo(User $user, SalesAttendanceLeave $leave): bool
    {
        if (! FeatureFlag::enabledForBranch('sales_attendance_ojt', $leave->branch_id)) {
            return false;
        }

        if ($leave->user_id === $user->id) {
            return true;
        }

        return $this->access->canDecide($user, $leave);
    }
}
