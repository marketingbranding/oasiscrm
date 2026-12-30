@extends('layouts.crm')

@section('title', 'Monitoring Tim - Buku Saku Sales')

@section('content')
@php
    $query = fn (array $changes = []) => array_filter(array_merge(request()->only(['view', 'period', 'date_from', 'date_to', 'branch_id', 'coordinator_id', 'sales_id', 'detail_sales_id', 'detail_tab', 'lead_stage', 'lead_q', 'monitor_date', 'monitor_status']), $changes), fn ($value) => filled($value));
    $syncLabels = ['pending_create' => 'Belum Sync', 'synced' => 'Tersinkron', 'pending_update' => 'Perlu Sync Ulang', 'sync_failed' => 'Sync Gagal'];
    $monitorDate = $dayBoard['date'];
    $todayJakarta = \Carbon\CarbonImmutable::today(config('app.timezone'));
    $isMonitorToday = $monitorDate->isSameDay($todayJakarta);
    $nowMinutes = (int) $dayBoard['now']->hour * 60 + (int) $dayBoard['now']->minute;
    $nowLeft = max(0, min(100, (($nowMinutes - 420) / 720) * 100));
    $fmtHours = static fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
    $fmtClock = static fn (int $minutes): string => sprintf('%02d.%02d', intdiv($minutes, 60), $minutes % 60);
    $toMinutes = static fn (?string $time): int => ((int) substr((string) $time, 0, 2)) * 60 + ((int) substr((string) $time, 3, 2));
    $rulerBlock = static function ($agenda) use ($toMinutes): ?array {
        if (blank($agenda->start_time) || blank($agenda->end_time)) {
            return null;
        }
        $start = max(420, $toMinutes($agenda->start_time));
        $end = min(1140, $toMinutes($agenda->end_time));
        if ($end <= $start) {
            return null;
        }

        return ['left' => ($start - 420) / 720 * 100, 'width' => max(2, ($end - $start) / 720 * 100)];
    };
    $detailSalesId = $filters['detail_sales_id'] ?? $filters['sales_id'] ?? null;
    $detailCloseUrl = route('sales-pocketbook.index', $query(['detail_sales_id' => null, 'detail_tab' => null, 'lead_stage' => null, 'lead_q' => null, 'lead_page' => null]));
    $salesRowById = collect($salesRows)->keyBy('id');
    $rowsAll = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']->map(fn (array $row) => [$row, $group]));
    $rowsOnly = $rowsAll->map(fn (array $pair) => $pair[0]);
    $viewMode = $filters['view'] ?? 'harian';
    $breakStart = $rowsOnly->firstWhere('break_start', fn ($value) => filled($value))['break_start'] ?? null;
    $breakEnd = $rowsOnly->firstWhere('break_end', fn ($value) => filled($value))['break_end'] ?? null;
    $breakLabel = $breakStart && $breakEnd ? str_replace(':', '.', substr((string) $breakStart, 0, 5)).'–'.str_replace(':', '.', substr((string) $breakEnd, 0, 5)) : null;
    $selectedSalesPair = $detailSalesId ? $rowsAll->first(fn (array $pair): bool => (int) $pair[0]['id'] === (int) $detailSalesId) : null;
    $selectedSalesRow = $selectedSalesPair[0] ?? null;
    $selectedSalesUser = $selectedSalesRow['sales'] ?? null;
    $selectedPhone = $selectedSalesUser ? (preg_replace('/\D+/', '', (string) ($selectedSalesUser->phone ?? '')) ?: '') : '';
    $selectedWaPhone = str_starts_with($selectedPhone, '0') ? '62'.substr($selectedPhone, 1) : $selectedPhone;
    $staleFollowupLeads = ($dayBoard['attention']['stale_leads'] ?? collect())->filter(fn ($lead) => in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true));
    $staleFollowupBySales = $staleFollowupLeads->groupBy('sales_user_id')->map(fn ($leads) => ['name' => $leads->first()->sales?->name ?? 'Sales', 'count' => $leads->count()])->sortByDesc('count')->values();
    $missingResultRows = collect($attention['missing_result'] ?? []);
    $moreSuffix = static fn (int $count): string => $count > 3 ? ' +'.($count - 3).' lainnya' : '';
    $perfRows = collect($performanceRows ?? []);
    $perfTotals = [
        'submitted_days' => $perfRows->sum('submitted_days'),
        'workdays' => $perfRows->sum('workdays'),
        'total_minutes' => $perfRows->sum('total_minutes'),
        'new_leads' => $perfRows->sum('new_leads'),
        'dihubungi' => $perfRows->sum(fn ($row) => $row['movement']['dihubungi'] ?? 0),
        'tatap_muka' => $perfRows->sum(fn ($row) => $row['movement']['tatap_muka'] ?? 0),
        'survey' => $perfRows->sum(fn ($row) => $row['movement']['survey'] ?? 0),
        'utj' => $perfRows->sum(fn ($row) => $row['movement']['utj'] ?? 0),
        'stale' => $perfRows->sum('stale_count'),
    ];
    $periodRangeLabel = \Carbon\CarbonImmutable::parse($period['from'])->locale('id')->translatedFormat('l d').' – '.\Carbon\CarbonImmutable::parse($period['to'])->locale('id')->translatedFormat('l d M Y');
    $detailLeadTotal = (int) array_sum($selectedSalesStageCounts ?? []);
@endphp
<div class="spv-mon-page space-y-4 {{ $detailSalesId ? 'has-sales-detail' : '' }}" x-data="{ rangeOpen: false, filterSheetOpen: false, downloadOpen: false }">
    @include('crm.sales-pocketbook.partials.attendance-recap-link')
    @if($teamMonitoring)<div class="tema-tinta-monitoring-wrapper">@include('crm.sales-pocketbook.partials.tema-tinta-monitoring-tim', ['teamMonitoring' => $teamMonitoring])</div>@endif

    <x-crm.page-header variant="canonical" class="spv-mon-header" eyebrow="Buku Saku Sales, hanya lihat" title="Monitoring tim">
        <x-slot:actions>
            <form method="GET" class="spv-mon-coordinator-form" action="{{ route('sales-pocketbook.index') }}">
                @foreach(['view' => $viewMode, 'period' => $filters['period'] ?? null, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null, 'monitor_date' => $monitorDate->toDateString(), 'sales_id' => $filters['sales_id'] ?? null, 'detail_sales_id' => $filters['detail_sales_id'] ?? null] as $hiddenName => $hiddenValue)
                    @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
                @endforeach
                <label><span class="sr-only">Koordinator</span>
                    <select name="coordinator_id" aria-label="Koordinator" onchange="this.form.submit()">
                        <option value="">Semua koordinator</option>
                        @if($directCoordinatorLabel && collect($salesRows)->contains(fn ($row) => in_array($directCoordinatorLabel, $row->coordinator_names, true)))<option value="direct" @selected(($filters['coordinator_id'] ?? null) === 'direct')>{{ $directCoordinatorLabel }}</option>@endif
                        @foreach ($coordinators as $coordinator)<option value="{{ $coordinator->id }}" @selected((string) ($filters['coordinator_id'] ?? '') === (string) $coordinator->id)>{{ $coordinator->name }}</option>@endforeach
                    </select>
                </label>
            </form>
            @if($canExport)
                <div class="spv-download-menu">
                    <button type="button" class="spv-mon-export-btn" @click="downloadOpen = !downloadOpen" :aria-expanded="downloadOpen" aria-haspopup="menu">Unduh</button>
                    <div class="spv-download-menu-panel" x-show="downloadOpen" x-cloak @click.outside="downloadOpen = false" @keydown.escape.window="downloadOpen = false" role="menu">
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.agenda-export', $query()) }}" role="menuitem">Unduh aktivitas</a>
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.lead-export', $query()) }}" role="menuitem">Unduh lead</a>
                    </div>
                </div>
            @endif
        </x-slot:actions>
    </x-crm.page-header>

    <div class="spv-tabs-row">
        <nav class="spv-main-tabs" aria-label="Tab monitoring tim">
            <a href="{{ route('sales-pocketbook.index', $query(['view' => 'harian'])) }}" class="{{ $viewMode === 'harian' ? 'is-active' : '' }}">Rencana harian</a>
            <a href="{{ route('sales-pocketbook.index', $query(['view' => 'kinerja'])) }}" class="{{ $viewMode === 'kinerja' ? 'is-active' : '' }}">Kinerja periode</a>
        </nav>
        <p class="spv-tabs-sentence">{{ $viewMode === 'kinerja' ? 'Seberapa disiplin rencana terkirim dan lead bergerak selama periode terpilih.' : $dayBoard['summary'] }}</p>
    </div>

    @if($viewMode === 'harian')
        <div class="spv-date-bar">
            <div class="spv-date-nav">
                <a href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $monitorDate->subDay()->toDateString(), 'view' => 'harian'])) }}" aria-label="Hari sebelumnya">‹</a>
                @include('crm.sales-pocketbook.partials.team-date-picker', [
                    'calendar' => $calendar,
                    'selectedDate' => $monitorDate,
                    'open' => $calendarOpen ?? false,
                    'dateParam' => 'monitor_date',
                    'query' => fn (array $changes = []) => route('sales-pocketbook.index', $query($changes)),
                ])
                <a href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $monitorDate->addDay()->toDateString(), 'view' => 'harian'])) }}" aria-label="Hari berikutnya">›</a>
                <a class="spv-date-today {{ $monitorDate->isSameDay($todayJakarta) ? 'is-today' : '' }}" href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $todayJakarta->toDateString(), 'view' => 'harian'])) }}">Hari ini</a>
            </div>
            <p class="spv-date-meta">Diperbarui {{ $dayBoard['now']->format('H.i') }} · Target hari ini {{ $dayBoard['target_label'] }}</p>
        </div>

        @include('crm.sales-pocketbook.partials.team-day-numbers', ['dayBoard' => $dayBoard])

        <div class="spv-day-main">
            @include('crm.sales-pocketbook.partials.team-day-board', [
                'dayBoard' => $dayBoard,
                'query' => $query,
                'detailSalesId' => $detailSalesId,
                'mode' => 'spv',
                'actionSalesIds' => $fallbackSalesIds ?? [],
            ])

            <aside class="spv-day-attention" aria-label="Yang perlu ditindaklanjuti">
                <h2>Yang perlu ditindaklanjuti</h2>
                @php($belumKirimRows = $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values())
                @php($kurangRows = $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values())
                @if($belumKirimRows->isEmpty() && $kurangRows->isEmpty() && $staleFollowupBySales->isEmpty() && $missingResultRows->isEmpty())
                    <p class="spv-attention-safe">Semua aman hari ini.</p>
                @else
                    @if($belumKirimRows->isNotEmpty())
                        @php($belumKirimAllowed = $belumKirimRows->whereIn('id', $fallbackSalesIds ?? [])->values())
                        <div class="spv-attention-item is-red">
                            <strong>Ingatkan kirim rencana</strong><span>{{ $belumKirimRows->take(3)->pluck('name')->implode(', ') }}{{ $moreSuffix($belumKirimRows->count()) }}</span>
                            @if($belumKirimAllowed->isNotEmpty())
                                <button type="button" @click="$dispatch('team-remind', { ids: @js($belumKirimAllowed->pluck('id')->values()), reason: 'plan' })">Ingatkan {{ $belumKirimAllowed->count() }} sales</button>
                            @endif
                        </div>
                    @endif
                    @if($kurangRows->isNotEmpty())
                        <div class="spv-attention-item is-amber"><strong>Rencana kurang dari target</strong><span>{{ $kurangRows->take(3)->map(fn (array $row) => $row['name'].' ('.substr($row['status'], 7).')')->implode(', ') }}{{ $moreSuffix($kurangRows->count()) }}</span></div>
                    @endif
                    @if($staleFollowupBySales->isNotEmpty())
                        <div class="spv-attention-item is-red"><strong>Lead Tatap muka/Survey tanpa kabar</strong><span>{{ $staleFollowupBySales->take(3)->map(fn ($item) => $item['name'].' '.$item['count'])->implode(', ') }}{{ $moreSuffix($staleFollowupBySales->count()) }}</span></div>
                    @endif
                    @if($missingResultRows->isNotEmpty())
                        <div class="spv-attention-item is-amber"><strong>{{ $missingResultRows->sum('missing_result') }} kegiatan tanpa hasil</strong><span>{{ $missingResultRows->take(3)->map(fn ($row) => $row->name.': '.$row->missing_result)->implode(', ') }}{{ $moreSuffix($missingResultRows->count()) }}</span></div>
                    @endif
                @endif
            </aside>
        </div>
    @else
        <div class="spv-period-bar">
            <nav class="spv-period-segments" aria-label="Periode kinerja">
                @foreach (['week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'month' => 'Bulan ini'] as $value => $label)
                    <a href="{{ route('sales-pocketbook.index', $query(['period' => $value, 'date_from' => null, 'date_to' => null, 'view' => 'kinerja'])) }}" class="{{ ($filters['period'] ?? 'week') === $value ? 'is-active' : '' }}">{{ $label }}</a>
                @endforeach
                <button type="button" class="{{ ($filters['period'] ?? '') === 'custom' ? 'is-active' : '' }}" @click="rangeOpen = !rangeOpen" :aria-expanded="rangeOpen">Rentang</button>
            </nav>
            <strong class="spv-period-label">{{ $periodRangeLabel }}</strong>
            <p class="spv-period-workdays">Hari kerja dalam periode: {{ $performanceWorkdays }}</p>
        </div>
        <form method="GET" class="spv-range-form" action="{{ route('sales-pocketbook.index') }}" x-show="rangeOpen" x-cloak @keydown.escape.window="rangeOpen = false">
            <input type="hidden" name="view" value="kinerja">
            <input type="hidden" name="period" value="custom">
            @foreach(['coordinator_id' => $filters['coordinator_id'] ?? null, 'sales_id' => $filters['sales_id'] ?? null, 'monitor_date' => $monitorDate->toDateString()] as $hiddenName => $hiddenValue)
                @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
            @endforeach
            <x-crm.field label="Dari" for="spv-perf-from"><x-crm.date-field id="spv-perf-from" name="date_from" :value="$filters['date_from']" /></x-crm.field>
            <x-crm.field label="Sampai" for="spv-perf-to"><x-crm.date-field id="spv-perf-to" name="date_to" :value="$filters['date_to']" /></x-crm.field>
            <button type="submit" class="spv-range-submit">Tampilkan</button>
        </form>

        @include('crm.sales-pocketbook.partials.team-performance-table', [
            'perfRows' => $perfRows,
            'perfTotals' => $perfTotals,
            'fmtHours' => $fmtHours,
            'query' => $query,
            'detailSalesId' => $detailSalesId,
            'subtextSource' => 'coordinator',
        ])
    @endif

    <div id="spv-detail-root">@include('crm.sales-pocketbook.partials.supervisor-sales-panel')</div>

    <div class="spv-filter-sheet-backdrop" x-show="filterSheetOpen" x-cloak @click.self="filterSheetOpen = false" @keydown.escape.window="filterSheetOpen = false">
        <form method="GET" class="spv-filter-sheet" action="{{ route('sales-pocketbook.index') }}">
            <div class="spv-filter-sheet-heading"><h3>Saring</h3><button type="button" @click="filterSheetOpen = false" aria-label="Tutup saringan">✕</button></div>
            @foreach(['view' => $viewMode, 'period' => $filters['period'] ?? null, 'monitor_date' => $monitorDate->toDateString(), 'detail_sales_id' => $filters['detail_sales_id'] ?? null] as $hiddenName => $hiddenValue)
                @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
            @endforeach
            <label><span>Koordinator</span>
                <select name="coordinator_id"><option value="">Semua koordinator</option>@foreach ($coordinators as $coordinator)<option value="{{ $coordinator->id }}" @selected((string) ($filters['coordinator_id'] ?? '') === (string) $coordinator->id)>{{ $coordinator->name }}</option>@endforeach</select>
            </label>
            <label><span>Sales</span>
                <select name="sales_id"><option value="">Semua sales</option>@foreach ($salesUsers as $sales)<option value="{{ $sales->id }}" @selected((int) ($filters['sales_id'] ?? 0) === (int) $sales->id)>{{ $sales->name }}</option>@endforeach</select>
            </label>
            <x-crm.field label="Dari" for="spv-sheet-from"><x-crm.date-field id="spv-sheet-from" name="date_from" :value="$filters['date_from'] ?? ''" /></x-crm.field>
            <x-crm.field label="Sampai" for="spv-sheet-to"><x-crm.date-field id="spv-sheet-to" name="date_to" :value="$filters['date_to'] ?? ''" /></x-crm.field>
            <input type="hidden" name="period" value="{{ filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null) ? 'custom' : ($filters['period'] ?? 'today') }}">
            <button type="submit" class="spv-filter-sheet-submit">Tampilkan</button>
        </form>
    </div>

    @include('crm.sales-pocketbook.partials.team-action-sheets', [
        'salesUsers' => $actionSalesUsers,
        'canCreateActivity' => $actionSalesUsers->isNotEmpty(),
        'monitorDateValue' => $monitorDateValue,
    ])
</div>
@endsection
