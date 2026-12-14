<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\SalesAgendaDaySubmission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TeamDayStatusCalendarService
{
    /**
     * Titik status tim untuk satu bulan. Satu query pengiriman per bulan.
     *
     * @param  Collection<int, User>  $sales
     * @return array{month: string, label: string, prev: string, next: string, weekdays: array<int, string>, days: array<int, array<string, mixed>>, today: string, tomorrow: string}
     */
    public function month(CarbonImmutable $month, Collection $sales, CarbonImmutable $selected): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $sales = $sales->filter()->values();
        $salesIds = $sales->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $branchIds = $sales->pluck('branch_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $submitted = [];
        if ($salesIds !== []) {
            $rows = SalesAgendaDaySubmission::query()
                ->whereIn('owner_user_id', $salesIds)
                ->whereDate('scheduled_date', '>=', $start->toDateString())
                ->whereDate('scheduled_date', '<=', $end->toDateString())
                ->selectRaw('DATE(scheduled_date) AS day, COUNT(DISTINCT owner_user_id) AS total')
                ->groupBy('day')
                ->pluck('total', 'day');
            $submitted = $rows->mapWithKeys(fn ($total, $day): array => [CarbonImmutable::parse((string) $day)->toDateString() => (int) $total])->all();
        }

        $holidays = Holiday::query()
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get(['date', 'branch_id'])
            ->groupBy(fn (Holiday $holiday): string => $holiday->date->toDateString());

        $today = CarbonImmutable::today(config('app.timezone'));
        $tomorrow = $today->addDay();
        $days = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $required = 0;
            if (! $day->isWeekend()) {
                $dayHolidays = $holidays->get($day->toDateString(), collect());
                foreach ($sales as $member) {
                    $branchId = $member->branch_id !== null ? (int) $member->branch_id : null;
                    $isHoliday = $dayHolidays->contains(fn (Holiday $holiday): bool => $holiday->branch_id === null || ($branchId !== null && (int) $holiday->branch_id === $branchId));
                    if (! $isHoliday) {
                        $required++;
                    }
                }
            }

            $sent = (int) ($submitted[$day->toDateString()] ?? 0);
            $state = match (true) {
                $day->isWeekend() => 'weekend',
                $required === 0 => 'off',
                $sent >= $required => 'done',
                ($required - $sent) * 2 >= $required => 'missing',
                default => 'partial',
            };
            $days[] = [
                'date' => $day->toDateString(),
                'day' => (int) $day->format('j'),
                'state' => $state,
                'submitted' => $sent,
                'required' => $required,
                'selected' => $day->isSameDay($selected),
                'today' => $day->isSameDay($today),
                'disabled' => $day->gt($tomorrow),
                'aria' => $this->ariaLabel($day, $state, $sent, $required),
            ];
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->locale('id')->translatedFormat('F Y'),
            'prev' => $start->subMonth()->format('Y-m'),
            'next' => $start->addMonth()->format('Y-m'),
            'weekdays' => ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'],
            'days' => $days,
            'today' => $today->toDateString(),
            'tomorrow' => $tomorrow->toDateString(),
        ];
    }

    private function ariaLabel(CarbonImmutable $day, string $state, int $sent, int $required): string
    {
        $label = $day->locale('id')->translatedFormat('l j F');

        return match ($state) {
            'weekend' => $label.', akhir pekan',
            'off' => $label.', hari bebas',
            'done' => $label.', '.$sent.' dari '.$required.' sales kirim',
            'missing' => $label.', '.($required - $sent).' dari '.$required.' sales belum kirim',
            default => $label.', '.$sent.' dari '.$required.' sales kirim',
        };
    }
}
