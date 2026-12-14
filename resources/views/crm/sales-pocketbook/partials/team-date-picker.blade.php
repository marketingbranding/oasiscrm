@php
    $selectedDate = $selectedDate ?? $monitorDate;
    $dateParam = $dateParam ?? 'monitor_date';
    $open = (bool) ($open ?? false);
    $days = $calendar['days'];
    $lead = (int) \Carbon\CarbonImmutable::parse($days[0]['date'])->dayOfWeekIso - 1;
    $cellCount = $lead + count($days);
    $trail = (7 - ($cellCount % 7)) % 7;
    $buttonLabel = $selectedDate->locale('id')->translatedFormat('l, j F Y');
@endphp
<div class="team-date-picker" data-team-date-picker x-data="{ open: {{ $open ? 'true' : 'false' }} }"
     @keydown.escape.window="open = false" @click.outside="open = false">
    <button type="button" class="team-date-toggle" data-team-date-toggle @click="open = ! open" :aria-expanded="open" aria-haspopup="dialog">
        <span aria-hidden="true">📅</span> {{ $buttonLabel }} <span aria-hidden="true">▾</span>
    </button>
    <div class="team-date-popover" data-team-date-popover role="dialog" aria-label="Pilih tanggal" x-show="open" x-cloak>
        <div class="team-date-popover-head">
            <a href="{{ $query([$dateParam => $selectedDate->toDateString(), 'calendar' => $calendar['prev'], 'picker' => 1]) }}" aria-label="Bulan sebelumnya">‹</a>
            <strong>{{ $calendar['label'] }}</strong>
            <a href="{{ $query([$dateParam => $selectedDate->toDateString(), 'calendar' => $calendar['next'], 'picker' => 1]) }}" aria-label="Bulan berikutnya">›</a>
        </div>
        <div class="team-date-weekdays" aria-hidden="true">
            @foreach($calendar['weekdays'] as $weekday)
                <span>{{ $weekday }}</span>
            @endforeach
        </div>
        <div class="team-date-grid" data-team-date-grid>
            @for($blank = 0; $blank < $lead; $blank++)
                <span class="team-date-blank" aria-hidden="true"></span>
            @endfor
            @foreach($days as $day)
                @if($day['disabled'])
                    <span class="team-date-day is-{{ $day['state'] }} {{ $day['selected'] ? 'is-selected' : '' }} {{ $day['today'] ? 'is-today' : '' }}" aria-disabled="true" aria-label="{{ $day['aria'] }}" data-team-date-day>
                        <span>{{ $day['day'] }}</span>
                        @if($day['state'] !== 'weekend')<i class="team-date-dot is-{{ $day['state'] }}"></i>@endif
                    </span>
                @else
                    <a class="team-date-day is-{{ $day['state'] }} {{ $day['selected'] ? 'is-selected' : '' }} {{ $day['today'] ? 'is-today' : '' }}"
                       href="{{ $query([$dateParam => $day['date'], 'calendar' => $calendar['month'], 'picker' => null]) }}"
                       aria-label="{{ $day['aria'] }}" @if($day['selected']) aria-current="date" @endif data-team-date-day>
                        <span>{{ $day['day'] }}</span>
                        @if($day['state'] !== 'weekend' && $day['state'] !== 'off')<i class="team-date-dot is-{{ $day['state'] }}"></i>@endif
                    </a>
                @endif
            @endforeach
            @for($blank = 0; $blank < $trail; $blank++)
                <span class="team-date-blank" aria-hidden="true"></span>
            @endfor
        </div>
        <div class="team-date-legend" aria-hidden="true">
            <span><i class="team-date-dot is-done"></i>Semua kirim</span>
            <span><i class="team-date-dot is-partial"></i>Sebagian</span>
            <span><i class="team-date-dot is-missing"></i>Banyak belum</span>
        </div>
    </div>
</div>
