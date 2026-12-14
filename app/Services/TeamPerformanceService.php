<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesAgendaDaySubmission;
use App\Models\SalesLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TeamPerformanceService
{
    public function __construct(
        private readonly LeadAttentionService $leadAttention,
        private readonly SalesAgendaReceiptService $receiptService,
    ) {}

    /**
     * Angka kinerja tim yang sama dengan Laporan Aktivitas Sales.
     *
     * @param  Collection<int, User>  $sales
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, key?: string}  $period
     * @param  array<int, array<int, string>>  $coordinatorNamesBySalesId
     * @param  array<int, int>  $directSalesIds
     * @return array{rows: array<int, array<string, mixed>>, workdays: int}
     */
    public function forSales(
        Collection $sales,
        array $period,
        User $actor,
        array $coordinatorNamesBySalesId = [],
        ?string $directLabel = null,
        array $directSalesIds = [],
    ): array {
        $salesIds = $sales->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $scheduleCache = [];
        $scheduleFor = function (CarbonImmutable $date, ?int $branchId) use (&$scheduleCache): array {
            $key = ($branchId ?? 0).'|'.$date->toDateString();

            return $scheduleCache[$key] ??= $this->receiptService->schedule($date, $branchId);
        };
        $agendas = $salesIds === [] ? collect() : ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereIn('owner_user_id', $salesIds)
            ->whereDate('scheduled_date', '>=', $period['from']->toDateString())
            ->whereDate('scheduled_date', '<=', $period['to']->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->get(['owner_user_id', 'scheduled_date', 'start_time', 'end_time', 'branch_id', 'is_outside_schedule']);
        $submissions = $salesIds === [] ? collect() : SalesAgendaDaySubmission::query()
            ->whereIn('owner_user_id', $salesIds)
            ->whereDate('scheduled_date', '>=', $period['from']->toDateString())
            ->whereDate('scheduled_date', '<=', $period['to']->toDateString())
            ->get(['owner_user_id', 'scheduled_date', 'target_minutes'])
            ->keyBy(fn (SalesAgendaDaySubmission $submission): string => $submission->owner_user_id.'|'.$submission->scheduled_date->toDateString());
        $movementCounts = app(SalesFeeReportService::class)->stageMovementCounts($salesIds, $period['from']->startOfDay(), $period['to']->endOfDay());
        $newLeadCounts = $salesIds === [] ? collect() : SalesLead::query()->activeForLeadViews()
            ->whereIn('sales_user_id', $salesIds)
            ->whereDate('lead_date', '>=', $period['from']->toDateString())
            ->whereDate('lead_date', '<=', $period['to']->toDateString())
            ->selectRaw('sales_user_id, COUNT(*) AS total')
            ->groupBy('sales_user_id')
            ->pluck('total', 'sales_user_id');
        $staleCounts = $salesIds === [] ? collect() : $this->leadAttention->decorate(SalesLead::query()->whereIn('sales_user_id', $salesIds)->activeForLeadViews())
            ->get(['sales_user_id', 'lead_stage', 'gugur_at', 'utj_at', 'surveyed_at', 'met_at', 'contacted_at', 'current_status'])
            ->filter(fn (SalesLead $lead): bool => $lead->needs_attention && in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true))
            ->groupBy('sales_user_id')
            ->map(fn ($leads) => $leads->count());

        $rows = [];
        foreach ($sales as $salesUser) {
            $branchId = $salesUser->branch_id !== null ? (int) $salesUser->branch_id : null;
            $days = [];
            $submittedDays = 0;
            $totalMinutes = 0;
            for ($day = $period['from']->startOfDay(); $day->lte($period['to']->endOfDay()); $day = $day->addDay()) {
                $schedule = $scheduleFor($day, $branchId);
                if (! $schedule['requires_target']) {
                    continue;
                }
                $dayAgendas = $agendas->filter(fn (ContentItem $agenda): bool => (int) $agenda->owner_user_id === (int) $salesUser->id && $agenda->scheduled_date->toDateString() === $day->toDateString());
                $minutes = (int) $dayAgendas->sum(fn (ContentItem $agenda): int => $this->receiptService->effectiveMinutes($day, $agenda->start_time, $agenda->end_time, $branchId));
                $submission = $submissions->get($salesUser->id.'|'.$day->toDateString());
                $target = $submission ? (int) $submission->target_minutes : (int) $schedule['target_minutes'];
                $state = $submission === null ? 'none' : ($minutes >= $target ? 'done' : 'less');
                if ($submission !== null) {
                    $submittedDays++;
                }
                $totalMinutes += $minutes;
                $days[] = ['date' => $day->toDateString(), 'state' => $state, 'minutes' => $minutes, 'target_minutes' => $target, 'submitted' => $submission !== null];
            }
            $rows[] = [
                'id' => $salesUser->id,
                'name' => $salesUser->name,
                'coordinator_names' => $coordinatorNamesBySalesId[$salesUser->id] ?? (in_array((int) $salesUser->id, $directSalesIds, true) ? [$directLabel] : []),
                'branch_name' => $salesUser->branch?->name,
                'project_name' => $salesUser->resolved_project_name,
                'days' => $days,
                'submitted_days' => $submittedDays,
                'workdays' => count($days),
                'total_minutes' => $totalMinutes,
                'new_leads' => (int) ($newLeadCounts[$salesUser->id] ?? 0),
                'movement' => $movementCounts[$salesUser->id] ?? ['dihubungi' => 0, 'tatap_muka' => 0, 'survey' => 0, 'utj' => 0],
                'stale_count' => (int) ($staleCounts[$salesUser->id] ?? 0),
            ];
        }

        $workdays = 0;
        for ($day = $period['from']->startOfDay(); $day->lte($period['to']->endOfDay()); $day = $day->addDay()) {
            if ($scheduleFor($day, $actor->branch_id !== null ? (int) $actor->branch_id : null)['requires_target']) {
                $workdays++;
            }
        }

        return ['rows' => $rows, 'workdays' => $workdays];
    }
}
