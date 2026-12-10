@php
    $monitorDate = $teamMonitoring['date'];
    $monitorSalesParameter = auth()->user()->isAdminCabang() ? 'sales_user_id' : 'sales_id';
    $monitorQuery = request()->except(['monitor_date', 'monitor_status', 'monitor_coordinator_id', 'page', 'lead_page', 'agenda_page']);
    $monitorUrl = fn (array $changes = []) => route('sales-pocketbook.index', array_filter(array_merge($monitorQuery, $changes), fn ($value) => filled($value)));
    $previousMonitorUrl = $monitorUrl(['monitor_date' => $monitorDate->subDay()->toDateString()]);
    $nextMonitorUrl = $monitorUrl(['monitor_date' => $monitorDate->addDay()->toDateString()]);
    $monitorStatus = request('monitor_status', 'all');
    $monitorCoordinator = request('monitor_coordinator_id');
    $formatTime = fn (?string $time): string => $time ? str_replace(':', '.', substr($time, 0, 5)) : '—';
    $toMinutes = static function (?string $time, int $fallback): int {
        if (blank($time)) {
            return $fallback;
        }

        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    };
    $rulerStart = $teamMonitoring['ruler']['start_minutes'];
    $rulerEnd = $teamMonitoring['ruler']['end_minutes'];
    $rulerLength = max(1, $rulerEnd - $rulerStart);
    $rulerLabels = collect($teamMonitoring['ruler']['labels']);
    $formatMinutes = fn (int $minutes): string => str_pad((string) intdiv($minutes, 60), 2, '0', STR_PAD_LEFT).'.'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    $monitorSalesUrl = fn (int $salesId): string => auth()->user()->hasPrimaryRole('sales_coordinator')
        ? $monitorUrl(['tab' => 'today', 'view' => 'detail', 'sales_id' => $salesId, 'detail_date' => $monitorDate->toDateString()])
        : $monitorUrl([$monitorSalesParameter => $salesId]);
    $belumKirimUrl = $monitorUrl(['monitor_status' => 'belum_kirim']);
    $attentionUrl = $monitorUrl(['tab' => 'lead', 'focus' => 'attention']);
@endphp
<section class="tema-tinta tema-tinta-monitoring-tim" data-tinta-screen="monitoring-tim" aria-labelledby="tema-tinta-monitoring-title">
    <header class="tema-tinta-monitoring-header">
        <div>
            <p class="tema-tinta-kicker">Hanya lihat</p>
            <h1 id="tema-tinta-monitoring-title">Monitoring tim</h1>
            <p class="tema-tinta-monitoring-summary">{{ $teamMonitoring['summary'] }}</p>
        </div>
        <div class="tema-tinta-date-navigation" aria-label="Navigasi tanggal monitoring">
            <a href="{{ $previousMonitorUrl }}" aria-label="Hari sebelumnya">←</a>
            <strong>{{ $monitorDate->locale('id')->translatedFormat('l, d F Y') }}</strong>
            <a href="{{ $nextMonitorUrl }}" aria-label="Hari berikutnya">→</a>
        </div>
    </header>

    <form method="GET" class="tema-tinta-monitoring-filters" aria-label="Saringan monitoring tim">
        @foreach(request()->except(['monitor_date', 'monitor_status', 'monitor_coordinator_id', 'page', 'lead_page', 'agenda_page']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        <input type="hidden" name="monitor_date" value="{{ $monitorDate->toDateString() }}">
        <label>Koordinator<select name="monitor_coordinator_id" class="sales-input" onchange="this.form.submit()"><option value="">Semua Koordinator</option>@foreach($teamMonitoring['coordinator_options'] as $coordinator)<option value="{{ $coordinator['id'] }}" @selected((string) $monitorCoordinator === (string) $coordinator['id'])>{{ $coordinator['title'] }}</option>@endforeach</select></label>
        <div class="tema-tinta-monitoring-chips" role="group" aria-label="Status rencana">
            @foreach(['all' => 'Semua', 'belum_kirim' => 'Belum kirim', 'kurang' => 'Kurang dari '.$teamMonitoring['target_label'], 'tercapai' => 'Tercapai'] as $value => $label)
                <button type="submit" name="monitor_status" value="{{ $value }}" aria-pressed="{{ $monitorStatus === $value ? 'true' : 'false' }}" class="{{ $monitorStatus === $value ? 'is-active' : '' }}">{{ $label }} <span class="tema-tinta-chip-count">{{ $value === 'all' ? $teamMonitoring['sales_count'] : $teamMonitoring['status_counts'][$value] }}</span></button>
            @endforeach
        </div>
        <noscript><button type="submit" class="tema-tinta-button tema-tinta-button--ink">Terapkan</button></noscript>
    </form>

    <div class="tema-tinta-monitoring-ruler-heading" aria-hidden="true"><span>Sales</span><span class="tema-tinta-monitoring-ruler-scale">@foreach($rulerLabels as $label)<span @if($loop->first) class="tema-tinta-monitoring-ruler-first" @elseif($loop->last) class="tema-tinta-monitoring-ruler-last" @else style="left: {{ (($label - $rulerStart) / $rulerLength) * 100 }}%" @endif>{{ $formatMinutes($label) }}</span>@endforeach</span><span>Total</span></div>
    <div class="tema-tinta-monitoring-groups">
        @forelse($teamMonitoring['groups'] as $group)
            <section class="tema-tinta-monitoring-group" aria-labelledby="tema-tinta-group-{{ $group['coordinator_id'] ?? 'lain' }}">
                <h2 id="tema-tinta-group-{{ $group['coordinator_id'] ?? 'lain' }}">{{ $group['title'] }}</h2>
                @foreach($group['rows'] as $row)
                    <article class="tema-tinta-monitoring-row">
                        <div class="tema-tinta-monitoring-person"><a href="{{ $monitorSalesUrl($row['id']) }}">{{ $row['name'] }}</a><small>{{ $row['agenda_count'] }} kegiatan · {{ $row['completed_count'] }} selesai</small></div>
                        <div class="tema-tinta-monitoring-track" role="img" aria-label="{{ $row['name'] }}: {{ $row['total_label'] }}, {{ $row['status'] }}">
                            @if($teamMonitoring['ruler']['current']['visible'])<span class="tema-tinta-monitoring-now-line" style="left: {{ $teamMonitoring['ruler']['current']['left'] }}%" aria-label="Sekarang {{ $teamMonitoring['ruler']['current']['label'] }}"></span>@endif
                            @foreach($row['agendas'] as $agenda)
                                @php
                                    $agendaStart = $toMinutes($agenda->start_time, $rulerStart);
                                    $agendaEnd = $toMinutes($agenda->end_time, $agendaStart + max(1, (int) $agenda->duration_minutes));
                                    $left = max(0, min(100, (($agendaStart - $rulerStart) / $rulerLength) * 100));
                                    $width = max(1, min(100 - $left, (($agendaEnd - $agendaStart) / $rulerLength) * 100));
                                @endphp
                                <a href="{{ route('sales-agendas.show', [$agenda, 'return_work_date' => $monitorDate->toDateString()]) }}" class="tema-tinta-monitoring-block {{ $agenda->status === 'done' ? 'is-done' : 'is-planned' }}" style="left: {{ $left }}%; width: {{ $width }}%" title="{{ $agenda->title }} · {{ $formatTime($agenda->start_time) }}–{{ $formatTime($agenda->end_time) }}"><span class="sr-only">{{ $agenda->title }}</span></a>
                            @endforeach
                        </div>
                        <strong class="tema-tinta-monitoring-minutes" data-counts="{{ $row['agenda_count'] }} kegiatan · {{ $row['completed_count'] }} selesai">{{ $row['total_label'] }}</strong>
                        <span class="tema-tinta-status {{ $row['status'] === 'Tercapai' ? 'is-done' : ($row['status'] === 'Belum kirim' ? 'is-missing' : ($row['status'] === 'Hari bebas' ? 'is-neutral' : 'is-planned')) }}">{{ $row['status'] }}</span>
                    </article>
                @endforeach
            </section>
        @empty
            <p class="tema-tinta-empty">Belum ada Sales dalam cakupan monitoring.</p>
        @endforelse
    </div>

    <aside class="tema-tinta-monitoring-attention" aria-labelledby="tema-tinta-attention-title">
        <h2 id="tema-tinta-attention-title">Perlu perhatian</h2>
        <div class="tema-tinta-monitoring-attention-grid">
            @if($teamMonitoring['attention']['without_agenda']->isNotEmpty())
                <div>
                    <strong>{{ $teamMonitoring['attention']['without_agenda']->count() }}</strong>
                    <span>sales belum punya agenda</span>
                    @foreach($teamMonitoring['attention']['without_agenda_preview'] as $row)
                        <a class="tema-tinta-monitoring-attention-name" href="{{ $monitorSalesUrl($row['id']) }}" title="{{ $row['name'] }}">{{ $row['name'] }}</a>
                    @endforeach
                    @if($teamMonitoring['attention']['without_agenda_remaining'] > 0)
                        <a href="{{ $belumKirimUrl }}">+{{ $teamMonitoring['attention']['without_agenda_remaining'] }} lainnya</a>
                    @endif
                </div>
            @endif
            @if($teamMonitoring['attention']['stale_leads']->isNotEmpty())
                <div>
                    <strong>{{ $teamMonitoring['attention']['stale_leads']->count() }}</strong>
                    <span>Lead perlu ditindaklanjuti</span>
                    @foreach($teamMonitoring['attention']['stale_by_sales_preview'] as $sales)
                        <span class="tema-tinta-monitoring-attention-name" title="{{ $sales['name'] }}">{{ $sales['name'] }} · {{ $sales['count'] }}</span>
                    @endforeach
                    @if($teamMonitoring['attention']['stale_by_sales_remaining'] > 0)
                        <a href="{{ $attentionUrl }}">+{{ $teamMonitoring['attention']['stale_by_sales_remaining'] }} lainnya</a>
                    @endif
                    <a href="{{ $attentionUrl }}">Lihat lead</a>
                </div>
            @endif
            @if($teamMonitoring['attention']['missing_evidence']->flatten()->isNotEmpty())
                <div>
                    <strong>{{ $teamMonitoring['attention']['missing_evidence']->flatten()->count() }}</strong>
                    <span>Kegiatan selesai tanpa foto</span>
                    @foreach($teamMonitoring['attention']['missing_evidence_by_sales_preview'] as $sales)
                        <a class="tema-tinta-monitoring-attention-name" href="{{ $monitorSalesUrl($sales['id']) }}" title="{{ $sales['name'] }}">{{ $sales['name'] }} · {{ $sales['count'] }}</a>
                    @endforeach
                    @if($teamMonitoring['attention']['missing_evidence_by_sales_remaining'] > 0)
                        <a href="{{ $attentionUrl }}">+{{ $teamMonitoring['attention']['missing_evidence_by_sales_remaining'] }} lainnya</a>
                    @endif
                </div>
            @endif
        </div>
        @if(auth()->user()->hasPrimaryRole('sales_coordinator') && auth()->user()->hasPermission('sales_pocketbook.manage_team') && $teamMonitoring['attention']['without_agenda']->isNotEmpty())
            <form method="POST" action="{{ route('coordinator-agenda-reminders.store') }}" class="tema-tinta-monitoring-reminder">@csrf @foreach($teamMonitoring['attention']['without_agenda'] as $row)<input type="hidden" name="sales_ids[]" value="{{ $row['id'] }}">@endforeach<button type="submit" class="tema-tinta-button tema-tinta-button--highlight">Ingatkan Sales tanpa kegiatan</button></form>
        @endif
    </aside>
</section>
