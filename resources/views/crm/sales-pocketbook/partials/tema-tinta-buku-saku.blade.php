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
    $firstIntermediateHour = (int) ceil($rangeStart / 120) * 120;
    if ($firstIntermediateHour <= $rangeStart) {
        $firstIntermediateHour += 120;
    }
    $formatTime = static fn (int $minutes): string => sprintf('%02d.%02d', intdiv($minutes, 60), $minutes % 60);
    $currentMinute = now(config('app.timezone'))->hour * 60 + now(config('app.timezone'))->minute;
    $currentPosition = max(0, min(100, (($currentMinute - $rangeStart) / $rangeLength) * 100));
    $isToday = $agendaDate->isToday();
    $yesterday = $agendaDate->subDay();
    $tomorrow = $agendaDate->addDay();
    $formatHours = static fn (int $minutes): string => \App\Support\SalesAgendaDurationFormatter::format($minutes);
    $summaryText = $receiptSummary['requires_target']
        ? 'Rencanamu '.$formatHours($normalMinutes).' dari '.$formatHours($targetMinutes).', '.($remainingMinutes > 0 ? 'kurang '.$formatHours($remainingMinutes) : 'target tercapai').'.'
        : 'Rencanamu '.$formatHours($normalMinutes).', tanpa target hari kerja.';
    $dateLabel = $agendaDate->locale('id')->translatedFormat('l, d M');
    $copyStoreUrl = route('sales-agendas.store');
    $yesterdayAgendaJson = $yesterdayAgendas->map(fn ($agenda): array => [
        'id' => $agenda->id,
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
        <p class="tema-tinta-kicker">Buku Saku {{ $isToday ? 'hari ini' : $dateLabel }}</p>
        <h1 id="tema-tinta-buku-saku-title">Halo, {{ Auth::user()->name }}</h1>
        <p>{{ $summaryText }}@if($missingPhotoCount > 0) <span class="tema-tinta-highlight">{{ $missingPhotoCount }} agenda belum ada foto.</span>@endif</p>
        @if($daySubmission)<p class="tema-tinta-submission-status">Sudah dikirim ke koordinator {{ $daySubmission->submitted_at?->format('H:i') }}@if($daySubmission->approval_status ?? false) · {{ $daySubmission->approval_status }}@endif</p>@endif
    </header>

    <nav class="tema-tinta-date-navigation" aria-label="Navigasi tanggal">
        <a href="{{ route('sales-agendas.index', ['work_date' => $yesterday->toDateString()]) }}">‹ Kemarin</a>
        <strong>{{ $dateLabel }}</strong>
        <a href="{{ route('sales-agendas.index', ['work_date' => $tomorrow->toDateString()]) }}">Besok ›</a>
        @if(! $isToday)<a href="{{ route('sales-agendas.index', ['work_date' => today(config('app.timezone'))->toDateString()]) }}">Hari ini</a>@endif
    </nav>

    <div class="tema-tinta-ruler" role="img" aria-label="Penggaris hari {{ $agendaDate->locale('id')->translatedFormat('l') }}, rentang {{ $formatTime($rangeStart) }} sampai {{ $formatTime($rangeEnd) }}, {{ $normalMinutes }} menit terencana">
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
            @if($agendaDate->isToday())<span class="tema-tinta-now-line" style="left: {{ $currentPosition }}%" aria-hidden="true"></span><span class="tema-tinta-now-label" style="left: {{ $currentPosition }}%">{{ $formatTime($currentMinute) }}</span>@endif
        </div>
        <div class="tema-tinta-ruler-hours">
            <span class="tema-tinta-ruler-hour-first">{{ $formatTime($rangeStart) }}</span>
            @for($hour = $firstIntermediateHour; $hour < $rangeEnd; $hour += 120)
                <span style="left: {{ (($hour - $rangeStart) / $rangeLength) * 100 }}%">{{ $formatTime($hour) }}</span>
            @endfor
            <span class="tema-tinta-ruler-hour-last">{{ $formatTime($rangeEnd) }}</span>
        </div>
        <div class="tema-tinta-ruler-legend" aria-label="Legenda penggaris"><span><i class="done"></i>Selesai</span><span><i class="running"></i>Berjalan</span><span><i></i>Rencana</span><span><i class="empty"></i>Kosong</span></div>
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
                <div><span class="tema-tinta-agenda-time">{{ $agenda->start_time && $agenda->end_time ? substr($agenda->start_time, 0, 5).'–'.substr($agenda->end_time, 0, 5) : 'Fleksibel' }} · {{ $formatHours((int) $agenda->duration_minutes) }}</span><h2>{{ $agenda->title }}</h2><p>{{ $agenda->location ?: 'Tempat belum diisi' }}</p></div>
                <div class="tema-tinta-agenda-actions"><span class="tema-tinta-status {{ $statusClass }}">{{ $statusLabel }}</span>@if(app(\App\Services\SalesAgendaReceiptService::class)->canEditDraft(auth()->user(), $agenda, $daySubmission !== null) || app(\App\Services\SalesAgendaReceiptService::class)->canEditSubmitted(auth()->user(), $agenda, $daySubmission !== null))<button type="button" class="tema-tinta-button tema-tinta-button--ink" data-agenda-edit data-agenda-id="{{ $agenda->id }}" data-agenda-update-url="{{ route($daySubmission !== null ? 'sales-agendas.submitted-plan.update' : 'sales-agendas.plan.update', $agenda) }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-category="{{ $agenda->sales_activity_category }}" data-agenda-start="{{ substr((string) $agenda->start_time, 0, 5) }}" data-agenda-end="{{ substr((string) $agenda->end_time, 0, 5) }}" data-agenda-location="{{ $agenda->location }}" @click="openAgendaEdit($event)">Ubah</button>@endif @if($isRunning)
                    @if($agenda->hasActiveEvidence())
                        <form method="POST" action="{{ route('sales-agendas.update', $agenda) }}">@csrf @method('PATCH')<input type="hidden" name="expected_updated_at" value="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}"><label class="sr-only" for="tema-tinta-result-{{ $agenda->id }}">Hasil {{ $agenda->title }}</label><input id="tema-tinta-result-{{ $agenda->id }}" name="activity_result" required placeholder="Hasil kegiatan">@error('photo')<p class="tema-tinta-error">{{ $message }}</p>@enderror @error('activity_result')<p class="tema-tinta-error">{{ $message }}</p>@enderror<button type="submit" class="tema-tinta-button tema-tinta-button--ink">Selesai</button></form>
                    @else
                        <a href="{{ route('sales-agendas.show', [$agenda, 'return_work_date' => $agendaDate->toDateString()]) }}#agenda-evidence" class="tema-tinta-button tema-tinta-button--highlight">Unggah foto bukti</a>
                    @endif
                @endif</div>
            </article>
        @empty
            <p class="tema-tinta-empty">Belum ada agenda di tanggal ini.</p>
        @endforelse
    </div>

    <div class="tema-tinta-add-actions">
        @if($yesterdayAgendaJson->isNotEmpty() && ! $daySubmission)
            <button type="button" class="tema-tinta-button tema-tinta-button--ink" data-tinta-copy-yesterday='@json($yesterdayAgendaJson)' data-copy-store-url="{{ $copyStoreUrl }}" data-copy-scheduled-date="{{ $agendaDate->toDateString() }}" @click="copyYesterdayAgenda($event)">Salin agenda kemarin</button>
        @endif
        <a class="tema-tinta-button tema-tinta-button--highlight tema-tinta-add-button" href="#agenda-input" data-tinta-add-agenda @click.prevent="openAgendaSheet($event)">+ Tambah agenda</a>
    </div>
    @if($receiptSummary['requires_target'] && ! $daySubmission)
        @if($normalMinutes >= $targetMinutes)
            <form method="POST" action="{{ route('sales-agendas.submit') }}" class="tema-tinta-submit-form">@csrf<input type="hidden" name="scheduled_date" value="{{ $agendaDate->toDateString() }}"><button type="submit" class="tema-tinta-button tema-tinta-button--highlight">Kirim ke koordinator</button></form>
        @else
            <div class="tema-tinta-submit-disabled">Kurang {{ $remainingMinutes }} menit lagi untuk mengirim (target minimal {{ $targetMinutes }} menit)</div>
        @endif
    @endif

    <div x-show="copyYesterdayOpen" x-cloak class="tema-tinta-copy-sheet" role="dialog" aria-modal="true" aria-labelledby="tema-tinta-copy-title">
        <div class="tema-tinta-copy-panel" x-ref="copyYesterdayPanel">
            <h2 id="tema-tinta-copy-title">Salin agenda kemarin</h2>
            <p>Pilih agenda yang ingin disalin ke hari ini.</p>
            <template x-for="agenda in copyYesterdayItems" :key="agenda.id">
                <label class="tema-tinta-copy-item"><input type="checkbox" :value="agenda.id" data-copy-yesterday-item checked><span x-text="`${agenda.start}–${agenda.end} · ${agenda.title}`"></span></label>
            </template>
            <div class="tema-tinta-copy-actions"><button type="button" class="tema-tinta-button tema-tinta-button--ink" @click="copyYesterdaySelected()">Salin ke hari ini</button><button type="button" class="tema-tinta-button" @click="closeCopyYesterday()">Batal</button></div>
            <p x-show="copyYesterdayResults" x-text="copyYesterdayResults ? `${copyYesterdayResults.copied} tersalin, ${copyYesterdayResults.rejected.length} ditolak: ${copyYesterdayResults.rejected.join('; ')}` : ''" role="status"></p>
        </div>
    </div>
    @include('crm.sales-pocketbook.partials.agenda-create-sheet')
</section>
