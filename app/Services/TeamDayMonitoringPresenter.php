<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\User;
use App\Support\SalesAgendaDurationFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TeamDayMonitoringPresenter
{
    public function __construct(private readonly SalesAgendaReceiptService $receiptService) {}

    /**
     * @param  array<int, array{title: string, sales: Collection<int, User>}>  $groups
     * @return array{date: CarbonImmutable, groups: Collection, sales_count: int, submitted_count: int, completed_count: int, agenda_count: int, ruler: array{start: string, end: string, start_minutes: int, end_minutes: int}}
     */
    public function present(User $actor, array $groups, CarbonImmutable $date): array
    {
        $sales = collect($groups)->flatMap(fn (array $group): Collection => $group['sales'])->unique('id')->values();
        $salesIds = $sales->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $agendas = ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->whereDate('scheduled_date', $date->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->with(['owner:id,name'])
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();

        $summaries = $sales->mapWithKeys(fn (User $salesUser): array => [
            $salesUser->id => $this->row($salesUser, $this->receiptService->summarize($salesUser, $date), $agendas->where('owner_user_id', $salesUser->id)->values()),
        ]);
        $renderedGroups = collect($groups)->map(fn (array $group): array => [
            'title' => $group['title'],
            'rows' => collect($group['sales'])->map(fn (User $salesUser): array => $summaries->get($salesUser->id))->values(),
        ])->values();
        $ruler = $this->ruler($agendas, $date);

        return [
            'date' => $date,
            'groups' => $renderedGroups,
            'sales_count' => $sales->count(),
            'submitted_count' => $summaries->where('submitted', true)->count(),
            'completed_count' => $summaries->sum('completed_count'),
            'agenda_count' => $summaries->sum('agenda_count'),
            'ruler' => $ruler,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  Collection<int, ContentItem>  $agendas
     * @return array<string, mixed>
     */
    private function row(User $sales, array $summary, Collection $agendas): array
    {
        $status = ! $summary['submitted'] ? 'Belum kirim'
            : ($summary['remaining_minutes'] > 0 ? 'Kurang '.SalesAgendaDurationFormatter::format($summary['remaining_minutes'])
                : 'Tercapai');

        return [
            'id' => $sales->id,
            'name' => $sales->name,
            'sales' => $sales,
            'agendas' => $agendas,
            'minutes' => $summary['normal_minutes'],
            'target_minutes' => $summary['target_minutes'],
            'remaining_minutes' => $summary['remaining_minutes'],
            'submitted' => $summary['submitted'],
            'completed_count' => $summary['completed_count'],
            'agenda_count' => $summary['agenda_count'],
            'status' => $status,
        ];
    }

    /**
     * @param  Collection<int, ContentItem>  $agendas
     * @return array{start: string, end: string, start_minutes: int, end_minutes: int}
     */
    private function ruler(Collection $agendas, CarbonImmutable $date): array
    {
        $schedule = $this->receiptService->schedule($date);
        $start = $this->minutes($schedule['start_time'] ?? null, 8 * 60);
        $end = $this->minutes($schedule['end_time'] ?? null, 17 * 60);
        $agendaEnd = $agendas->map(fn (ContentItem $agenda): int => $this->minutes($agenda->end_time, $end))->max();
        $end = max($end, (int) $agendaEnd);

        return [
            'start' => $this->formatTime($start),
            'end' => $this->formatTime($end),
            'start_minutes' => $start,
            'end_minutes' => $end,
        ];
    }

    private function minutes(?string $time, int $fallback): int
    {
        if (blank($time)) {
            return $fallback;
        }

        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    }

    private function formatTime(int $minutes): string
    {
        return str_pad((string) intdiv($minutes, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}
