<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Data pendukung sheet aksi koordinator (pengingat dan + Kegiatan) yang
 * dipakai bersama oleh koordinator, SPV, dan BM.
 */
class CoordinatorActionContextService
{
    public function __construct(private readonly SalesAgendaReceiptService $receipt) {}

    /**
     * @param  Collection<int, User>  $sales
     * @return array<string, mixed>
     */
    public function for(Collection $sales, CarbonImmutable $date): array
    {
        $sales->each(fn (User $user) => $user->loadMissing(['assignedProjects.branch']));
        $ids = $sales->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            'salesMap' => $sales->mapWithKeys(fn (User $user): array => [(string) $user->id => [
                'name' => $user->name,
                'phone' => preg_replace('/\D+/', '', (string) ($user->phone ?? '')) ?: '',
            ]])->all(),
            'projectsBySales' => $sales->mapWithKeys(fn (User $user): array => [
                (string) $user->id => $user->assignedProjects->map(fn ($project): array => [
                    'id' => (string) $project->id,
                    'name' => $project->project_name,
                ])->values(),
            ])->all(),
            'activityAgendasBySales' => $this->agendaBlocks($ids, $date),
            'scheduleBySales' => $sales->mapWithKeys(function (User $user) use ($date): array {
                $schedule = $this->receipt->schedule($date, $user->branch_id !== null ? (int) $user->branch_id : null);

                return [(string) $user->id => $schedule];
            })->all(),
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<string, array<int, array{start: string, end: string, title: string}>>
     */
    private function agendaBlocks(array $ids, CarbonImmutable $date): array
    {
        if ($ids === []) {
            return [];
        }

        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $ids)
            ->whereDate('scheduled_date', $date->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->get(['owner_user_id', 'title', 'start_time', 'end_time'])
            ->groupBy(fn (ContentItem $agenda): string => (string) $agenda->owner_user_id)
            ->map(fn ($items) => $items->map(fn (ContentItem $agenda): array => [
                'start' => substr((string) $agenda->start_time, 0, 5),
                'end' => substr((string) $agenda->end_time, 0, 5),
                'title' => $agenda->title,
            ])->values()->all())
            ->all();
    }
}
