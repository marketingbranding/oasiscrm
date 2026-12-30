<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\SalesLead;
use App\Models\User;
use Carbon\CarbonImmutable;

class SalesDailyReminderService
{
    public const KEY = 'sales_daily_pocketbook_reminder';

    public const ATTENDANCE_KEY = 'sales_attendance_reminder';

    public function __construct(
        private readonly WorkspaceAccessService $workspaceAccess,
        private readonly SalesWorkCalendarService $calendar,
        private readonly SalesAttendanceService $attendance,
    ) {}

    public function state(User $user): array
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $today = $now->toDateString();
        if (! $user->isSales()) {
            return $this->emptyState($today);
        }

        $hasAssignedProject = $this->workspaceAccess->accessibleProjectsQuery($user)->exists();
        $schedule = $this->calendar->schedule($now, $user->branch_id);
        $isFreeDay = $schedule['is_free_day'];
        $attendanceVisible = ! $isFreeDay && $this->attendance->isEligible($user);
        $todayAttendance = $attendanceVisible
            ? SalesAttendance::query()->where('user_id', $user->id)->whereDate('attendance_date', $today)->first()
            : null;
        $dismissed = $user->dailyReminderDismissals()
            ->whereDate('dismissed_for_date', $today)
            ->pluck('reminder_key');
        $leaveCoversWorkingDay = $todayAttendance?->check_in_at === null
            && SalesAttendanceLeave::query()
                ->where('user_id', $user->id)
                ->active()
                ->covering($today)
                ->get(['branch_id'])
                ->contains(fn (SalesAttendanceLeave $leave): bool => ! $this->calendar->isFreeDay($now, (int) $leave->branch_id));
        $attendanceNeedsAction = $attendanceVisible
            && ! $dismissed->contains(self::ATTENDANCE_KEY)
            && $todayAttendance?->check_out_at === null
            && ($todayAttendance?->check_in_at !== null
                ? $now->format('H:i') >= $schedule['end_time']
                : ! $leaveCoversWorkingDay);
        $todayLeadCount = SalesLead::query()->visibleTo($user)->activeForLeadViews()
            ->where('sales_user_id', $user->id)
            ->whereDate('lead_date', $today)
            ->count();
        $agendaQuery = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $user->id);
        $todayAgendaCount = (clone $agendaQuery)
            ->whereDate('scheduled_date', $today)
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->count();
        $missingAgendaResultCount = (clone $agendaQuery)
            ->where('status', 'done')
            ->whereRaw("TRIM(COALESCE(activity_result, '')) = ''")
            ->count();
        $activityNeedsReminder = ! $dismissed->contains(self::KEY)
            && ($missingAgendaResultCount > 0 || ! $isFreeDay)
            && ($todayLeadCount === 0 || $todayAgendaCount === 0);

        return [
            'shouldShow' => $attendanceNeedsAction || $activityNeedsReminder,
            'today' => $today,
            'todayLeadCount' => $todayLeadCount,
            'todayAgendaCount' => $todayAgendaCount,
            'missingAgendaResultCount' => $missingAgendaResultCount,
            'hasAssignedProject' => $hasAssignedProject,
            'attendanceVisible' => $attendanceVisible,
            'attendanceNeedsAction' => $attendanceNeedsAction,
            'attendanceAction' => $todayAttendance?->check_in_at ? 'Absen pulang' : 'Absen masuk',
            'reminderKeys' => array_values(array_filter([
                $activityNeedsReminder ? self::KEY : null,
                $attendanceNeedsAction ? self::ATTENDANCE_KEY : null,
            ])),
        ];
    }

    private function emptyState(string $today): array
    {
        return [
            'shouldShow' => false,
            'today' => $today,
            'todayLeadCount' => 0,
            'todayAgendaCount' => 0,
            'missingAgendaResultCount' => 0,
            'hasAssignedProject' => false,
            'attendanceVisible' => false,
            'attendanceNeedsAction' => false,
            'attendanceAction' => null,
            'reminderKeys' => [],
        ];
    }
}
