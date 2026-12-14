@php
    $rowsAll = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']);
    $projectNames = $salesProjectNames ?? collect();
    $coordinatorLabels = $salesCoordinatorLabels ?? collect();
    $directSpvLabel = \App\Services\SupervisorSalesMonitoringService::DIRECT_COORDINATOR_LABEL;
    $directBmLabel = \App\Services\SupervisorSalesMonitoringService::BM_DIRECT_LABEL;
    $todayJakarta = \Carbon\CarbonImmutable::today(config('app.timezone'));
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
    $breakStart = $rowsAll->firstWhere('break_start', fn ($value) => filled($value))['break_start'] ?? null;
    $breakEnd = $rowsAll->firstWhere('break_end', fn ($value) => filled($value))['break_end'] ?? null;
    $breakLabel = $breakStart && $breakEnd ? str_replace(':', '.', substr((string) $breakStart, 0, 5)).'–'.str_replace(':', '.', substr((string) $breakEnd, 0, 5)) : null;
    $subTitle = static function (int $salesId) use ($coordinatorLabels, $directSpvLabel, $directBmLabel): string {
        $labels = collect($coordinatorLabels[$salesId] ?? [])->filter(fn ($name): bool => filled($name))->values();
        if ($labels->isEmpty()) {
            return 'Langsung ke SPV';
        }
        if ($labels->contains($directBmLabel)) {
            return 'Langsung ke BM';
        }
        if ($labels->contains($directSpvLabel)) {
            return 'Langsung ke SPV';
        }

        return $labels->implode(', ');
    };
    $projects = $rowsAll
        ->groupBy(fn (array $row): string => $projectNames[(int) $row['id']] ?? 'Proyek belum ditentukan')
        ->sortKeys();
@endphp
<div class="bm-day-groups">
    @foreach($projects as $projectName => $projectRows)
        @php
            $submitted = $projectRows->filter(fn (array $row): bool => $row['requires_target'] && $row['submitted'])->count();
            $requires = $projectRows->where('requires_target', true)->count();
        @endphp
        <section class="bm-day-project" aria-label="{{ $projectName }}">
            <h2>{{ $projectName }} · {{ $submitted }} dari {{ $requires }} kirim</h2>
            @foreach($projectRows->groupBy(fn (array $row): string => $subTitle((int) $row['id'])) as $coordinatorTitle => $rows)
                <div class="bm-day-group">
                    <h3>{{ $coordinatorTitle }}</h3>
                    <div class="spv-ruler-head spv-day-ruler-head"><span></span><span class="spv-ruler-head-scale">@foreach(range(7, 19, 2) as $hour)<span style="left:{{ (($hour - 7) / 12) * 100 }}%">{{ sprintf('%02d', $hour) }}</span>@endforeach</span><span class="spv-ruler-head-meta"></span></div>
                    <ol class="spv-day-rows">
                        @foreach($rows as $row)
                            <li class="spv-day-row {{ (int) ($detailSalesId ?? 0) === (int) $row['id'] ? 'is-selected' : '' }}" data-spv-sales-id="{{ $row['id'] }}" data-spv-sales-name="{{ $row['name'] }}">
                                <a class="spv-day-row-main" href="{{ $rowUrl($row) }}">
                                    <span class="spv-day-row-name"><strong>{{ $row['name'] }}</strong><small>{{ $row['status'] }}</small></span>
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
                                @if(in_array((int) $row['id'], $actionSalesIds ?? [], true))
                                    <span class="team-day-row-actions">
                                        <button type="button" @click="$dispatch('team-remind', { ids: [{{ $row['id'] }}], reason: '{{ $row['status'] === 'Belum kirim' ? 'plan' : 'result' }}' })">Ingatkan</button>
                                        <button type="button" @click="$dispatch('team-activity', { salesId: {{ $row['id'] }} })">+ Kegiatan</button>
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach
        </section>
    @endforeach
    <div class="spv-ruler-legend">
        <span><i class="is-done"></i>Selesai</span>
        <span><i class="is-pending"></i>Belum selesai</span>
        @if($isToday)<span><i class="is-now"></i>Sekarang {{ $dayBoard['now']->format('H.i') }}</span>@endif
        @if($breakLabel)<span><i class="is-break"></i>Jam istirahat {{ $breakLabel }}</span>@endif
    </div>
</div>
