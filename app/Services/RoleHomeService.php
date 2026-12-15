<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class RoleHomeService
{
    public function __construct(
        private readonly CoordinatorSalesMonitoringService $coordinatorMonitoring,
        private readonly SupervisorSalesMonitoringService $supervisorMonitoring,
        private readonly BranchManagerSalesPocketbookService $branchSummary,
        private readonly TeamDayMonitoringPresenter $presenter,
        private readonly TeamPerformanceService $performance,
        private readonly CoordinatorLeadTeamService $coordinatorTeams,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $role = match (true) {
            $user->hasPrimaryRole('sales_coordinator') => 'coordinator',
            $user->hasPrimaryRole('supervisor') => 'supervisor',
            $user->hasPrimaryRole('branch_manager') => 'branch_manager',
            default => null,
        };

        $base = [
            'role' => $role,
            'role_label' => match ($role) {
                'coordinator' => 'Koordinator',
                'supervisor' => 'SPV',
                'branch_manager' => 'BM',
                default => '',
            },
            'branch_name' => $user->branch?->name,
            'first_name' => Str::before($user->name, ' '),
            'greeting' => $this->greeting($today),
            'today_label' => $today->locale('id')->translatedFormat('l, j F Y'),
            'sales_count' => 0,
            'headline' => 'Tidak ada yang mendesak. Tim berjalan baik.',
            'book_label' => '',
            'book_url' => route('sales-pocketbook.index'),
            'tasks' => [],
            'queue' => ['count' => 0, 'detail' => '', 'url' => route('sales-leads.unowned-queue')],
            'summary' => ['rows' => [], 'detail_label' => '', 'detail_url' => route('sales-pocketbook.index')],
        ];

        return match ($role) {
            'coordinator' => array_merge($base, $this->coordinatorHome($user, $today)),
            'supervisor' => array_merge($base, $this->supervisorHome($user, $today)),
            'branch_manager' => array_merge($base, $this->branchManagerHome($user, $today)),
            default => $base,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function coordinatorHome(User $user, CarbonImmutable $today): array
    {
        if (! $this->coordinatorTeams->isCoordinator($user)) {
            return [
                'sales_count' => 0,
                'book_label' => 'Buka Buku Saku Tim',
                'book_url' => route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => $today->toDateString()]),
                'queue' => ['count' => $this->queueCount($user, null), 'detail' => 'Lead tanpa pemilik yang menunggu Anda bagikan.', 'url' => route('sales-leads.unowned-queue')],
                'summary' => ['rows' => [
                    ['label' => 'Hari kirim (minggu ini)', 'value' => 0],
                    ['label' => 'Lead baru', 'value' => 0],
                    ['label' => 'Naik ke Tatap muka', 'value' => 0],
                ], 'detail_label' => 'Rincian di tab Laporan', 'detail_url' => route('sales-pocketbook.index', ['tab' => 'report', 'period' => 'week'])],
            ];
        }

        $workspace = $this->coordinatorMonitoring->todayWorkspace($user, $today);
        /** @var Collection<int, User> $salesUsers */
        $salesUsers = $workspace['cards']->map(fn (array $card): User => $card['sales'])->values();
        $groups = $this->coordinatorMonitoring->teamGroupsFor($user, []);
        $dayBoard = $this->presenter->present($user, $groups, $today, ['monitor_status' => 'all']);

        return $this->teamHome($user, $today, $salesUsers, $dayBoard, isSupervisor: false);
    }

    /**
     * @return array<string, mixed>
     */
    private function supervisorHome(User $user, CarbonImmutable $today): array
    {
        $filters = ['view' => 'harian', 'period' => 'today', 'monitor_date' => $today->toDateString()];
        $resolved = $this->supervisorMonitoring->resolve($user, $filters);
        /** @var Collection<int, User> $salesUsers */
        $salesUsers = $resolved['salesUsers'];
        $dayBoard = $this->presenter->present($user, $this->supervisorMonitoring->teamGroupsFor($user, $filters), $today, ['monitor_status' => 'all']);

        $home = $this->teamHome($user, $today, $salesUsers, $dayBoard, isSupervisor: true);

        $lastWeek = $this->performance->forSales($salesUsers, $this->weekPeriod($today, -1), $user);
        $rows = collect($lastWeek['rows']);
        $neverSubmitted = $rows->filter(fn (array $row): bool => (int) $row['submitted_days'] === 0 && (int) $row['total_minutes'] > 0)->values();
        if ($neverSubmitted->isNotEmpty()) {
            $first = $neverSubmitted->first();
            $home['tasks'][] = [
                'tone' => 'gray',
                'count' => $neverSubmitted->count(),
                'title' => 'Isi agenda tapi tidak pernah kirim',
                'detail' => collect($neverSubmitted)->take(3)->pluck('name')->implode(', ').' — minggu lalu',
                'label' => 'Lihat '.Str::before($first['name'], ' '),
                'url' => route('sales-pocketbook.index', ['view' => 'kinerja', 'detail_sales_id' => $first['id'], 'detail_tab' => 'ringkasan']),
            ];
        }

        $directCount = collect($resolved['salesUsers'])->filter(fn (User $sales): bool => $sales->supervisor_user_id !== null && (int) $sales->supervisor_user_id === (int) $user->id && ! $this->hasCoordinatorName($resolved, $sales))->count();
        $home['summary'] = [
            'rows' => [
                ['label' => 'Hari kirim (minggu lalu)', 'value' => $rows->sum('submitted_days')],
                ['label' => 'Lead baru', 'value' => $rows->sum('new_leads')],
                ['label' => 'UTJ', 'value' => $rows->sum(fn (array $row): int => (int) ($row['movement']['utj'] ?? 0))],
            ],
            'detail_label' => 'Rincian di tab Kinerja',
            'detail_url' => route('sales-pocketbook.index', ['view' => 'kinerja', 'period' => 'last_week']),
        ];
        if ($directCount > 0) {
            $home['headline'] .= ' '.$directCount.' sales tanpa koordinator — Anda yang mengingatkan.';
        }

        return $home;
    }

    /**
     * @return array<string, mixed>
     */
    private function branchManagerHome(User $user, CarbonImmutable $today): array
    {
        $scope = $this->supervisorMonitoring->scope($user);
        $dayBoard = $this->bmDayBoard($user, $today);
        $summary = $this->branchSummary->build($user, $scope, null, $dayBoard);
        $branch = $summary['branch'];
        $decisions = array_slice($summary['decisions'], 0, 4);
        $leadCount = (int) $branch['lead_count'];
        $utjCount = (int) $branch['utj_count'];

        $tasks = collect($decisions)->map(function (array $decision) use ($decisions): array {
            $text = trim(($decision['title'] ?? '').' '.($decision['detail'] ?? ''));

            return [
                'tone' => ($decision['tone'] ?? 'amber') === 'red' ? 'red' : 'amber',
                'count' => preg_match('/(\d+)/', $text, $m) ? (int) $m[1] : count($decisions),
                'title' => $decision['title'],
                'detail' => $decision['detail'] ?? ($decision['tag'] ?? ''),
                'label' => $decision['label'],
                'url' => $decision['url'],
            ];
        })->values()->all();

        $salesCount = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group): Collection => $group['rows'])->count();

        return [
            'sales_count' => $salesCount,
            'headline' => $decisions === [] ? 'Tidak ada yang mendesak di cabang hari ini.' : 'Ada '.count($decisions).' hal yang perlu keputusan Anda hari ini.',
            'book_label' => 'Buka Buku Saku Cabang',
            'book_url' => route('sales-pocketbook.index', ['tab' => 'summary']),
            'tasks' => $this->sortTasks($tasks),
            'queue' => [
                'count' => $this->queueCount($user, $scope),
                'detail' => 'Lead tanpa pemilik menunggu di wilayah cabang Anda.',
                'url' => route('sales-leads.unowned-queue'),
            ],
            'summary' => [
                'rows' => [
                    ['label' => 'Lead bulan ini', 'value' => $leadCount],
                    ['label' => 'Rasio Lead → UTJ', 'value' => $leadCount > 0 ? round($utjCount / $leadCount * 100).'%' : '—'],
                    ['label' => 'Disiplin rencana', 'value' => $branch['plans_total'] > 0 ? $branch['plans_submitted'].'/'.$branch['plans_total'] : '—'],
                ],
                'detail_label' => 'Rincian di tab Ringkasan',
                'detail_url' => route('sales-pocketbook.index', ['tab' => 'summary']),
            ],
        ];
    }

    /**
     * @param  Collection<int, User>  $salesUsers
     * @param  array<string, mixed>  $dayBoard
     * @return array<string, mixed>
     */
    private function teamHome(User $user, CarbonImmutable $today, Collection $salesUsers, array $dayBoard, bool $isSupervisor): array
    {
        $rows = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group): Collection => $group['rows']);
        $belumKirim = $rows->filter(fn (array $row): bool => ($row['status'] ?? null) === 'Belum kirim')->values();
        $staleLeads = collect($dayBoard['attention']['stale_leads'] ?? []);
        $salesById = $salesUsers->keyBy('id');
        $topStaleSales = $staleLeads->groupBy('sales_user_id')->map->count()->sortDesc()->take(2);
        $topStaleNames = $topStaleSales->keys()->map(fn ($id): string => (string) ($salesById->get($id)?->name ?? ''))->filter()->implode(', ');

        $yesterdayIncomplete = $this->yesterdayIncomplete($salesUsers, $today);
        $pendingChangeRequests = $this->pendingChangeRequests($user, $salesUsers);
        $firstPending = $pendingChangeRequests->first();

        $tasks = [];
        if ($belumKirim->isNotEmpty()) {
            $tasks[] = [
                'tone' => 'red',
                'count' => $belumKirim->count(),
                'title' => 'Sales belum kirim rencana hari ini',
                'detail' => $belumKirim->take(3)->pluck('name')->implode(', '),
                'label' => 'Ingatkan',
                'url' => $isSupervisor
                    ? route('sales-pocketbook.index', ['view' => 'harian', 'monitor_date' => $today->toDateString()])
                    : route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => $today->toDateString()]),
            ];
        }
        if ($staleLeads->isNotEmpty()) {
            $topStaleId = $topStaleSales->keys()->first();
            $tasks[] = [
                'tone' => 'red',
                'count' => $staleLeads->count(),
                'title' => 'Lead Tatap muka/Survey tanpa kabar',
                'detail' => $topStaleNames,
                'label' => 'Lihat lead',
                'url' => $isSupervisor && $topStaleId !== null
                    ? route('sales-pocketbook.index', ['view' => 'kinerja', 'detail_sales_id' => $topStaleId, 'detail_tab' => 'lead', 'lead_stage' => 'tanpa_kabar'])
                    : route('sales-pocketbook.index', ['tab' => 'lead', 'lead_chip' => 'attention']),
            ];
        }
        if ($yesterdayIncomplete['count'] > 0) {
            $tasks[] = [
                'tone' => 'amber',
                'count' => $yesterdayIncomplete['count'],
                'title' => 'Kegiatan kemarin belum ada hasil/foto',
                'detail' => $yesterdayIncomplete['names'],
                'label' => 'Lihat hari ini',
                'url' => $isSupervisor
                    ? route('sales-pocketbook.index', ['view' => 'harian', 'monitor_date' => $today->subDay()->toDateString()])
                    : route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => $today->subDay()->toDateString()]),
            ];
        }
        if ($pendingChangeRequests->isNotEmpty()) {
            $tasks[] = [
                'tone' => 'amber',
                'count' => $pendingChangeRequests->count(),
                'title' => 'Permintaan ubah belum ditanggapi',
                'detail' => $pendingChangeRequests->take(2)->pluck('agenda_title')->implode(', '),
                'label' => 'Lihat perubahan',
                'url' => $firstPending !== null
                    ? route('sales-pocketbook.index', $isSupervisor
                        ? ['view' => 'harian', 'monitor_date' => $firstPending['date'], 'detail_sales_id' => $firstPending['sales_id'], 'detail_tab' => 'ringkasan']
                        : ['tab' => 'today', 'monitor_date' => $firstPending['date'], 'detail_sales_id' => $firstPending['sales_id']])
                    : route('sales-pocketbook.index'),
            ];
        }

        if ($isSupervisor) {
            $summary = ['rows' => [
                ['label' => 'Hari kirim (minggu lalu)', 'value' => 0],
                ['label' => 'Lead baru', 'value' => 0],
                ['label' => 'UTJ', 'value' => 0],
            ], 'detail_label' => 'Rincian di tab Kinerja', 'detail_url' => route('sales-pocketbook.index', ['view' => 'kinerja', 'period' => 'last_week'])];
            $headline = $this->teamHeadline($belumKirim->count(), $staleLeads->count());
            $queueScope = $this->supervisorMonitoring->scope($user);
        } else {
            $week = $this->performance->forSales($salesUsers, $this->weekPeriod($today, 0), $user);
            $rowsWeek = collect($week['rows']);
            $summary = [
                'rows' => [
                    ['label' => 'Hari kirim (minggu ini)', 'value' => $rowsWeek->sum('submitted_days')],
                    ['label' => 'Lead baru', 'value' => $rowsWeek->sum('new_leads')],
                    ['label' => 'Naik ke Tatap muka', 'value' => $rowsWeek->sum(fn (array $row): int => (int) ($row['movement']['tatap_muka'] ?? 0))],
                ],
                'detail_label' => 'Rincian di tab Laporan',
                'detail_url' => route('sales-pocketbook.index', ['tab' => 'report', 'period' => 'week']),
            ];
            $headline = $this->teamHeadline($belumKirim->count(), $staleLeads->count());
            $queueScope = null;
        }

        return [
            'sales_count' => $salesUsers->count(),
            'headline' => $headline,
            'book_label' => $isSupervisor ? 'Buka Monitoring Tim' : 'Buka Buku Saku Tim',
            'book_url' => $isSupervisor
                ? route('sales-pocketbook.index', ['view' => 'harian', 'monitor_date' => $today->toDateString()])
                : route('sales-pocketbook.index', ['tab' => 'today', 'monitor_date' => $today->toDateString()]),
            'tasks' => $this->sortTasks($tasks),
            'queue' => [
                'count' => $isSupervisor ? $this->queueCount($user, $queueScope) : $this->queueCount($user, null),
                'detail' => $isSupervisor ? 'Lead tanpa pemilik menunggu di wilayah Anda.' : 'Lead tanpa pemilik yang menunggu Anda bagikan.',
                'url' => route('sales-leads.unowned-queue'),
            ],
            'summary' => $summary,
        ];
    }

    private function teamHeadline(int $belumKirim, int $stale): string
    {
        if ($belumKirim > 0) {
            return $belumKirim.' sales belum mengirim rencana hari ini.';
        }
        if ($stale > 0) {
            return $stale.' lead Tatap muka/Survey tanpa kabar.';
        }

        return 'Tidak ada yang mendesak. Tim berjalan baik.';
    }

    /**
     * @param  Collection<int, User>  $salesUsers
     * @return array{count:int,names:string}
     */
    private function yesterdayIncomplete(Collection $salesUsers, CarbonImmutable $today): array
    {
        $ids = $salesUsers->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return ['count' => 0, 'names' => ''];
        }

        $items = ContentItem::query()
            ->with('owner:id,name')
            ->whereIn('owner_user_id', $ids)
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->whereDate('scheduled_date', $today->subDay()->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $inner): Builder => $inner->whereNull('activity_result')->orWhere('activity_result', ''))
                ->orWhereDoesntHave('evidence', fn (Builder $evidence): Builder => $evidence->whereNull('purged_at')))
            ->get();

        return [
            'count' => $items->count(),
            'names' => $items->pluck('owner.name')->filter()->unique()->take(3)->implode(', '),
        ];
    }

    /**
     * @param  Collection<int, User>  $salesUsers
     * @return Collection<int, array{sales_id:int,date:?string,agenda_title:string}>
     */
    private function pendingChangeRequests(User $actor, Collection $salesUsers): Collection
    {
        $ids = $salesUsers->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return collect();
        }

        $notifications = UserNotification::query()
            ->whereIn('user_id', $ids)
            ->where('type', CoordinatorReminderBandService::TYPE_CHANGE_REQUEST)
            ->where('actor_user_id', $actor->id)
            ->latest('created_at')->get();

        $pending = collect();
        foreach ($notifications as $notification) {
            $agendaId = (int) (($notification->data['agenda_id'] ?? 0));
            if ($agendaId <= 0) {
                continue;
            }
            $agenda = ContentItem::query()->whereKey($agendaId)->where('owner_user_id', $notification->user_id)->first();
            if ($agenda === null || ($notification->created_at !== null && $agenda->updated_at?->gt($notification->created_at))) {
                continue;
            }
            $pending->push([
                'sales_id' => (int) $notification->user_id,
                'date' => $agenda->scheduled_date?->toDateString(),
                'agenda_title' => $agenda->title,
            ]);
        }

        return $pending;
    }

    /**
     * @param  array{branch_ids:array<int,int>,project_ids:array<int,int>}|null  $scope
     */
    private function queueCount(User $user, ?array $scope): int
    {
        $query = SalesLeadUnownedQueue::query()->where('status', 'open');

        if ($user->hasPrimaryRole('sales_coordinator')) {
            return $query->where('queue_coordinator_user_id', $user->id)->count();
        }

        if ($scope === null) {
            return $query->count();
        }

        return $query->whereHas('lead', fn (Builder $lead): Builder => $lead
            ->whereIn('branch_id', $scope['branch_ids'])
            ->when($scope['project_ids'] !== [], fn (Builder $inner): Builder => $inner->whereIn('project_id', $scope['project_ids'])))->count();
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function hasCoordinatorName(array $resolved, User $sales): bool
    {
        $names = $resolved['coordinatorNamesBySalesId'][$sales->id] ?? [];

        return collect($names)->contains(fn (string $name): bool => $name !== '' && $name !== SupervisorSalesMonitoringService::DIRECT_COORDINATOR_LABEL);
    }

    /**
     * @return array<string, mixed>
     */
    private function bmDayBoard(User $user, CarbonImmutable $today): array
    {
        $filters = ['view' => 'harian', 'period' => 'today', 'monitor_date' => $today->toDateString()];
        $resolved = $this->supervisorMonitoring->resolve($user, $filters);
        $visibleIds = collect($resolved['salesUsers'])->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $groups = collect($this->supervisorMonitoring->teamGroupsFor($user, $filters))
            ->map(fn (array $group): array => [...$group, 'sales' => $group['sales']->whereIn('id', $visibleIds)->values()])
            ->filter(fn (array $group): bool => $group['sales']->isNotEmpty())
            ->values()->all();

        return $this->presenter->present($user, $groups, $today, [...$filters, 'monitor_status' => 'all']);
    }

    /**
     * @return array{from:CarbonImmutable,to:CarbonImmutable,key:string}
     */
    private function weekPeriod(CarbonImmutable $today, int $offsetWeeks): array
    {
        $base = $offsetWeeks === 0 ? $today : $today->addWeeks($offsetWeeks);

        return [
            'from' => $base->startOfWeek(),
            'to' => $base->endOfWeek(),
            'key' => $offsetWeeks === 0 ? 'week' : 'last_week',
        ];
    }

    private function greeting(CarbonImmutable $today): string
    {
        $hour = $today->hour;

        return $hour < 11 ? 'Pagi' : ($hour < 15 ? 'Siang' : 'Sore');
    }

    /**
     * @param  array<int, array<string, mixed>>  $tasks
     * @return array<int, array<string, mixed>>
     */
    private function sortTasks(array $tasks): array
    {
        $rank = ['red' => 0, 'amber' => 1, 'gray' => 2];

        return collect($tasks)
            ->map(fn (array $task, int $index): array => [...$task, '_order' => $index])
            ->sortBy(fn (array $task): array => [$rank[$task['tone'] ?? 'gray'] ?? 2, $task['_order']])
            ->map(fn (array $task): array => array_diff_key($task, ['_order' => true]))
            ->values()->all();
    }
}
