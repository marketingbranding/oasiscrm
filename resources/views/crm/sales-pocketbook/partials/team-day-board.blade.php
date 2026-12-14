@php
    $mode = $mode ?? 'spv';
    $rowsOnly = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows'])->values();
    $rowsAll = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']->map(fn (array $row) => [$row, $group]));
    $todayJakarta = $todayJakarta ?? \Carbon\CarbonImmutable::today(config('app.timezone'));
    $isToday = $dayBoard['date']->isSameDay($todayJakarta);
    $nowMinutes = (int) $dayBoard['now']->hour * 60 + (int) $dayBoard['now']->minute;
    $nowLeft = max(0, min(100, (($nowMinutes - 420) / 720) * 100));
    $fmtHours = static fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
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
    $rowUrl = $rowUrl ?? fn (array $row): string => route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id'], 'detail_tab' => 'ringkasan']));
    $breakStart = $rowsOnly->firstWhere('break_start', fn ($value) => filled($value))['break_start'] ?? null;
    $breakEnd = $rowsOnly->firstWhere('break_end', fn ($value) => filled($value))['break_end'] ?? null;
    $breakLabel = $breakStart && $breakEnd ? str_replace(':', '.', substr((string) $breakStart, 0, 5)).'–'.str_replace(':', '.', substr((string) $breakEnd, 0, 5)) : null;
    $moreSuffix = static fn (int $count): string => $count > 3 ? ' +'.($count - 3).' lainnya' : '';
    $numberBoxes = [
        ['key' => 'belum', 'label' => 'belum kirim rencana', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values()],
        ['key' => 'kurang', 'label' => 'kirim, kurang dari target', 'rows' => $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values()],
        ['key' => 'tercapai', 'label' => 'kirim, target tercapai', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Tercapai')->values()],
    ];
    $statusGroups = [
        ['key' => 'belum', 'title' => 'Belum kirim rencana', 'rows' => $numberBoxes[0]['rows']],
        ['key' => 'kurang', 'title' => 'Kirim, kurang dari '.$dayBoard['target_label'], 'rows' => $numberBoxes[1]['rows']],
        ['key' => 'tercapai', 'title' => 'Kirim, target tercapai', 'rows' => $numberBoxes[2]['rows']],
        ['key' => 'bebas', 'title' => 'Hari bebas', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Hari bebas')->values()],
    ];
@endphp
<div class="spv-day-groups">
    @foreach($statusGroups as $groupBox)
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
                            <li class="spv-day-row {{ (int) ($detailSalesId ?? 0) === (int) $row['id'] ? 'is-selected' : '' }}" data-spv-sales-id="{{ $row['id'] }}" data-spv-sales-name="{{ $row['name'] }}">
                                <a class="spv-day-row-main" href="{{ $rowUrl($row) }}">
                                    <span class="spv-day-row-name"><strong>{{ $row['name'] }}</strong><small>{{ \Illuminate\Support\Str::after($groupForRow['title'] ?? '', 'Tim ') }}</small></span>
                                    <span class="spv-ruler">
                                        @if(filled($row['break_start'] ?? null) && filled($row['break_end'] ?? null))<span class="spv-ruler-break" style="left:{{ max(0, min(100, ($toMinutes($row['break_start']) - 420) / 720 * 100)) }}%;width:{{ max(2, ($toMinutes($row['break_end']) - $toMinutes($row['break_start'])) / 720 * 100) }}%"></span>@endif
                                        @foreach($row['agendas'] as $rulerAgenda)
                                            @php($block = $rulerBlock($rulerAgenda))
                                            @if($block)<span class="spv-ruler-block {{ $rulerAgenda->status === 'done' ? 'is-done' : 'is-pending' }}" style="left:{{ $block['left'] }}%;width:{{ $block['width'] }}%"></span>@endif
                                        @endforeach
                                        @if($isToday)<span class="spv-ruler-now" style="left:{{ $nowLeft }}%"></span>@endif
                                    </span>
                                    <span class="spv-day-row-meta">
                                        <strong>{{ $fmtHours((int) $row['minutes']) }} jam</strong>
                                        <small>{{ $row['status'] === 'Belum kirim' ? ($row['agenda_count'] > 0 ? 'masih draf' : 'belum ada rencana') : $row['completed_count'].' dari '.$row['agenda_count'].' selesai' }}</small>
                                    </span>
                                </a>
                                @if($mode === 'coordinator' || in_array((int) $row['id'], $actionSalesIds ?? [], true))
                                    <span class="team-day-row-actions">
                                        <button type="button" @click="$dispatch('team-remind', { ids: [{{ $row['id'] }}], reason: '{{ $row['status'] === 'Belum kirim' ? 'plan' : 'result' }}' })">Ingatkan</button>
                                        <button type="button" @click="$dispatch('team-activity', { salesId: {{ $row['id'] }} })">+ Kegiatan</button>
                                    </span>
                                @endif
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
        @if($isToday)<span><i class="is-now"></i>Sekarang {{ $dayBoard['now']->format('H.i') }}</span>@endif
        @if($breakLabel)<span><i class="is-break"></i>Jam istirahat {{ $breakLabel }}</span>@endif
    </div>
</div>
