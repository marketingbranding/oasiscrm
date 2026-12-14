@php
    $rowsOnly = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows'])->values();
    $moreSuffix = static fn (int $count): string => $count > 3 ? ' +'.($count - 3).' lainnya' : '';
    $numberBoxes = [
        ['key' => 'belum', 'label' => 'belum kirim rencana', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Belum kirim')->values()],
        ['key' => 'kurang', 'label' => 'kirim, kurang dari target', 'rows' => $rowsOnly->filter(fn (array $row) => str_starts_with($row['status'], 'Kurang '))->values()],
        ['key' => 'tercapai', 'label' => 'kirim, target tercapai', 'rows' => $rowsOnly->filter(fn (array $row) => $row['status'] === 'Tercapai')->values()],
    ];
@endphp
<section class="spv-day-numbers" aria-label="Ringkasan rencana hari ini">
    @foreach($numberBoxes as $numberBox)
        <div class="spv-day-number is-{{ $numberBox['key'] }}">
            <strong>{{ $numberBox['rows']->count() }}</strong>
            <span>{{ $numberBox['label'] }}</span>
            <small>{{ $numberBox['rows']->take(3)->pluck('name')->implode(', ') }}{{ $moreSuffix($numberBox['rows']->count()) }}</small>
        </div>
    @endforeach
</section>
