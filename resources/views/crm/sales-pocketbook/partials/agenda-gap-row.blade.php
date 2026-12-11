@php
    $gapDurationLabel = \App\Support\SalesAgendaDurationFormatter::format(((int) $gapEnd) - ((int) $gapStart));
    $gapTimeLabel = sprintf('%02d.%02d–%02d.%02d', intdiv((int) $gapStart, 60), ((int) $gapStart) % 60, intdiv((int) $gapEnd, 60), ((int) $gapEnd) % 60);
@endphp
<li class="sales-agenda-gap-row">
    <span>Jam kosong {{ $gapTimeLabel }} · {{ $gapDurationLabel }}</span>
    @if($withFillButton ?? false)
        <button type="button" class="sales-agenda-gap-fill" data-gap-start="{{ sprintf('%02d:%02d', intdiv((int) $gapStart, 60), ((int) $gapStart) % 60) }}" data-gap-end="{{ sprintf('%02d:%02d', intdiv((int) $gapEnd, 60), ((int) $gapEnd) % 60) }}" @click="openAgendaGap($event)">+ Isi</button>
    @endif
</li>
