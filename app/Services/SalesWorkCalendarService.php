<?php

namespace App\Services;

use App\Models\Holiday;
use Carbon\CarbonImmutable;

class SalesWorkCalendarService
{
    public function __construct(private readonly AppSettingResolver $settings) {}

    /**
     * @return array{is_weekend: bool, is_free_day: bool, start_time: ?string, end_time: ?string, break_start: ?string, break_end: ?string, target_minutes: int, requires_target: bool, break_excluded_from: ?string, break_excluded: bool}
     */
    public function schedule(CarbonImmutable $date, ?int $branchId = null): array
    {
        if ($date->isWeekend()) {
            return $this->freeSchedule(true);
        }

        if ($this->isHoliday($date, $branchId)) {
            return $this->freeSchedule(false);
        }

        $isFriday = $date->dayOfWeekIso === 5;
        $breakExcludedFrom = $this->breakExcludedFrom();

        return [
            'is_weekend' => false,
            'is_free_day' => false,
            'start_time' => $this->settings->string($isFriday ? 'sales_agenda.friday_start_time' : 'sales_agenda.weekday_start_time'),
            'end_time' => $this->settings->string($isFriday ? 'sales_agenda.friday_end_time' : 'sales_agenda.weekday_end_time'),
            'break_start' => $this->settings->string($isFriday ? 'sales_agenda.friday_break_start' : 'sales_agenda.weekday_break_start'),
            'break_end' => $this->settings->string($isFriday ? 'sales_agenda.friday_break_end' : 'sales_agenda.weekday_break_end'),
            'target_minutes' => $this->settings->int('sales_agenda.target_minutes'),
            'requires_target' => true,
            'break_excluded_from' => $breakExcludedFrom,
            'break_excluded' => $breakExcludedFrom !== null && $date->toDateString() >= $breakExcludedFrom,
        ];
    }

    public function breakExcludedFrom(): ?string
    {
        $value = $this->settings->value('sales_agenda.break_excluded_from');

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    public function isBreakExcluded(CarbonImmutable $date, ?int $branchId = null): bool
    {
        if ($this->isFreeDay($date, $branchId)) {
            return false;
        }

        $from = $this->breakExcludedFrom();

        return $from !== null && $date->toDateString() >= $from;
    }

    public function isFreeDay(CarbonImmutable $date, ?int $branchId = null): bool
    {
        return $date->isWeekend() || $this->isHoliday($date, $branchId);
    }

    public function effectiveMinutes(CarbonImmutable $date, ?string $startTime, ?string $endTime, ?int $branchId = null): int
    {
        if ($startTime === null || $endTime === null) {
            return 0;
        }

        $start = $this->timeToMinutes($startTime);
        $end = $this->timeToMinutes($endTime);
        $duration = max(0, $end - $start);
        if ($duration === 0 || $this->isFreeDay($date, $branchId)) {
            return $duration;
        }

        // WP-2.36: mulai sales_agenda.break_excluded_from, menit yang
        // beririsan dengan jam istirahat hari itu tidak dihitung. Tanggal
        // sebelum batas tetap dihitung penuh seperti aturan lama.
        if (! $this->isBreakExcluded($date, $branchId)) {
            return $duration;
        }

        $isFriday = $date->dayOfWeekIso === 5;
        $breakStart = $this->timeToMinutes($this->settings->string($isFriday ? 'sales_agenda.friday_break_start' : 'sales_agenda.weekday_break_start'));
        $breakEnd = $this->timeToMinutes($this->settings->string($isFriday ? 'sales_agenda.friday_break_end' : 'sales_agenda.weekday_break_end'));
        $overlap = max(0, min($end, $breakEnd) - max($start, $breakStart));

        return max(0, $duration - $overlap);
    }

    public function forgetSettings(): void
    {
        foreach ([
            'sales_agenda.target_minutes',
            'sales_agenda.weekday_start_time',
            'sales_agenda.weekday_end_time',
            'sales_agenda.weekday_break_start',
            'sales_agenda.weekday_break_end',
            'sales_agenda.friday_start_time',
            'sales_agenda.friday_end_time',
            'sales_agenda.friday_break_start',
            'sales_agenda.friday_break_end',
            'sales_agenda.break_excluded_from',
        ] as $key) {
            $this->settings->forget($key);
        }
    }

    private function isHoliday(CarbonImmutable $date, ?int $branchId): bool
    {
        return Holiday::query()->forDate($date->toDateString(), $branchId)->exists();
    }

    /**
     * @return array{is_weekend: bool, is_free_day: bool, start_time: null, end_time: null, break_start: null, break_end: null, target_minutes: int, requires_target: bool, break_excluded_from: ?string, break_excluded: bool}
     */
    private function freeSchedule(bool $isWeekend): array
    {
        return [
            'is_weekend' => $isWeekend,
            'is_free_day' => true,
            'start_time' => null,
            'end_time' => null,
            'break_start' => null,
            'break_end' => null,
            'target_minutes' => 0,
            'requires_target' => false,
            'break_excluded_from' => $this->breakExcludedFrom(),
            'break_excluded' => false,
        ];
    }

    private function timeToMinutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    }
}
