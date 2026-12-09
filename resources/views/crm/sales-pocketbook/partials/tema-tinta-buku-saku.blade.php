@php
    $activeAgendas = $agendas->filter(fn ($agenda): bool => ! in_array($agenda->status, ['cancelled', 'rescheduled'], true));
    $normalMinutes = (int) $receiptSummary['normal_minutes'];
    $targetMinutes = (int) $receiptSummary['target_minutes'];
    $remainingMinutes = max(0, $targetMinutes - $normalMinutes);
    $missingPhotoCount = $activeAgendas->filter(fn ($agenda): bool => ! $agenda->hasActiveEvidence())->count();
    $toMinutes = static function (?string $time): ?int {
        if (blank($time)) {
            return null;
        }
        [$hour, $minute] = array_map('intval', explode(':', substr($time, 0, 5)));
        return ($hour * 60) + $minute;
    };
    $timedAgendas = $activeAgendas->filter(fn ($agenda): bool => filled($agenda->start_time) && filled($agenda->end_time));
    $rangeStart = $timedAgendas->map(fn ($agenda): ?int => $toMinutes($agenda->start_time))->filter()->min();
    $rangeEnd = $timedAgendas->map(fn ($agenda): ?int => $toMinutes($agenda->end_time))->filter()->max();
    $rangeStart ??= 8 * 60;
    $rangeEnd ??= 17 * 60;
    $rangeStart = min($rangeStart, 8 * 60);
    $rangeEnd = max($rangeEnd, 17 * 60);
    $rangeLength = max(1, $rangeEnd - $rangeStart);
    $formatTime = static fn (int $minutes): string => sprintf('%02d.%02d', intdiv($minutes, 60), $minutes % 60);
    $currentMinute = now(config('app.timezone'))->hour * 60 + now(config('app.timezone'))->minute;
    $currentPosition = max(0, min(100, (($currentMinute - $rangeStart) / $rangeLength) * 100));
    $summaryText = $receiptSummary['requires_target']
        ? 'Rencanamu '.$normalMinutes.' dari '.$targetMinutes.' menit, '.($remainingMinutes > 0 ? 'kurang '.$remainingMinutes.' menit' : 'target tercapai').'.'
        : 'Rencanamu '.$normalMinutes.' menit, tanpa target hari kerja.';
    $yesterdayAgendaJson = $yesterdayAgendas->map(fn ($agenda): array => [
        'category' => $agenda->sales_activity_category,
        'title' => $agenda->title,
        'start' => $agenda->start_time ? substr((string) $agenda->start_time, 0, 5) : '',
        'end' => $agenda->end_time ? substr((string) $agenda->end_time, 0, 5) : '',
        'duration' => $agenda->duration_minutes,
        'location' => $agenda->location,
    ])->values();
@endphp

<section class="tema-tinta-buku-saku" data-tinta-screen="main" aria-labelledby="tema-tinta-buku-saku-title">
    <header class="tema-tinta-intro">
        <p class="tema-tinta-kicker">Buku Saku hari ini</p>
        <h1 id="tema-tinta-buku-saku-title">Halo, {{ Auth::user()->name }}</h1>
        <p>{{ $summaryText }}@if($missingPhotoCount > 0) <span class="tema-tinta-highlight">{{ $missingPhotoCount }} agenda belum ada foto.</span>@endif</p>
    </header>

    <div class="tema-tinta-ruler" role="img" aria-label="Penggaris hari {{ $agendaDate->locale('id')->translatedFormat('l') }}, rentang {{ $formatTime($rangeStart) }} sampai {{ $formatTime($rangeEnd) }}, {{ $normalMinutes }} menit terencana">
        <div class="tema-tinta-ruler-scale"><span>{{ $formatTime($rangeStart) }}</span><span>{{ $formatTime($rangeEnd) }}</span></div>
        <div class="tema-tinta-ruler-track">
            @foreach($activeAgendas as $agenda)
                @if(filled($agenda->start_time) && filled($agenda->end_time))
                    @php
                        $start = $toMinutes($agenda->start_time);
                        $end = $toMinutes($agenda->end_time);
                        $left = max(0, (($start - $rangeStart) / $rangeLength) * 100);
                        $width = max(1, (($end - $start) / $rangeLength) * 100);
                        $isRunning = $agenda->status !== 'done' && $agendaDate->isToday() && $currentMinute >= $start && $currentMinute <= $end;
                    @endphp
                    <a href="{{ route('sales-agendas.show', [$agenda, 'return_work_date' => $agendaDate->toDateString()]) }}" class="tema-tinta-ruler-block {{ $agenda->status === 'done' ? 'is-done' : 'is-planned' }} {{ $isRunning ? 'is-running' : '' }}" style="left: {{ $left }}%; width: {{ $width }}%" title="{{ $agenda->title }} · {{ $formatTime($start) }}–{{ $formatTime($end) }}"><span class="sr-only">{{ $agenda->title }}</span></a>
                @endif
            @endforeach
            @if($agendaDate->isToday())<span class="tema-tinta-now-line" style="left: {{ $currentPosition }}%" aria-hidden="true"></span>@endif
        </div>
    </div>

    <div class="tema-tinta-agenda-list" aria-label="Agenda hari ini">
        @forelse($activeAgendas as $agenda)
            @php
                $isRunning = $agenda->status !== 'done' && $agendaDate->isToday() && $toMinutes($agenda->start_time) !== null && $currentMinute >= $toMinutes($agenda->start_time) && $currentMinute <= $toMinutes($agenda->end_time);
                [$statusLabel, $statusClass] = match ($agenda->status) {
                    'done' => ['Selesai', 'is-done'],
                    'confirmed' => ['Dikonfirmasi', 'is-confirmed'],
                    default => [$isRunning ? 'Berjalan' : 'Terjadwal', $isRunning ? 'is-running' : 'is-planned'],
                };
            @endphp
            <article class="tema-tinta-agenda-card {{ $isRunning ? 'is-running' : '' }} {{ $agenda->status === 'done' ? 'is-done' : '' }}">
                <div><span class="tema-tinta-agenda-time">{{ $agenda->start_time && $agenda->end_time ? substr($agenda->start_time, 0, 5).'–'.substr($agenda->end_time, 0, 5) : 'Fleksibel' }} · {{ $agenda->duration_minutes }} menit</span><h2>{{ $agenda->title }}</h2><p>{{ $agenda->location ?: 'Tempat belum diisi' }}</p></div>
                <div class="tema-tinta-agenda-actions"><span class="tema-tinta-status {{ $statusClass }}">{{ $statusLabel }}</span>@if($isRunning)<form method="POST" action="{{ route('sales-agendas.update', $agenda) }}">@csrf @method('PATCH')<input type="hidden" name="expected_updated_at" value="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}"><label class="sr-only" for="tema-tinta-result-{{ $agenda->id }}">Hasil {{ $agenda->title }}</label><input id="tema-tinta-result-{{ $agenda->id }}" name="activity_result" required placeholder="Hasil kegiatan"><button type="submit" class="tema-tinta-button tema-tinta-button--ink">Selesai</button></form>@endif</div>
            </article>
        @empty
            <p class="tema-tinta-empty">Belum ada agenda hari ini.</p>
        @endforelse
    </div>

    <div class="tema-tinta-add-actions">
        <button type="button" class="tema-tinta-button tema-tinta-button--ink" data-tinta-copy-yesterday='@json($yesterdayAgendaJson)' @click="copyYesterdayAgenda($event)">Salin agenda kemarin</button>
        <a class="tema-tinta-button tema-tinta-button--highlight tema-tinta-add-button" href="#agenda-input" data-tinta-add-agenda @click.prevent="openAgendaSheet($event)">+ Tambah agenda</a>
    </div>
    @if($receiptSummary['requires_target'] && $normalMinutes >= $targetMinutes && ! $daySubmission)
        <form method="POST" action="{{ route('sales-agendas.submit') }}" class="tema-tinta-submit-form">@csrf<input type="hidden" name="scheduled_date" value="{{ $agendaDate->toDateString() }}"><button type="submit" class="tema-tinta-button tema-tinta-button--highlight">Kirim ke koordinator</button></form>
    @endif
</section>
