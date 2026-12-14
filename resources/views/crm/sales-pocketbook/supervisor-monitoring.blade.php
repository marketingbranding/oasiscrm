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
                <strong class="spv-date-full">{{ $monitorDate->locale('id')->translatedFormat('l, d F Y') }}</strong>
                <strong class="spv-date-short">{{ $monitorDate->locale('id')->translatedFormat('D, d M') }}</strong>
                <a href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $monitorDate->addDay()->toDateString(), 'view' => 'harian'])) }}" aria-label="Hari berikutnya">›</a>
                <a class="spv-date-today {{ $monitorDate->isSameDay($todayJakarta) ? 'is-today' : '' }}" href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $todayJakarta->toDateString(), 'view' => 'harian'])) }}">Hari ini</a>
            </div>
            <p class="spv-date-meta">Diperbarui {{ $dayBoard['now']->format('H.i') }} · Target hari ini {{ $dayBoard['target_label'] }}</p>
        </div>

        <section class="spv-day-numbers" aria-label="Ringkasan rencana hari ini">
            @foreach([
                ['key' => 'belum', 'label' => 'belum kirim rencana', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values()],
                ['key' => 'kurang', 'label' => 'kirim, kurang dari target', 'rows' => $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values()],
                ['key' => 'tercapai', 'label' => 'kirim, target tercapai', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Tercapai')->values()],
            ] as $numberBox)
                <div class="spv-day-number is-{{ $numberBox['key'] }}">
                    <strong>{{ $numberBox['rows']->count() }}</strong>
                    <span>{{ $numberBox['label'] }}</span>
                    <small>{{ $numberBox['rows']->take(3)->pluck('name')->implode(', ') }}{{ $moreSuffix($numberBox['rows']->count()) }}</small>
                </div>
            @endforeach
        </section>

        <div class="spv-day-main">
            <div class="spv-day-groups">
                @foreach([
                    ['key' => 'belum', 'title' => 'Belum kirim rencana', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values()],
                    ['key' => 'kurang', 'title' => 'Kirim, kurang dari '.$dayBoard['target_label'], 'rows' => $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values()],
                    ['key' => 'tercapai', 'title' => 'Kirim, target tercapai', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Tercapai')->values()],
                    ['key' => 'bebas', 'title' => 'Hari bebas', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Hari bebas')->values()],
                ] as $groupBox)
                    @if($groupBox['key'] !== 'bebas' || $groupBox['rows']->isNotEmpty())
                        <section class="spv-day-group is-{{ $groupBox['key'] }}" aria-label="{{ $groupBox['title'] }}">
                            <h2>{{ $groupBox['title'] }}</h2>
                            <div class="spv-ruler-head spv-day-ruler-head"><span></span><span class="spv-ruler-head-scale">@foreach(range(7, 19, 2) as $hour)<span style="left:{{ (($hour - 7) / 12) * 100 }}%">{{ sprintf('%02d', $hour) }}</span>@endforeach</span><span class="spv-ruler-head-meta"></span></div>
                            @if($groupBox['rows']->isEmpty())
                                <p class="spv-day-group-empty">Tidak ada</p>
                            @else
                                <ol class="spv-day-rows">
                                    @foreach($groupBox['rows'] as $row)
                                        @php($groupForRow = $rowsAll->firstWhere('id', $row['id'])[1] ?? null)
                                        @php($rowUrl = route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id'], 'detail_tab' => 'ringkasan', 'view' => 'harian'])))
                                        <li class="spv-day-row {{ (int) ($detailSalesId ?? 0) === (int) $row['id'] ? 'is-selected' : '' }}">
                                            <a class="spv-day-row-main" href="{{ $rowUrl }}">
                                                <span class="spv-day-row-name"><strong>{{ $row['name'] }}</strong><small>{{ \Illuminate\Support\Str::after($groupForRow['title'] ?? '', 'Tim ') }}</small></span>
                                                <span class="spv-ruler">
                                                    @if(filled($row['break_start'] ?? null) && filled($row['break_end'] ?? null))<span class="spv-ruler-break" style="left:{{ max(0, min(100, ($toMinutes($row['break_start']) - 420) / 720 * 100)) }}%;width:{{ max(2, ($toMinutes($row['break_end']) - $toMinutes($row['break_start'])) / 720 * 100) }}%"></span>@endif
                                                    @foreach($row['agendas'] as $rulerAgenda)
                                                        @php($block = $rulerBlock($rulerAgenda))
                                                        @if($block)<span class="spv-ruler-block {{ $rulerAgenda->status === 'done' ? 'is-done' : 'is-pending' }}" style="left:{{ $block['left'] }}%;width:{{ $block['width'] }}%"></span>@endif
                                                    @endforeach
                                                    @if($isMonitorToday)<span class="spv-ruler-now" style="left:{{ $nowLeft }}%"></span>@endif
                                                </span>
                                                <span class="spv-day-row-meta">
                                                    <strong>{{ $fmtHours((int) $row['minutes']) }} jam</strong>
                                                    <small>{{ $row['status'] === 'Belum kirim' ? ($row['agenda_count'] > 0 ? 'masih draf' : 'belum ada rencana') : $row['completed_count'].' dari '.$row['agenda_count'].' selesai' }}</small>
                                                </span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif
                        </section>
                    @endif
                @endforeach
                <div class="spv-ruler-legend">
                    <span><i class="is-done"></i>Selesai</span>
                    <span><i class="is-pending"></i>Belum selesai</span>
                    @if($isMonitorToday)<span><i class="is-now"></i>Sekarang {{ $dayBoard['now']->format('H.i') }}</span>@endif
                    @if($breakLabel)<span><i class="is-break"></i>Jam istirahat {{ $breakLabel }}</span>@endif
                </div>
            </div>

            <aside class="spv-day-attention" aria-label="Yang perlu ditindaklanjuti">
                <h2>Yang perlu ditindaklanjuti</h2>
                @php($belumKirimRows = $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values())
                @php($kurangRows = $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values())
                @if($belumKirimRows->isEmpty() && $kurangRows->isEmpty() && $staleFollowupBySales->isEmpty() && $missingResultRows->isEmpty())
                    <p class="spv-attention-safe">Semua aman hari ini.</p>
                @else
                    @if($belumKirimRows->isNotEmpty())
                        <div class="spv-attention-item is-red"><strong>Ingatkan kirim rencana</strong><span>{{ $belumKirimRows->take(3)->pluck('name')->implode(', ') }}{{ $moreSuffix($belumKirimRows->count()) }}</span></div>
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

        <div class="spv-perf-table-wrap">
            <table class="spv-perf-table">
                <thead>
                    <tr><th rowspan="2">Sales</th><th colspan="2" class="spv-perf-group-discipline">Disiplin rencana</th><th colspan="5" class="spv-perf-group-movement">Lead yang bergerak dalam periode</th><th rowspan="2" class="spv-perf-group-check">Perlu dicek</th></tr>
                    <tr><th class="spv-perf-group-discipline">Hari kirim</th><th class="spv-perf-group-discipline">Jam kegiatan total</th><th class="spv-perf-group-movement">Lead baru</th><th class="spv-perf-group-movement">Dihubungi</th><th class="spv-perf-group-movement">Tatap muka</th><th class="spv-perf-group-movement">Survey</th><th class="spv-perf-group-movement">UTJ</th><th class="spv-perf-group-check">Lead tanpa kabar</th></tr>
                </thead>
                <tbody>
                    @forelse($perfRows as $perfRow)
                        <tr class="{{ (int) ($detailSalesId ?? 0) === (int) $perfRow['id'] ? 'is-selected' : '' }}">
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'view' => 'kinerja'])) }}">{{ $perfRow['name'] }}</a><small>{{ implode('; ', $perfRow['coordinator_names'] ?: ['-']) }}</small></td>
                            <td><span class="spv-perf-days">@foreach($perfRow['days'] as $perfDay)<span class="spv-perf-day is-{{ $perfDay['state'] }}" title="{{ $perfDay['date'] }}{{ $perfDay['submitted'] ? ': '.$fmtHours((int) $perfDay['minutes']).' jam' : '' }}"></span>@endforeach</span><small>{{ $perfRow['submitted_days'] }}/{{ $perfRow['workdays'] }} hari</small></td>
                            <td>{{ $fmtHours((int) $perfRow['total_minutes']) }} jam</td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'lead_baru', 'view' => 'kinerja'])) }}">{{ $perfRow['new_leads'] }}</a></td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'dihubungi', 'view' => 'kinerja'])) }}">{{ $perfRow['movement']['dihubungi'] }}</a></td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'tatap_muka', 'view' => 'kinerja'])) }}">{{ $perfRow['movement']['tatap_muka'] }}</a></td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'survey', 'view' => 'kinerja'])) }}">{{ $perfRow['movement']['survey'] }}</a></td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'utj', 'view' => 'kinerja'])) }}">{{ $perfRow['movement']['utj'] }}</a></td>
                            <td><a href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'lead_stage' => 'tanpa_kabar', 'view' => 'kinerja'])) }}">{{ $perfRow['stale_count'] }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9">Tidak ada sales pada filter ini.</td></tr>
                    @endforelse
                </tbody>
                <tfoot><tr>
                    <th>Total tim</th>
                    <td>{{ $perfTotals['submitted_days'] }}/{{ $perfTotals['workdays'] }} hari</td>
                    <td>{{ $fmtHours((int) $perfTotals['total_minutes']) }} jam</td>
                    <td>{{ $perfTotals['new_leads'] }}</td>
                    <td>{{ $perfTotals['dihubungi'] }}</td>
                    <td>{{ $perfTotals['tatap_muka'] }}</td>
                    <td>{{ $perfTotals['survey'] }}</td>
                    <td>{{ $perfTotals['utj'] }}</td>
                    <td>{{ $perfTotals['stale'] }}</td>
                </tr></tfoot>
            </table>
            <div class="spv-perf-legend"><span><i class="is-done"></i>Kirim &amp; tercapai</span><span><i class="is-less"></i>Kirim kurang</span><span><i class="is-none"></i>Tidak kirim</span><em>Klik angka untuk melihat daftar leadnya. Hitungan sama dengan Laporan Aktivitas Sales.</em></div>
        </div>

        <div class="spv-perf-cards">
            @forelse($perfRows as $perfRow)
                <a class="spv-perf-card" href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $perfRow['id'], 'detail_tab' => 'lead', 'view' => 'kinerja'])) }}">
                    <span class="spv-perf-card-top"><strong>{{ $perfRow['name'] }}</strong><small>{{ $perfRow['submitted_days'] }}/{{ $perfRow['workdays'] }} hari</small></span>
                    <span class="spv-perf-days">@foreach($perfRow['days'] as $perfDay)<span class="spv-perf-day is-{{ $perfDay['state'] }}"></span>@endforeach</span>
                    <span class="spv-perf-stage-boxes">
                        <span><strong>{{ $perfRow['new_leads'] }}</strong><small>Lead baru</small></span>
                        <span><strong>{{ $perfRow['movement']['dihubungi'] }}</strong><small>Dihubungi</small></span>
                        <span><strong>{{ $perfRow['movement']['tatap_muka'] }}</strong><small>Tatap muka</small></span>
                        <span><strong>{{ $perfRow['movement']['survey'] }}</strong><small>Survey</small></span>
                        <span><strong>{{ $perfRow['movement']['utj'] }}</strong><small>UTJ</small></span>
                    </span>
                    <small>{{ implode('; ', $perfRow['coordinator_names'] ?: ['-']) }} · {{ $perfRow['stale_count'] }} lead tanpa kabar</small>
                </a>
            @empty
                <p>Tidak ada sales pada filter ini.</p>
            @endforelse
        </div>
    @endif

    @if($detailSalesId && $selectedSalesRow)
        @php($selectedCoordinatorNames = implode('; ', $salesRowById->get((int) $detailSalesId)?->coordinator_names ?? []))
        @php($selectedStatus = $selectedSalesRow['status'])
        @php($selectedDays = collect($selectedSalesWeek)->values())
        @php($workWeekDays = $selectedDays->filter(fn ($day) => $day['requires_target'])->values())
        @php($lastFiveWorkDays = $workWeekDays->take(-5)->values())
        @php($submittedLastFive = $lastFiveWorkDays->where('submitted', true)->count())
        @php($todayWeekMinutes = (int) ($selectedDays->last()['minutes'] ?? 0))
        @php($movementWeek = $selectedSalesWeekMovement ?? [])
        @php($detailPeriodLabel = $viewMode === 'kinerja' ? (['week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'month' => 'Bulan ini', 'custom' => 'Rentang'][$filters['period'] ?? 'week'] ?? 'Rentang').' ('.$periodRangeLabel.')' : 'Minggu ini')
        <div class="spv-detail-backdrop" @click="window.location = @js($detailCloseUrl)" @keydown.escape.window="window.location = @js($detailCloseUrl)" aria-hidden="true"></div>
        <aside id="sales-detail" class="spv-sales-detail">
            <div class="spv-detail-topbar">
                <a class="spv-detail-back" href="{{ $detailCloseUrl }}">‹ Monitoring tim</a>
                <a class="spv-detail-close" href="{{ $detailCloseUrl }}" aria-label="Tutup detail sales">✕</a>
            </div>
            <p class="spv-detail-coordinator">{{ $selectedCoordinatorNames ?: '-' }} · {{ $selectedSalesUser->branch?->name ?? $salesRowById->get((int) $detailSalesId)?->branch_name ?? '-' }}</p>
            <h2>{{ $selectedSalesRow['name'] }}</h2>
            @if($selectedPhone)
                <a class="spv-detail-wa" href="https://wa.me/{{ $selectedWaPhone }}">Chat lewat WhatsApp</a>
            @endif

            <div class="spv-detail-summary-box">
                Kirim rencana {{ $submittedLastFive }} dari {{ $lastFiveWorkDays->count() }} hari kerja terakhir. Hari ini {{ $fmtHours($todayWeekMinutes) }} jam. {{ $detailPeriodLabel }} {{ $movementWeek['tatap_muka'] ?? 0 }} lead naik ke Tatap muka, {{ $movementWeek['utj'] ?? 0 }} UTJ.
            </div>

            <nav class="spv-detail-tabs" aria-label="Tab detail sales">
                <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'ringkasan'])) }}" class="{{ ($detailTab ?? 'ringkasan') === 'ringkasan' ? 'is-active' : '' }}">Ringkasan</a>
                <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'lead'])) }}" class="{{ ($detailTab ?? 'ringkasan') === 'lead' ? 'is-active' : '' }}">Lead ({{ $detailLeadTotal }})</a>
            </nav>

            @if(($detailTab ?? 'ringkasan') === 'lead')
                <form method="GET" class="spv-detail-lead-search">
                    @foreach(['view' => $viewMode, 'period' => $filters['period'] ?? null, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null, 'coordinator_id' => $filters['coordinator_id'] ?? null, 'sales_id' => $filters['sales_id'] ?? null, 'detail_sales_id' => $detailSalesId, 'detail_tab' => 'lead', 'lead_stage' => $leadStageFilter ?? 'semua', 'monitor_date' => $monitorDate->toDateString()] as $hiddenName => $hiddenValue)
                        @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
                    @endforeach
                    <label><span class="sr-only">Cari nama atau nomor HP lead</span><input type="search" name="lead_q" value="{{ $leadQ ?? '' }}" placeholder="Cari nama / HP" maxlength="100"></label>
                    <button type="submit">Cari</button>
                </form>
                <div class="spv-detail-lead-chips">
                    @foreach(['semua' => 'Semua '.$detailLeadTotal, 'tanpa_kabar' => 'Tanpa kabar '.($selectedSalesStaleCount ?? 0), 'lead_baru' => 'Baru '.($selectedSalesStageCounts['lead_baru'] ?? 0), 'dihubungi' => 'Dihubungi '.($selectedSalesStageCounts['dihubungi'] ?? 0), 'tatap_muka' => 'Tatap muka '.($selectedSalesStageCounts['tatap_muka'] ?? 0), 'survey' => 'Survey '.($selectedSalesStageCounts['survey'] ?? 0), 'utj' => 'UTJ '.($selectedSalesStageCounts['utj'] ?? 0)] as $chipKey => $chipLabel)
                        <a href="{{ route('sales-pocketbook.index', $query(['lead_stage' => $chipKey === 'semua' ? null : $chipKey, 'lead_page' => null])) }}" class="{{ ($leadStageFilter ?? 'semua') === $chipKey ? 'is-active' : '' }}">{{ $chipLabel }}</a>
                    @endforeach
                </div>
                <ol class="spv-detail-leads">
                    @forelse($detailLeads ?? [] as $detailLead)
                        @php($detailLeadStage = $detailLead->resolveStageV3())
                        @php($detailLeadIsStale = $detailLead->needs_attention && in_array($detailLeadStage, ['tatap_muka', 'survey'], true))
                        @php($detailLeadLast = $detailLead->lastActivityAt())
                        @php($detailLeadToday = $detailLeadLast !== null && $detailLeadLast->toDateString() === $todayJakarta->toDateString())
                        @php($detailLeadDays = $detailLeadLast !== null ? (int) \Carbon\CarbonImmutable::parse($detailLeadLast->toDateString(), config('app.timezone'))->diffInDays($todayJakarta, false) : null)
                        <li>
                            <a href="{{ route('sales-leads.show', $detailLead) }}"><strong>{{ $detailLead->customer_name }} ›</strong></a>
                            <small>{{ $detailLead->project?->project_name ?: '-' }} · masuk {{ $detailLead->lead_date->format('d/m/Y') }}</small>
                            @if($detailLeadIsStale)
                                <span class="is-stale">Terakhir ada kabar {{ $detailLeadDays ?? 0 }} hari lalu</span>
                            @elseif($detailLeadToday)
                                <span class="is-contacted">Dihubungi hari ini</span>
                            @elseif($detailLeadStage === 'lead_baru' && blank($detailLead->contacted_at))
                                <span>Belum dihubungi</span>
                            @elseif($detailLeadDays !== null)
                                <span>Terakhir ada kabar {{ $detailLeadDays }} hari lalu</span>
                            @else
                                <span>Belum dihubungi</span>
                            @endif
                            <em class="spv-lead-stage-badge is-{{ $detailLeadStage }}">{{ \App\Models\SalesLead::STAGE_V3_LABELS[$detailLeadStage] ?? $detailLeadStage }}</em>
                        </li>
                    @empty
                        <li>Tidak ada lead pada filter ini.</li>
                    @endforelse
                </ol>
                @if($detailLeads && $detailLeads->hasMorePages())
                    <a class="spv-detail-leads-more" href="{{ route('sales-pocketbook.index', $query(['lead_page' => $detailLeads->currentPage() + 1])) }}">Muat 20 lead berikutnya</a>
                @endif
                <p class="spv-detail-lead-note">Hanya lihat. Perubahan lead tetap dilakukan sales.</p>
            @else
                <h3>Jam kegiatan 7 hari terakhir</h3>
                <div class="spv-detail-week-bars">
                    @foreach($selectedDays as $weekDay)
                        @php($weekPercent = $weekDay['target_minutes'] > 0 ? min(100, ((int) $weekDay['minutes'] / (int) $weekDay['target_minutes']) * 100) : 0)
                        <div class="spv-detail-week-bar-row">
                            <small>{{ $weekDay['label'] }}</small>
                            <span class="spv-detail-week-bar-track"><span style="width:{{ $weekPercent }}%"></span><i></i></span>
                            @if(! $weekDay['requires_target'])
                                <em class="is-free">libur</em>
                            @elseif(! $weekDay['submitted'])
                                <em class="is-none">tidak kirim</em>
                            @else
                                <em>{{ $fmtHours((int) $weekDay['minutes']) }} jam</em>
                            @endif
                        </div>
                    @endforeach
                </div>

                <h3>Kegiatan hari ini</h3>
                @php($detailAgendas = collect($agendas instanceof \Illuminate\Pagination\LengthAwarePaginator ? $agendas->getCollection() : ($agendas ?? []))->filter(function ($item) use ($monitorDate) { $itemDate = data_get($item, 'scheduled_date'); return ! is_array($item) && $itemDate !== null && \Illuminate\Support\Carbon::parse($itemDate)->toDateString() === $monitorDate->toDateString(); })->values())
                @if($detailAgendas->isEmpty())
                    <p>Belum ada rencana hari ini.</p>
                @else
                    <ol class="spv-detail-agendas">
                        @foreach($detailAgendas as $detailAgenda)
                            @php($detailRunning = $detailAgenda->status !== 'done' && $detailAgenda->start_time && $detailAgenda->end_time && now(config('app.timezone'))->betweenIncluded(\Carbon\CarbonImmutable::parse($monitorDate->toDateString().' '.substr((string) $detailAgenda->start_time, 0, 5), config('app.timezone')), \Carbon\CarbonImmutable::parse($monitorDate->toDateString().' '.substr((string) $detailAgenda->end_time, 0, 5), config('app.timezone'))))
                            <li>
                                <small>{{ $detailAgenda->start_time && $detailAgenda->end_time ? str_replace(':', '.', substr((string) $detailAgenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $detailAgenda->end_time, 0, 5)) : 'Fleksibel' }}</small>
                                <strong>{{ $detailAgenda->title }}</strong>
                                <span>{{ filled($detailAgenda->activity_result) ? $detailAgenda->activity_result : 'Belum ada hasil' }}</span>
                                @foreach($detailAgenda->evidence ?? [] as $evidence)
                                    @if($evidence->purged_at)<span>Bukti foto telah dipindahkan ke arsip.</span>@else<a href="{{ route('sales-agendas.evidence.show', [$detailAgenda, $evidence]) }}">{{ $evidence->original_name }}</a>@endif
                                @endforeach
                                <em class="spv-detail-agenda-status">{{ $detailAgenda->status === 'done' ? 'Selesai' : ($detailRunning ? 'Berjalan' : 'Menunggu') }}</em>
                            </li>
                        @endforeach
                    </ol>
                @endif

                <h3>Posisi lead saat ini</h3>
                <div class="spv-detail-stage-bars">
                    @foreach(['lead_baru' => 'Baru', 'dihubungi' => 'Dihubungi', 'tatap_muka' => 'Tatap muka', 'survey' => 'Survey', 'utj' => 'UTJ'] as $stageKey => $stageCaption)
                        @php($stageCount = $selectedSalesStageCounts[$stageKey] ?? 0)
                        @php($stagePercent = $detailLeadTotal > 0 ? ($stageCount / $detailLeadTotal) * 100 : 0)
                        <div class="spv-detail-stage-bar-row"><small>{{ $stageCaption }}</small><span class="spv-detail-stage-bar-track"><span style="width:{{ $stagePercent }}%"></span></span><strong>{{ $stageCount }}</strong></div>
                    @endforeach
                </div>
                @if(($selectedSalesStaleCount ?? 0) > 0)<p class="spv-detail-stale">{{ $selectedSalesStaleCount }} lead Tatap muka/Survey tertunda.</p>@endif
                <div class="spv-detail-links">
                    <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'lead'])) }}">Lihat semua lead sales ini</a>
                </div>
            @endif
        </aside>
    @endif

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
</div>
@endsection
