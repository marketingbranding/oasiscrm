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
    @include('crm.sales-pocketbook.partials.attendance-recap-link')
    <x-crm.page-header variant="canonical" class="spv-mon-header" eyebrow="Buku Saku Sales, hanya lihat · {{ $branchName ?? 'Cabang belum ditentukan' }}" title="Buku Saku Cabang">
        <x-slot:actions>
            <div class="bm-project-chips-scroll" role="group" aria-label="Saring proyek">
                <a href="{{ $url(['project_id' => null]) }}" class="bm-project-chip {{ $selectedProjectId === null ? 'is-active' : '' }}">Semua proyek</a>
                @foreach($projects as $project)
                    <a href="{{ $url(['project_id' => $project->id]) }}" class="bm-project-chip {{ $selectedProjectId === (int) $project->id ? 'is-active' : '' }}">{{ $project->project_name }}</a>
                @endforeach
            </div>
            <div class="bm-project-segments" role="group" aria-label="Saring proyek">
                <span class="bm-segments-label">Proyek</span>
                <a href="{{ $url(['project_id' => null]) }}" class="bm-segment {{ $selectedProjectId === null ? 'is-active' : '' }}">Semua</a>
                @foreach($projects as $project)
                    <a href="{{ $url(['project_id' => $project->id]) }}" class="bm-segment {{ $selectedProjectId === (int) $project->id ? 'is-active' : '' }}">{{ $project->project_name }}</a>
                @endforeach
            </div>
            @if($canExport)
                <div class="bm-export is-tab-{{ $tab }} spv-download-menu" x-data="{ downloadOpen: false }">
                    <button type="button" class="bm-export-btn" @click="downloadOpen = !downloadOpen" :aria-expanded="downloadOpen" aria-haspopup="menu">Unduh</button>
                    <div class="spv-download-menu-panel" x-show="downloadOpen" x-cloak @click.outside="downloadOpen = false" @keydown.escape.window="downloadOpen = false" role="menu">
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.agenda-export', $url(['tab' => null])) }}" role="menuitem">Unduh aktivitas</a>
                        <a href="{{ route('sales-pocketbook.supervisor-monitoring.lead-export', $url(['tab' => null])) }}" role="menuitem">Unduh lead</a>
                    </div>
                </div>
            @endif
        </x-slot:actions>
    </x-crm.page-header>

    <div class="bm-tabs-row">
        <nav class="bm-tabs" data-horizontal-tabs aria-label="Tab Buku Saku Cabang">
            <a href="{{ $tabUrl('summary') }}" class="{{ $tab === 'summary' ? 'is-active' : '' }}">Ringkasan cabang</a>
            <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini</a>
            <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Kinerja periode</a>
        </nav>
        <p class="bm-tabs-hint">{{ $tab === 'summary' ? 'Proyek mana yang tertinggal dan apa yang perlu diputuskan.' : ($tab === 'today' ? $dayBoard['summary'] : 'Hasil tiap proyek dan sales dalam satu periode.') }}</p>
    </div>

    @if($tab === 'summary')
        @php
            $branch = $summary['branch'];
            $monthLabel = $branch['month_name'] ?? \Carbon\CarbonImmutable::today(config('app.timezone'))->locale('id')->translatedFormat('F Y');
            $monthYear = \Carbon\CarbonImmutable::today(config('app.timezone'))->locale('id')->translatedFormat('F Y');
            $paceExpected = (int) round($branch['day_index'] / $branch['days_in_month'] * 100);
            $decisions = collect($summary['decisions']);
            $funnelMax = max(1, collect($summary['funnel'])->max('total'));
            $funnelLeadMax = max(1, (int) collect(collect($summary['funnel'])->firstWhere('key', 'lead_baru')['rows'] ?? [])->max('count'));
            $funnelUtj = collect($summary['funnel'])->firstWhere('key', 'utj');
        @endphp
        <div class="bm-summary space-y-4">
        <section class="bm-map {{ count($summary['projects']) === 1 ? 'is-single' : '' }}" aria-label="Peta cabang">
            <article class="bm-branch">
                <p class="bm-branch-eyebrow">Cabang · {{ $monthYear }}</p>
                <h2 class="bm-branch-name">{{ $branch['name'] ?? 'Cabang belum ditentukan' }}</h2>
                <p class="bm-branch-count">{{ $branch['lead_count'] }} <span>lead</span></p>
                <p class="bm-branch-target">{{ $branch['target'] > 0 ? 'dari target '.$branch['target'] : 'Target belum ditetapkan' }}</p>
                <div class="bm-bar">
                    <span class="bm-bar-fill" style="width: {{ $branch['pace']['percent'] }}%"></span>
                    <i class="bm-bar-marker" style="left: {{ min(100, $branch['day_index'] / $branch['days_in_month'] * 100) }}%"></i>
                </div>
                <p class="bm-branch-marker-note">Garis merah: hari ke-{{ $branch['day_index'] }} dari {{ $branch['days_in_month'] }} ({{ $paceExpected }}%)</p>
                <div class="bm-branch-facts">
                    <span><b>{{ $branch['utj_count'] }}</b><small>UTJ bulan ini</small></span>
                    <span><b>{{ $branch['plans_submitted'] }}/{{ $branch['plans_total'] }}</b><small>rencana terkirim hari ini</small></span>
                </div>
            </article>
            <div class="bm-map-link" aria-hidden="true"></div>
            <div class="bm-spv-column" aria-label="Tim per SPV">
                @foreach($summary['supervisors'] as $box)
                    <article class="bm-supervisor-box {{ $box['direct'] ? 'is-direct' : '' }}">
                        <span class="bm-supervisor-eyebrow">{{ $box['direct'] ? 'Laporan langsung' : 'Supervisor' }}</span>
                        <span class="bm-supervisor-name">{{ $box['name'] }}</span>
                        <span class="bm-supervisor-meta">{{ $box['project_count'] }} proyek · {{ $box['sales_count'] }} sales</span>
                        <a class="bm-supervisor-link" href="{{ $url(['tab' => 'today', 'project_id' => null]) }}">Lihat monitoring SPV</a>
                    </article>
                @endforeach
            </div>
            @if(count($summary['projects']) >= 2)
                <div class="bm-map-vertical-cell" aria-hidden="true"></div>
            @else
                <div class="bm-map-link" aria-hidden="true"></div>
            @endif
            <div class="bm-project-column">
                @forelse($summary['projects'] as $project)
                    <div class="bm-project-row {{ $loop->first ? 'is-first' : '' }} {{ $loop->last ? 'is-last' : '' }}">
                        @if(count($summary['projects']) >= 2)<span class="bm-tangkai-vertical" aria-hidden="true"></span>@endif
                    <a class="bm-project-card {{ $selectedProjectId === $project['id'] ? 'is-selected' : '' }}" href="{{ $url(['tab' => 'summary', 'project_id' => $project['id']]) }}">
                        <div class="bm-project-main">
                            <h3>{{ $project['name'] }}</h3>
                            <div class="bm-project-chips">
                                @forelse($project['coordinator_rows'] as $row)
                                    <span class="bm-chip">Koordinator {{ $row['name'] }} · {{ $row['sales_count'] }} sales</span>
                                @empty
                                    @php($directParts = array_filter([
                                        $project['direct_spv_count'] > 0 ? $project['direct_spv_count'].' sales langsung ke SPV' : null,
                                        $project['direct_bm_count'] > 0 ? $project['direct_bm_count'].' sales langsung ke BM' : null,
                                    ]))
                                    <span class="bm-chip is-red">Koordinator belum ada · {{ $directParts === [] ? $project['sales_count'].' sales' : implode(' · ', $directParts) }}</span>
                                @endforelse
                            </div>
                        </div>
                        <div class="bm-project-lead-block">
                            <p class="bm-project-lead">Lead {{ $branch['month_name'] ?? '' }}: <strong>{{ $project['lead_count'] }}</strong> {{ $project['target'] > 0 ? 'dari target '.$project['target'] : '· target belum ditetapkan' }}</p>
                            <div class="bm-bar {{ $project['pace']['tone'] === 'green' ? 'is-onpace' : '' }}">
                                <span class="bm-bar-fill" style="width: {{ $project['pace']['percent'] }}%"></span>
                                <i class="bm-bar-marker" style="left: {{ min(100, $branch['day_index'] / $branch['days_in_month'] * 100) }}%"></i>
                            </div>
                            <p class="bm-project-pace is-{{ $project['pace']['tone'] }}">{{ $project['target'] > 0 ? ($project['pace']['tone'] === 'green' ? $project['pace']['percent'].'%, sesuai laju bulan ini' : $project['pace']['percent'].'%, di bawah laju ('.$paceExpected.'%)') : 'Tanpa target, laju tidak bisa dinilai' }}</p>
                        </div>
                        <div class="bm-project-metric {{ $project['plans_submitted'] === $project['plans_total'] ? 'is-done' : '' }}">
                            <strong>{{ $project['plans_submitted'] }}/{{ $project['plans_total'] }}</strong>
                            <small>rencana terkirim hari ini</small>
                        </div>
                        <div class="bm-project-metric is-alert">
                            <strong>{{ $project['stale_count'] }}</strong>
                            <small>lead Tatap muka/Survey tanpa kabar</small>
                        </div>
                    </a>
                    </div>
                @empty
                    <p class="bm-project-empty">Belum ada proyek dengan sales aktif di cabang ini.</p>
                @endforelse
                @if($summary['projects_without_sales'] !== [] && count($summary['projects']) !== 1)
                    <p class="bm-projects-without-sales">Proyek tanpa sales aktif: {{ implode(', ', $summary['projects_without_sales']) }}</p>
                @endif
            </div>
        </section>

        @if($summary['projects_without_sales'] !== [] && count($summary['projects']) === 1)
            <p class="bm-projects-without-sales">Proyek tanpa sales aktif: {{ implode(', ', $summary['projects_without_sales']) }}</p>
        @endif

        <p class="bm-path-note">{{ $summary['path_note'] }}</p>

        <div class="bm-bottom">
            <section class="bm-decisions" aria-label="Perlu keputusan BM">
                <div class="bm-decisions-head">
                    <h2>Perlu keputusan BM</h2>
                    <p>{{ $summary['decision_count'] }} hal · {{ $summary['has_direct_to_bm'] ? 'BM hanya melihat, kecuali tim tanpa SPV' : 'BM hanya melihat, tindakan oleh SPV, koordinator, atau pusat' }}</p>
                </div>
                @if($decisions->isEmpty())
                    <p class="bm-decisions-empty">Tidak ada yang perlu keputusan hari ini.</p>
                @else
                    <ul>
                        @foreach($decisions as $decision)
                            <li class="is-{{ $decision['tone'] }}">
                                <span class="bm-decision-strip" aria-hidden="true"></span>
                                <div class="bm-decision-body">
                                    <span class="bm-decision-title">{{ $decision['title'] }}
                                        @if(filled($decision['tag'] ?? null))<em class="bm-decision-tag">{{ $decision['tag'] }}</em>@endif
                                    </span>
                                    @if(filled($decision['detail'] ?? null))<span class="bm-decision-detail">{{ $decision['detail'] }}</span>@endif
                                </div>
                                <a href="{{ $decision['url'] }}">{{ $decision['label'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="bm-funnel" aria-label="Corong lead">
                <div class="bm-funnel-head">
                    <h2>Corong lead {{ $monthLabel }}</h2>
                    <p>Jumlah lead yang mencapai tiap tahap bulan ini, per proyek.</p>
                </div>
                @if(! empty($summary['funnel_legend']))
                    <ul class="bm-funnel-legend" aria-label="Warna proyek">
                        @foreach($summary['funnel_legend'] as $legend)
                            <li><span class="bm-funnel-swatch is-{{ $legend['class'] }}"></span>{{ $legend['name'] }}</li>
                        @endforeach
                    </ul>
                @endif
                @foreach($summary['funnel'] as $stage)
                    <div class="bm-funnel-stage">
                        <h3>{{ $stage['label'] }}</h3>
                        <div class="bm-funnel-bars">
                            @foreach($stage['rows'] as $row)
                                <div class="bm-funnel-row{{ $row['count'] > 0 ? '' : ' is-zero' }}" title="{{ $row['name'] }}: {{ $row['count'] }}">
                                    @if($row['count'] > 0)
                                        <span class="bm-funnel-bar is-{{ $summary['funnel_legend'][$loop->index]['class'] ?? 'gray' }}" style="width: {{ round($row['count'] / $funnelLeadMax * 100) }}%"></span>
                                    @endif
                                    <strong>{{ $row['count'] }}</strong>
                                </div>
                            @endforeach
                        </div>
                        <div class="bm-funnel-total" title="{{ $stage['label'] }} cabang">
                            <span class="bm-funnel-bar is-total" style="width: {{ $stage['total'] > 0 ? max(4, round($stage['total'] / $funnelMax * 100)) : 0 }}%"></span>
                            <strong>{{ $stage['total'] }}</strong>
                        </div>
                    </div>
                @endforeach
                @if($funnelUtj)
                    <p class="bm-funnel-ratios">Lead → UTJ: {{ collect($funnelUtj['rows'])->map(fn (array $row): string => $row['name'].' '.$row['ratio'].'%')->implode(' · ') }}</p>
                @endif
            </section>
        </div>
        </div>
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
            @include('crm.sales-pocketbook.partials.bm-day-board', [
                'dayBoard' => $dayBoard,
                'query' => $url,
                'detailSalesId' => $detailSalesId,
                'salesProjectNames' => $salesProjectNames ?? collect(),
                'salesCoordinatorLabels' => $salesCoordinatorLabels ?? collect(),
                'actionSalesIds' => $fallbackSalesIds ?? [],
                'rowUrl' => fn (array $row): string => $url(['detail_sales_id' => $row['id'], 'detail_tab' => 'ringkasan']),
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
                        @php($belumKirimAllowed = $belumKirimRows->whereIn('id', $fallbackSalesIds ?? [])->values())
                        <div class="spv-attention-item is-red">
                            <strong>Belum kirim rencana</strong><span>{{ $belumKirimRows->take(3)->pluck('name')->implode(', ') }}{{ $belumKirimRows->count() > 3 ? ' +'.($belumKirimRows->count() - 3).' lainnya' : '' }}</span>
                            @if($belumKirimAllowed->isNotEmpty())
                                <button type="button" @click="$dispatch('team-remind', { ids: @js($belumKirimAllowed->pluck('id')->values()), reason: 'plan' })">Ingatkan {{ $belumKirimAllowed->count() }} sales</button>
                            @endif
                        </div>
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

        @if(($actionSalesUsers ?? collect())->isNotEmpty())
            @include('crm.sales-pocketbook.partials.team-action-sheets', [
                'salesUsers' => $actionSalesUsers,
                'canCreateActivity' => true,
                'monitorDateValue' => $monitorDateValue ?? $dayBoard['date']->toDateString(),
            ])
        @endif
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
            'groupByProject' => true,
            'subtextSource' => 'coordinator',
            'rowLink' => fn (array $row): string => $url(['tab' => 'report', 'detail_sales_id' => $row['id'], 'detail_tab' => 'ringkasan']),
            'cellLink' => fn (array $row, string $stage): ?string => $url(['tab' => 'report', 'detail_sales_id' => $row['id'], 'detail_tab' => 'lead', 'lead_stage' => $stage]),
        ])

        @isset($dayBoard)
            <div id="spv-detail-root">@include('crm.sales-pocketbook.partials.supervisor-sales-panel')</div>
        @endisset

        @if(($actionSalesUsers ?? collect())->isNotEmpty())
            @include('crm.sales-pocketbook.partials.team-action-sheets', [
                'salesUsers' => $actionSalesUsers,
                'canCreateActivity' => true,
                'monitorDateValue' => $monitorDateValue ?? $dayBoard['date']->toDateString(),
            ])
        @endif
    @endif

    <nav class="coordinator-bottom-nav" aria-label="Navigasi Buku Saku Cabang">
        <a href="{{ $tabUrl('summary') }}" class="{{ $tab === 'summary' ? 'is-active' : '' }}">Ringkasan</a>
        <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini</a>
        <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Kinerja</a>
    </nav>
</div>
@endsection
