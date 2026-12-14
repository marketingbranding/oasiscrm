@extends('layouts.crm')

@section('title', 'Buku Saku Cabang - Oasis CRM')
@section('body-class', 'coordinator-workspace-page')

@section('content')
@php
    $baseParams = array_filter([
        'tab' => $tab,
        'project_id' => $selectedProjectId,
        'period' => request('period'),
        'date_from' => request('date_from'),
        'date_to' => request('date_to'),
        'monitor_date' => request('monitor_date'),
        'detail_sales_id' => request('detail_sales_id'),
    ], fn ($value) => filled($value));
    $url = fn (array $changes = []) => route('sales-pocketbook.index', array_filter(array_merge($baseParams, $changes), fn ($value) => filled($value)));
    $tabUrl = fn (string $target) => $url(['tab' => $target, 'picker' => null]);
    $detailSalesId = request('detail_sales_id');
    $fmtHours = fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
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
    $periodRangeLabel = isset($period)
        ? \Carbon\CarbonImmutable::parse($period['from'])->locale('id')->translatedFormat('l d').' – '.\Carbon\CarbonImmutable::parse($period['to'])->locale('id')->translatedFormat('l d M Y')
        : '';
@endphp
<div class="spv-mon-page bm-cabang-page space-y-4 {{ $detailSalesId ? 'has-sales-detail' : '' }}" x-data="{ rangeOpen: false }">
    <x-crm.page-header variant="canonical" class="spv-mon-header" eyebrow="Buku Saku Sales, hanya lihat · {{ $branchName ?? 'Cabang belum ditentukan' }}" title="Buku Saku Cabang">
        <x-slot:actions>
            <form method="GET" class="spv-mon-coordinator-form bm-project-form" action="{{ route('sales-pocketbook.index') }}">
                @foreach(['tab' => $tab, 'period' => request('period'), 'date_from' => request('date_from'), 'date_to' => request('date_to'), 'monitor_date' => request('monitor_date'), 'detail_sales_id' => $detailSalesId] as $hiddenName => $hiddenValue)
                    @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
                @endforeach
                <label><span class="sr-only">Proyek</span>
                    <select name="project_id" aria-label="Proyek" onchange="this.form.submit()">
                        <option value="">Semua proyek</option>
                        @foreach($projects as $project)
                            <option value="{{ $project->id }}" @selected($selectedProjectId === (int) $project->id)>{{ $project->project_name }}</option>
                        @endforeach
                    </select>
                </label>
            </form>
            @if($canExport && $tab === 'report')
                <div class="spv-download-menu" x-data="{ downloadOpen: false }">
                    <button type="button" class="spv-mon-export-btn" @click="downloadOpen = !downloadOpen" :aria-expanded="downloadOpen" aria-haspopup="menu">Unduh</button>
                    <div class="spv-download-menu-panel" x-show="downloadOpen" x-cloak @click.outside="downloadOpen = false" @keydown.escape.window="downloadOpen = false" role="menu">
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.agenda-export', $url(['tab' => null])) }}" role="menuitem">Unduh aktivitas</a>
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.lead-export', $url(['tab' => null])) }}" role="menuitem">Unduh lead</a>
                    </div>
                </div>
            @endif
        </x-slot:actions>
    </x-crm.page-header>

    <div class="spv-tabs-row">
        <nav class="spv-main-tabs crm-horizontal-tabs" data-horizontal-tabs aria-label="Tab Buku Saku Cabang">
            <a href="{{ $tabUrl('summary') }}" class="{{ $tab === 'summary' ? 'is-active' : '' }}">Ringkasan cabang</a>
            <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini</a>
            <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Kinerja periode</a>
        </nav>
        <p class="spv-tabs-sentence">{{ $tab === 'summary' ? 'Peta cabang, proyek, dan yang perlu keputusan hari ini.' : ($tab === 'today' ? $dayBoard['summary'] : 'Seberapa disiplin rencana terkirim dan lead bergerak selama periode terpilih.') }}</p>
    </div>

    @if($tab === 'summary')
        <p class="bm-summary-placeholder">Ringkasan cabang belum tersedia.</p>
    @elseif($tab === 'today')
        <div class="spv-date-bar">
            <div class="spv-date-nav">
                <a href="{{ $url(['monitor_date' => $dayBoard['date']->subDay()->toDateString()]) }}" aria-label="Hari sebelumnya">‹</a>
                @include('crm.sales-pocketbook.partials.team-date-picker', [
                    'calendar' => $calendar,
                    'selectedDate' => $dayBoard['date'],
                    'open' => $calendarOpen ?? false,
                    'dateParam' => 'monitor_date',
                    'query' => $url,
                ])
                <a href="{{ $url(['monitor_date' => $dayBoard['date']->addDay()->toDateString()]) }}" aria-label="Hari berikutnya">›</a>
                <a class="spv-date-today {{ $dayBoard['date']->isToday() ? 'is-today' : '' }}" href="{{ $url(['monitor_date' => today(config('app.timezone'))->toDateString()]) }}">Hari ini</a>
            </div>
            <p class="spv-date-meta">Diperbarui {{ $dayBoard['now']->format('H.i') }} · Target hari ini {{ $dayBoard['target_label'] }}</p>
        </div>

        @include('crm.sales-pocketbook.partials.team-day-numbers', ['dayBoard' => $dayBoard])

        <div class="spv-day-main">
            @include('crm.sales-pocketbook.partials.team-day-board', [
                'dayBoard' => $dayBoard,
                'query' => $url,
                'detailSalesId' => $detailSalesId,
                'mode' => 'spv',
            ])

            <aside class="spv-day-attention" aria-label="Yang perlu ditindaklanjuti">
                <h2>Yang perlu ditindaklanjuti</h2>
                @php($rowsOnly = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows'])->values())
                @php($belumKirimRows = $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values())
                @php($kurangRows = $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values())
                @php($staleRows = ($dayBoard['attention']['stale_by_sales'] ?? collect()))
                @if($belumKirimRows->isEmpty() && $kurangRows->isEmpty() && $staleRows->isEmpty())
                    <p class="spv-attention-safe">Semua aman hari ini.</p>
                @else
                    @if($belumKirimRows->isNotEmpty())
                        <div class="spv-attention-item is-red"><strong>Belum kirim rencana</strong><span>{{ $belumKirimRows->take(3)->pluck('name')->implode(', ') }}{{ $belumKirimRows->count() > 3 ? ' +'.($belumKirimRows->count() - 3).' lainnya' : '' }}</span></div>
                    @endif
                    @if($kurangRows->isNotEmpty())
                        <div class="spv-attention-item is-amber"><strong>Rencana kurang dari target</strong><span>{{ $kurangRows->take(3)->pluck('name')->implode(', ') }}{{ $kurangRows->count() > 3 ? ' +'.($kurangRows->count() - 3).' lainnya' : '' }}</span></div>
                    @endif
                    @if($staleRows->isNotEmpty())
                        <div class="spv-attention-item is-red"><strong>Lead Tatap muka/Survey tanpa kabar</strong><span>{{ $staleRows->take(3)->map(fn ($item) => $item['name'].' '.$item['count'])->implode(', ') }}{{ $staleRows->count() > 3 ? ' +'.($staleRows->count() - 3).' lainnya' : '' }}</span></div>
                    @endif
                @endif
            </aside>
        </div>

        <div id="spv-detail-root">@include('crm.sales-pocketbook.partials.supervisor-sales-panel')</div>
    @else
        <div class="spv-period-bar">
            <nav class="spv-period-segments" aria-label="Periode kinerja">
                @foreach (['week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'month' => 'Bulan ini'] as $value => $label)
                    <a href="{{ $url(['period' => $value, 'date_from' => null, 'date_to' => null]) }}" class="{{ ($filters['period'] ?? 'week') === $value ? 'is-active' : '' }}">{{ $label }}</a>
                @endforeach
                <button type="button" class="{{ ($filters['period'] ?? '') === 'custom' ? 'is-active' : '' }}" @click="rangeOpen = !rangeOpen" :aria-expanded="rangeOpen">Rentang</button>
            </nav>
            <strong class="spv-period-label">{{ $periodRangeLabel }}</strong>
            <p class="spv-period-workdays">Hari kerja dalam periode: {{ $performanceWorkdays }}</p>
        </div>
        <form method="GET" class="spv-range-form" action="{{ route('sales-pocketbook.index') }}" x-show="rangeOpen" x-cloak @keydown.escape.window="rangeOpen = false">
            <input type="hidden" name="tab" value="report">
            <input type="hidden" name="period" value="custom">
            @if(filled($selectedProjectId))<input type="hidden" name="project_id" value="{{ $selectedProjectId }}">@endif
            <x-crm.field label="Dari" for="bm-perf-from"><x-crm.date-field id="bm-perf-from" name="date_from" :value="$filters['date_from']" /></x-crm.field>
            <x-crm.field label="Sampai" for="bm-perf-to"><x-crm.date-field id="bm-perf-to" name="date_to" :value="$filters['date_to']" /></x-crm.field>
            <button type="submit" class="spv-range-submit">Tampilkan</button>
        </form>

        @include('crm.sales-pocketbook.partials.team-performance-table', [
            'perfRows' => $perfRows,
            'perfTotals' => $perfTotals,
            'fmtHours' => $fmtHours,
            'query' => $url,
            'detailSalesId' => $detailSalesId,
        ])

        <div id="spv-detail-root">@include('crm.sales-pocketbook.partials.supervisor-sales-panel')</div>
    @endif

    <nav class="coordinator-bottom-nav" aria-label="Navigasi Buku Saku Cabang">
        <a href="{{ $tabUrl('summary') }}" class="{{ $tab === 'summary' ? 'is-active' : '' }}">Ringkasan</a>
        <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini</a>
        <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Kinerja</a>
    </nav>
</div>
@endsection
