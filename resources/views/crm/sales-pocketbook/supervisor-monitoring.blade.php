@extends('layouts.crm')

@section('title', 'Monitoring Tim - Buku Saku Sales')

@section('content')
@php
    $query = fn (array $changes = []) => array_filter(array_merge(request()->only(['period', 'date_from', 'date_to', 'branch_id', 'coordinator_id', 'sales_id', 'detail_sales_id', 'monitor_date', 'monitor_status']), $changes), fn ($value) => filled($value));
    $detailSalesId = $filters['detail_sales_id'] ?? $filters['sales_id'] ?? null;
    $detailCloseUrl = route('sales-pocketbook.index', $query(['detail_sales_id' => null]));
    $syncLabels = ['pending_create' => 'Belum Sync', 'synced' => 'Tersinkron', 'pending_update' => 'Perlu Sync Ulang', 'sync_failed' => 'Sync Gagal'];
    $monitorDate = $dayBoard['date'];
    $todayJakarta = \Carbon\CarbonImmutable::today(config('app.timezone'));
    $isMonitorToday = $monitorDate->isSameDay($todayJakarta);
    $nowMinutes = (int) $dayBoard['now']->hour * 60 + (int) $dayBoard['now']->minute;
    $nowLeft = max(0, min(100, (($nowMinutes - 420) / 720) * 100));
    $fmtHours = static fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
    $fmtMinutes = static fn (?string $time): int => ((int) substr((string) $time, 0, 2)) * 60 + ((int) substr((string) $time, 3, 2));
    $rulerBlock = static function ($agenda) use ($fmtMinutes): ?array {
        if (blank($agenda->start_time) || blank($agenda->end_time)) {
            return null;
        }
        $start = max(420, $fmtMinutes($agenda->start_time));
        $end = min(1140, $fmtMinutes($agenda->end_time));
        if ($end <= $start) {
            return null;
        }

        return ['left' => ($start - 420) / 720 * 100, 'width' => max(2, ($end - $start) / 720 * 100)];
    };
    $salesRowById = collect($salesRows)->keyBy('id');
    $statusOf = static function (array $row) use ($fmtHours): array {
        if ($row['status'] === 'Tercapai') {
            return ['Tercapai '.$fmtHours((int) $row['target_minutes']).' jam', 'is-done'];
        }
        if (str_starts_with($row['status'], 'Kurang ')) {
            return [$row['status'], 'is-less'];
        }
        if ($row['status'] === 'Belum kirim') {
            return ['Belum kirim', 'is-none'];
        }

        return ['Hari bebas', 'is-free'];
    };
    $rowsAll = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']);
    $periodLeadLabel = match ($filters['period'] ?? 'today') {
        'today' => 'hari ini',
        'week' => 'minggu ini',
        'month' => 'bulan ini',
        default => 'periode ini',
    };
    $staleFollowupLeads = ($dayBoard['attention']['stale_leads'] ?? collect())->filter(fn ($lead) => in_array($lead->resolveStageV3(), ['tatap_muka', 'survey'], true));
    $staleFollowupBySales = $staleFollowupLeads->groupBy('sales_user_id')->map(fn ($leads) => ['name' => $leads->first()->sales?->name ?? 'Sales', 'count' => $leads->count()])->sortByDesc('count')->values();
    $pendingBySales = collect($salesRows)->filter(fn ($row) => $row->pending_create + $row->pending_update + $row->sync_failed > 0)->sortByDesc(fn ($row) => $row->pending_create + $row->pending_update + $row->sync_failed)->values();
    $missingResultRows = collect($attention['missing_result'] ?? []);
    $belumKirimRows = $rowsAll->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values();
    $selectedSalesRow = $detailSalesId ? $rowsAll->firstWhere('id', (int) $detailSalesId) : null;
    $selectedSalesUser = $selectedSalesRow['sales'] ?? null;
    $moreSuffix = static fn (int $count): string => $count > 3 ? ' +'.($count - 3).' lainnya' : '';
    $selectedPhone = $selectedSalesUser ? (preg_replace('/\D+/', '', (string) ($selectedSalesUser->phone ?? '')) ?: '') : '';
    $selectedWaPhone = str_starts_with($selectedPhone, '0') ? '62'.substr($selectedPhone, 1) : $selectedPhone;
@endphp
<div class="spv-mon-page space-y-4 {{ $detailSalesId ? 'has-sales-detail' : '' }}" x-data="{ rangeOpen: false, filterSheetOpen: false }">
    @if($teamMonitoring)<div class="tema-tinta-monitoring-wrapper">@include('crm.sales-pocketbook.partials.tema-tinta-monitoring-tim', ['teamMonitoring' => $teamMonitoring])</div>@endif

    <x-crm.page-header variant="canonical" class="spv-mon-header" eyebrow="Buku Saku Sales, hanya lihat" title="Monitoring tim" :description="$dayBoard['summary']">
        @if($canExport)
            <x-slot:actions>
                <div class="spv-mon-export-actions">
                    <a class="spv-mon-export-btn" href="{{ route('sales-pocketbook.supervisor-monitoring.agenda-export', $query()) }}">Unduh aktivitas</a>
                    <a class="spv-mon-export-btn" href="{{ route('sales-pocketbook.supervisor-monitoring.lead-export', $query()) }}">Unduh lead</a>
                </div>
            </x-slot:actions>
        @endif
    </x-crm.page-header>

    <div class="spv-control-bar">
        <nav class="spv-period-segments" aria-label="Periode monitoring">
            @foreach (['today' => 'Hari ini', 'week' => 'Minggu ini', 'month' => 'Bulan ini'] as $value => $label)
                <a href="{{ route('sales-pocketbook.index', $query(['period' => $value, 'date_from' => null, 'date_to' => null])) }}" class="{{ ($filters['period'] ?? 'today') === $value ? 'is-active' : '' }}">{{ $label }}</a>
            @endforeach
            <button type="button" class="{{ ($filters['period'] ?? '') === 'custom' ? 'is-active' : '' }}" @click="rangeOpen = !rangeOpen" :aria-expanded="rangeOpen">Rentang</button>
        </nav>
        <div class="spv-date-nav">
            <a href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $monitorDate->subDay()->toDateString()])) }}" aria-label="Hari sebelumnya">‹</a>
            <strong class="spv-date-full">{{ $monitorDate->locale('id')->translatedFormat('l, d F Y') }}</strong><strong class="spv-date-short">{{ $monitorDate->locale('id')->translatedFormat('D, d M') }}</strong>
            <a href="{{ route('sales-pocketbook.index', $query(['monitor_date' => $monitorDate->addDay()->toDateString()])) }}" aria-label="Hari berikutnya">›</a>
            <button type="button" class="spv-filter-open" @click="filterSheetOpen = true">Saring</button>
        </div>
        <form method="GET" class="spv-filters-form" action="{{ route('sales-pocketbook.index') }}">
            @foreach(['period' => $filters['period'] ?? 'today', 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null, 'monitor_date' => $monitorDate->toDateString(), 'monitor_status' => $filters['monitor_status'] ?? null] as $hiddenName => $hiddenValue)
                @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
            @endforeach
            <label><span class="sr-only">Koordinator</span>
                <select name="coordinator_id" aria-label="Koordinator" onchange="this.form.submit()">
                    <option value="">Semua koordinator</option>
                    @if($directCoordinatorLabel && collect($salesRows)->contains(fn ($row) => in_array($directCoordinatorLabel, $row->coordinator_names, true)))<option value="direct" @selected(($filters['coordinator_id'] ?? null) === 'direct')>{{ $directCoordinatorLabel }}</option>@endif
                    @foreach ($coordinators as $coordinator)<option value="{{ $coordinator->id }}" @selected((string) ($filters['coordinator_id'] ?? '') === (string) $coordinator->id)>{{ $coordinator->name }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Sales</span>
                <select name="sales_id" aria-label="Sales" onchange="this.form.submit()">
                    <option value="">Semua sales</option>
                    @foreach ($salesUsers as $sales)<option value="{{ $sales->id }}" @selected((int) ($filters['sales_id'] ?? 0) === (int) $sales->id)>{{ $sales->name }}</option>@endforeach
                </select>
            </label>
            <noscript><button type="submit" class="spv-filter-submit">Terapkan</button></noscript>
        </form>
    </div>

    <form method="GET" class="spv-range-form" action="{{ route('sales-pocketbook.index') }}" x-show="rangeOpen" x-cloak @keydown.escape.window="rangeOpen = false">
        <input type="hidden" name="period" value="custom">
        @foreach(['coordinator_id' => $filters['coordinator_id'] ?? null, 'sales_id' => $filters['sales_id'] ?? null, 'monitor_date' => $monitorDate->toDateString(), 'monitor_status' => $filters['monitor_status'] ?? null] as $hiddenName => $hiddenValue)
            @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
        @endforeach
        <x-crm.field label="Dari" for="spv-range-from"><x-crm.date-field id="spv-range-from" name="date_from" :value="$filters['date_from']" /></x-crm.field>
        <x-crm.field label="Sampai" for="spv-range-to"><x-crm.date-field id="spv-range-to" name="date_to" :value="$filters['date_to']" /></x-crm.field>
        <button type="submit" class="spv-range-submit">Terapkan rentang</button>
    </form>

    <section class="spv-mon-numbers" aria-label="Angka utama monitoring">
        <div class="spv-mon-number is-yellow"><span>Rencana terkirim</span><p><strong>{{ $dayBoard['submitted_count'] }}</strong><small>dari {{ $dayBoard['sales_count'] }} sales</small></p></div>
        <div class="spv-mon-number is-black"><span>Jam kegiatan hari ini</span><p><strong>{{ $fmtHours((int) $dayBoard['total_minutes']) }}</strong><small>/ {{ $fmtHours((int) $dayBoard['total_target_minutes']) }} jam</small></p></div>
        <div class="spv-mon-number is-green"><span>Lead masuk {{ $periodLeadLabel }}</span><p><strong>{{ $kpi['lead_count'] }}</strong><small>lead</small></p></div>
        <div class="spv-mon-number is-red"><span>Lead perlu tindak lanjut</span><p><strong>{{ $dayBoard['followup_count'] }}</strong><small>Tatap muka, Survey</small></p></div>
    </section>

    <div class="spv-mon-main">
        <section class="spv-sales-section" aria-label="Sales tim">
            <div class="spv-sales-heading">
                <h2>Sales tim, rencana hari ini</h2>
                <nav class="spv-status-chips" aria-label="Filter status sales">
                    <a href="{{ route('sales-pocketbook.index', $query(['monitor_status' => null])) }}" class="{{ empty($filters['monitor_status']) || $filters['monitor_status'] === 'all' ? 'is-active' : '' }}">Semua {{ $dayBoard['sales_count'] }}</a>
                    <a href="{{ route('sales-pocketbook.index', $query(['monitor_status' => 'belum_kirim'])) }}" class="{{ ($filters['monitor_status'] ?? '') === 'belum_kirim' ? 'is-active' : '' }}">Belum kirim {{ $dayBoard['status_counts']['belum_kirim'] }}</a>
                    <a href="{{ route('sales-pocketbook.index', $query(['monitor_status' => 'kurang'])) }}" class="{{ ($filters['monitor_status'] ?? '') === 'kurang' ? 'is-active' : '' }}">Kurang {{ $dayBoard['status_counts']['kurang'] }}</a>
                    <a href="{{ route('sales-pocketbook.index', $query(['monitor_status' => 'tercapai'])) }}" class="{{ ($filters['monitor_status'] ?? '') === 'tercapai' ? 'is-active' : '' }}">Tercapai {{ $dayBoard['status_counts']['tercapai'] }}</a>
                </nav>
            </div>

            <div class="spv-sales-table-wrap">
                <table class="spv-sales-table">
                    <thead><tr>
                        <th>Sales</th>
                        <th><div class="spv-ruler-head">@foreach(range(7, 19, 2) as $hour)<span>{{ sprintf('%02d', $hour) }}</span>@endforeach</div></th>
                        <th>Status</th><th>Lead</th><th>Belum ke Sheet</th>
                    </tr></thead>
                    <tbody>
                        @forelse(collect($dayBoard['groups'] ?? [])->flatMap(fn (array $group) => $group['rows']->map(fn (array $row) => [$row, $group])) as [$row, $group])
                            @php($salesRow = $salesRowById->get($row['id']))
                            @php($pendingTotal = $salesRow ? $salesRow->pending_create + $salesRow->pending_update + $salesRow->sync_failed : 0)
                            @php([$statusText, $statusClass] = $statusOf($row))
                            @php($rowUrl = route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id']])))
                            <tr class="{{ (int) ($detailSalesId ?? 0) === (int) $row['id'] ? 'is-selected' : '' }}" @click="window.location = @js($rowUrl)">
                                <td><a href="{{ $rowUrl }}" @click.stop>{{ $row['name'] }}</a><small>{{ \Illuminate\Support\Str::after($group['title'], 'Tim ') }}</small></td>
                                <td><div class="spv-ruler">@foreach($row['agendas'] as $rulerAgenda)@php($block = $rulerBlock($rulerAgenda))@if($block)<span class="spv-ruler-block {{ $rulerAgenda->status === 'done' ? 'is-done' : 'is-pending' }}" style="left:{{ $block['left'] }}%;width:{{ $block['width'] }}%"></span>@endif @endforeach @if($isMonitorToday)<span class="spv-ruler-now" style="left:{{ $nowLeft }}%"></span>@endif</div></td>
                                <td><span class="spv-status-chip {{ $statusClass }}">{{ $statusText }}</span></td>
                                <td>{{ $salesRow?->lead_count ?? 0 }}</td>
                                <td class="{{ $pendingTotal > 0 ? 'is-danger' : '' }}">{{ $pendingTotal }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">Tidak ada sales pada filter ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="spv-ruler-legend"><span><i class="is-done"></i>Selesai</span><span><i class="is-pending"></i>Belum selesai</span>@if($isMonitorToday)<span><i class="is-now"></i>Sekarang {{ $dayBoard['now']->format('H.i') }}</span>@endif<em>Klik baris untuk melihat detail sales</em></div>
            </div>

            <div class="spv-sales-cards">
                @forelse(collect($dayBoard['groups'] ?? [])->flatMap(fn (array $group) => $group['rows']) as $row)
                    @php($salesRow = $salesRowById->get($row['id']))
                    @php($pendingTotal = $salesRow ? $salesRow->pending_create + $salesRow->pending_update + $salesRow->sync_failed : 0)
                    @php([$statusText, $statusClass] = $statusOf($row))
                    <a class="spv-sales-card" href="{{ route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id']])) }}">
                        <span class="spv-sales-card-top"><strong>{{ $row['name'] }}</strong><span class="spv-status-chip {{ $statusClass }}">{{ $statusText }}</span></span>
                        <small>{{ $salesRow?->lead_count ?? 0 }} lead {{ $periodLeadLabel }}@if($pendingTotal > 0), {{ $pendingTotal }} belum ke Sheet @endif</small>
                        <span class="spv-ruler">@foreach($row['agendas'] as $rulerAgenda)@php($block = $rulerBlock($rulerAgenda))@if($block)<span class="spv-ruler-block {{ $rulerAgenda->status === 'done' ? 'is-done' : 'is-pending' }}" style="left:{{ $block['left'] }}%;width:{{ $block['width'] }}%"></span>@endif @endforeach @if($isMonitorToday)<span class="spv-ruler-now" style="left:{{ $nowLeft }}%"></span>@endif</span>
                        <span class="spv-ruler-labels"><span>07</span><span>11</span><span>15</span><span>19</span></span>
                    </a>
                @empty
                    <p>Tidak ada sales pada filter ini.</p>
                @endforelse
            </div>
        </section>

        <section class="spv-attention-section" aria-label="Perlu perhatian">
            <h2>Perlu perhatian</h2>
            @php($hasAttention = $belumKirimRows->isNotEmpty() || $pendingBySales->isNotEmpty() || $missingResultRows->isNotEmpty() || $staleFollowupBySales->isNotEmpty())
            @if(! $hasAttention)
                <p class="spv-attention-safe">Semua aman hari ini.</p>
            @else
                @if($belumKirimRows->isNotEmpty())
                    <div class="spv-attention-item is-red"><strong>{{ $belumKirimRows->count() }} sales belum kirim rencana</strong><span>{{ $belumKirimRows->take(3)->pluck('name')->implode(', ') }}{{ $moreSuffix($belumKirimRows->count()) }}</span></div>
                @endif
                @if($pendingBySales->isNotEmpty())
                    <div class="spv-attention-item is-red"><strong>{{ $pendingBySales->sum(fn ($row) => $row->pending_create + $row->pending_update + $row->sync_failed) }} lead belum masuk Sheet</strong><span>{{ $pendingBySales->take(3)->map(fn ($row) => $row->name.' '.($row->pending_create + $row->pending_update + $row->sync_failed))->implode(', ') }}{{ $moreSuffix($pendingBySales->count()) }}</span></div>
                @endif
                @if($missingResultRows->isNotEmpty())
                    <div class="spv-attention-item is-amber"><strong>{{ $missingResultRows->sum('missing_result') }} kegiatan tanpa hasil</strong><span>{{ $missingResultRows->take(3)->map(fn ($row) => $row->name.': '.$row->missing_result)->implode(', ') }}{{ $moreSuffix($missingResultRows->count()) }}</span></div>
                @endif
                @if($staleFollowupBySales->isNotEmpty())
                    <div class="spv-attention-item is-red"><strong>{{ $staleFollowupBySales->sum('count') }} lead Tatap muka/Survey tertunda</strong><span>{{ $staleFollowupBySales->take(3)->map(fn ($item) => $item['name'].' '.$item['count'])->implode(', ') }}{{ $moreSuffix($staleFollowupBySales->count()) }}</span></div>
                @endif
            @endif
        </section>

        <section class="spv-coordinators-section" aria-label="Koordinator">
            <h2>Koordinator</h2>
            @foreach($coordinatorRows as $coordRow)
                @php($coordGroup = collect($dayBoard['groups_all'] ?? [])->firstWhere('coordinator_id', is_numeric($coordRow->id) ? (int) $coordRow->id : null))
                @php($coordDavRows = $coordGroup['rows'] ?? collect())
                @php($coordSubmitted = $coordDavRows->where('submitted', true)->where('requires_target', true)->count())
                <a class="spv-coordinator-row" href="{{ route('sales-pocketbook.index', $query(['coordinator_id' => $coordRow->id, 'sales_id' => null])) }}">
                    <span><strong>{{ $coordRow->name }}</strong><small>{{ $coordRow->sales_count }} sales, {{ $coordRow->lead_count }} lead</small></span>
                    <span class="spv-coordinator-chip">{{ $coordSubmitted }}/{{ $coordDavRows->count() }} kirim</span>
                </a>
            @endforeach
            @if($coordinatorRows->isEmpty())<p>Belum ada koordinator pada filter ini.</p>@endif
        </section>
    </div>

    @if($canExport)
        <div class="spv-mon-mobile-downloads">
            <a class="spv-mon-export-btn" href="{{ route('sales-pocketbook.supervisor-monitoring.agenda-export', $query()) }}">Unduh aktivitas</a>
            <a class="spv-mon-export-btn" href="{{ route('sales-pocketbook.supervisor-monitoring.lead-export', $query()) }}">Unduh lead</a>
        </div>
    @endif

    @if($detailSalesId && $selectedSalesRow)
        @php($selectedCoordinatorNames = implode('; ', $salesRowById->get((int) $detailSalesId)?->coordinator_names ?? []))
        @php([$selectedStatusText, $selectedStatusClass] = $statusOf($selectedSalesRow))
        <div class="spv-detail-backdrop" @click="window.location = @js($detailCloseUrl)" @keydown.escape.window="window.location = @js($detailCloseUrl)" aria-hidden="true"></div>
        <aside id="sales-detail" class="spv-sales-detail">
            <div class="spv-detail-topbar">
                <a class="spv-detail-back" href="{{ $detailCloseUrl }}">‹ Monitoring tim</a>
                <a class="spv-detail-close" href="{{ $detailCloseUrl }}" aria-label="Tutup detail sales">✕</a>
            </div>
            <p class="spv-detail-coordinator">{{ $selectedCoordinatorNames ?: '-' }} · {{ $selectedSalesUser->branch?->name ?? $salesRowById->get((int) $detailSalesId)?->branch_name ?? '-' }}</p>
            <h2>{{ $selectedSalesRow['name'] }}</h2>
            <span class="spv-status-chip {{ $selectedStatusClass }}">{{ $selectedStatusText }}</span>
            @if($selectedPhone)
                <a class="spv-detail-wa" href="https://wa.me/{{ $selectedWaPhone }}">Chat sales lewat WhatsApp</a>
            @endif

            <h3>7 hari terakhir</h3>
            <div class="spv-detail-week">
                @foreach($selectedSalesWeek as $weekDay)
                    @php($weekState = ! $weekDay['requires_target'] ? 'is-free' : (! $weekDay['submitted'] ? 'is-none' : ((int) $weekDay['minutes'] >= (int) $weekDay['target_minutes'] ? 'is-done' : 'is-less')))
                    <div class="spv-detail-week-day {{ $weekState }}"><small>{{ $weekDay['label'] }}</small><strong>{{ $weekDay['requires_target'] || $weekDay['minutes'] > 0 ? $fmtHours((int) $weekDay['minutes']) : '—' }}</strong></div>
                @endforeach
            </div>

            <h3>Kegiatan hari ini</h3>
            @php($detailAgendas = collect($agendas ?? [])->filter(function ($item) use ($monitorDate) { $itemDate = data_get($item, 'scheduled_date'); return ! is_array($item) && $itemDate !== null && \Illuminate\Support\Carbon::parse($itemDate)->toDateString() === $monitorDate->toDateString(); })->values())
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
                            <em class="spv-detail-agenda-status">{{ $detailAgenda->status === 'done' ? 'Selesai' : ($detailRunning ? 'Berjalan' : 'Menunggu') }}</em>
                        </li>
                    @endforeach
                </ol>
            @endif

            <h3>Lead per tahap</h3>
            <div class="spv-detail-stages">
                @foreach(['lead_baru' => 'Baru', 'dihubungi' => 'Dihubungi', 'tatap_muka' => 'Tatap muka', 'survey' => 'Survey', 'utj' => 'UTJ'] as $stageKey => $stageCaption)
                    <div><strong>{{ $selectedSalesStageCounts[$stageKey] ?? 0 }}</strong><small>{{ $stageCaption }}</small></div>
                @endforeach
            </div>
            @if(($selectedSalesStaleCount ?? 0) > 0)<p class="spv-detail-stale">{{ $selectedSalesStaleCount }} lead Tatap muka/Survey tertunda.</p>@endif
            <div class="spv-detail-links">
                <a href="#sales-detail-agendas">Lihat semua kegiatan</a>
                <a href="#sales-detail-leads">Lihat semua lead</a>
            </div>
        </aside>
    @endif

    <div class="spv-filter-sheet-backdrop" x-show="filterSheetOpen" x-cloak @click.self="filterSheetOpen = false" @keydown.escape.window="filterSheetOpen = false">
        <form method="GET" class="spv-filter-sheet" action="{{ route('sales-pocketbook.index') }}">
            <div class="spv-filter-sheet-heading"><h3>Saring</h3><button type="button" @click="filterSheetOpen = false" aria-label="Tutup saringan">✕</button></div>
            @foreach(['period' => $filters['period'] ?? 'today', 'monitor_date' => $monitorDate->toDateString(), 'monitor_status' => $filters['monitor_status'] ?? null] as $hiddenName => $hiddenValue)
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

    @if($detailSalesId)
        <section id="sales-detail-agendas" class="spv-mon-all-tables">
            <h2>Semua kegiatan</h2>
            <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Kategori Aktivitas</th><th>Kegiatan</th><th>Lokasi</th><th>Hasil</th><th>Bukti</th><th>Status</th></tr></thead><tbody>
                @forelse($agendas as $agenda)
                    @php($isSummary = is_array($agenda))
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($isSummary ? data_get($agenda, 'date') : data_get($agenda, 'scheduled_date'))->format('d/m/Y') }}</td>
                        <td>{{ $isSummary ? 'Ringkasan kegiatan' : (data_get($agenda, 'sales_activity_category') ?: '-') }}</td>
                        <td>{{ $isSummary ? ((data_get($agenda, 'total_minutes', 0)).' / '.(data_get($agenda, 'target_minutes', 0)).' menit') : data_get($agenda, 'title') }}</td>
                        <td>{{ $isSummary ? '-' : (data_get($agenda, 'location') ?: '-') }}</td>
                        <td>{{ $isSummary ? ((data_get($agenda, 'activity_count', 0)).' kegiatan · '.(data_get($agenda, 'late_activity_count', 0)).' terlambat') : (data_get($agenda, 'activity_result') ?: '-') }}</td>
                        <td>
                            @if(! $isSummary)
                                @forelse(data_get($agenda, 'evidence', []) as $evidence)
                                    @if($evidence->purged_at)<span>Bukti foto telah dipindahkan ke arsip.</span>@else<a class="text-[#0000ee] underline" href="{{ route('sales-agendas.evidence.show', [$agenda, $evidence]) }}">{{ $evidence->original_name }}</a>@endif<br>
                                @empty
                                    -
                                @endforelse
                            @else
                                -
                            @endif
                        </td>
                        <td>{{ $isSummary ? (data_get($agenda, 'submitted') ? 'Terkirim' : 'Belum Terkirim') : (data_get($agenda, 'status') === 'done' ? 'Selesai' : 'Belum Selesai') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">Belum ada agenda pada periode ini.</td></tr>
                @endforelse
            </tbody></table></div><x-crm.pagination :collection="$agendas" :show-per-page="false" />
        </section>

        <section id="sales-detail-leads" class="spv-mon-all-tables">
            <h2>Semua lead</h2>
            <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Konsumen</th><th>Sumber</th><th>Kanal</th><th>Aktivitas</th><th>Status Lead</th><th>Aktivitas Terbaru</th><th>Status Sync</th><th>Aksi</th></tr></thead><tbody>@forelse($leads as $lead)<tr><td>{{ is_array($lead) ? \Illuminate\Support\Carbon::parse($lead['lead_date'])->format('d/m/Y') : $lead->lead_date->format('d/m/Y') }}</td><td>{{ is_array($lead) ? $lead['name'] : $lead->customer_name }}</td><td>{{ is_array($lead) ? '-' : $lead->effective_source }}</td><td>{{ is_array($lead) ? $lead['project_name'] : $lead->platform }}</td><td>{{ is_array($lead) ? '-' : $lead->campaign_name }}</td><td>{{ is_array($lead) ? $lead['stage'] : (\App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id) ? $lead->stageV3Label() : $lead->current_status?->label()) }}</td><td>{{ is_array($lead) ? $lead['last_active_at'] : ($lead->latest_activity_at?->format('d/m/Y H:i') ?? '-') }}</td><td>{{ is_array($lead) ? '-' : ($syncLabels[$lead->sync_status] ?? 'Belum Sync') }}</td><td>@if(! is_array($lead))<x-crm.button variant="text" size="sm" :href="route('sales-leads.show', $lead)">Detail</x-crm.button>@endif</td></tr>@empty<tr><td colspan="9">Belum ada lead pada periode ini.</td></tr>@endforelse</tbody></table></div><x-crm.pagination :collection="$leads" :show-per-page="false" />
        </section>
    @endif
</div>
@endsection
