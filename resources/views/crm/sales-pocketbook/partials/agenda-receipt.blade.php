@php
    $today = \Carbon\CarbonImmutable::today(config('app.timezone'));
    $isWeekendDay = $receiptSummary['is_weekend'];
    $isFreeDay = $receiptSummary['schedule']['is_free_day'];
    $isWeekend = $isWeekendDay;
    $freeDayLabel = $isWeekendDay ? 'akhir pekan' : 'hari libur';
    $freeDayTitle = $isWeekendDay ? 'Akhir pekan' : 'Hari libur';
    $isAllAgendas = ($agendaView ?? 'day') === 'all';
    $visibleAgendas = $agendas->reject(fn ($agenda): bool => $agenda->status === 'cancelled');
    $cancelledAgendas = $agendas->filter(fn ($agenda): bool => $agenda->status === 'cancelled');
    $hasDraftAgendas = ! $isAllAgendas && ! $daySubmission && ! $isFreeDay && $agendas->contains(fn ($agenda): bool => $agenda->status === 'planned');
    $hasCompletedAgendas = ! $isAllAgendas && ! $daySubmission && ! $isFreeDay && $visibleAgendas->isNotEmpty() && $visibleAgendas->every(fn ($agenda): bool => $agenda->status === 'done');
    $agendaService = app(\App\Services\SalesAgendaReceiptService::class);
    $isToday = $agendaDate->isSameDay($today);
    $tomorrow = $today->addDay();
    $isTomorrow = $agendaDate->isSameDay($tomorrow);
    $agendaSectionLabelId = $isWeekendDay ? 'agenda-weekend-title' : ($isFreeDay ? 'agenda-free-day-title' : 'agenda-workspace-title');
    $schedule = $receiptSummary['schedule'];
    $agendaStatuses = [
        'planned' => ['Menunggu', 'pending'],
        'confirmed' => ['Dikonfirmasi', 'success'],
        'done' => ['Selesai', 'success'],
        'cancelled' => ['Dibatalkan', 'inactive'],
        'rescheduled' => ['Ditunda ke besok', 'warning'],
    ];
    $toMinutes = static function (?string $time): int {
        [$hours, $minutes] = array_map('intval', explode(':', substr((string) $time, 0, 5)));

        return ($hours * 60) + $minutes;
    };
    $validNormalAgendas = $agendas->filter(fn ($agenda): bool => ! $agenda->is_outside_schedule && ! in_array($agenda->status, ['cancelled', 'rescheduled'], true));
    $buildTimelineRows = function ($items) use ($toMinutes, $isFreeDay, $schedule): array {
        $rows = [];
        $previousEnd = null;
        $sorted = $items->sortBy(fn ($agenda): int => filled($agenda->start_time) ? $toMinutes((string) $agenda->start_time) : PHP_INT_MAX)->values();
        foreach ($sorted as $agenda) {
            $start = filled($agenda->start_time) ? $toMinutes((string) $agenda->start_time) : null;
            $end = filled($agenda->end_time) ? $toMinutes((string) $agenda->end_time) : null;
            if ($start !== null && $previousEnd !== null && ! $isFreeDay && $start - $previousEnd >= 15) {
                $isExactBreak = $previousEnd === $toMinutes((string) $schedule['break_start']) && $start === $toMinutes((string) $schedule['break_end']);
                $rows[] = ['type' => $isExactBreak ? 'break' : 'gap', 'start' => $previousEnd, 'end' => $start];
            }
            $rows[] = ['type' => 'agenda', 'agenda' => $agenda];
            if ($end !== null) {
                $previousEnd = $previousEnd === null ? $end : max($previousEnd, $end);
            }
        }

        return $rows;
    };
    $lastEnd = $validNormalAgendas->filter(fn ($agenda): bool => filled($agenda->end_time))->max(fn ($agenda): int => $toMinutes((string) $agenda->end_time));
    $formatMinutes = static function (?int $minutes): string {
        $minutes ??= 0;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    };
    $formatHours = static fn (?int $minutes): string => \App\Support\SalesAgendaDurationFormatter::format($minutes);
    $remainingHalfHours = (int) ceil(((int) ($receiptSummary['remaining_minutes'] ?? 0)) / 30);
    $remainingHoursLabel = $remainingHalfHours % 2 === 0 ? (string) intdiv($remainingHalfHours, 2) : intdiv($remainingHalfHours, 2).',5';
    $isBreakAgenda = static function ($agenda) use ($isFreeDay, $schedule, $toMinutes): bool {
        if ($isFreeDay || blank($agenda->start_time) || blank($agenda->end_time)) {
            return false;
        }

        return $toMinutes((string) $agenda->start_time) < $toMinutes((string) $schedule['break_end'])
            && $toMinutes((string) $agenda->end_time) > $toMinutes((string) $schedule['break_start']);
    };
    $effectiveIntervalMinutes = static function (?int $startMinute, ?int $endMinute) use ($isFreeDay, $schedule): int {
        if ($startMinute === null || $endMinute === null) {
            return 0;
        }

        $duration = max(0, $endMinute - $startMinute);
        if ($duration === 0 || $isFreeDay || ! ($schedule['break_excluded'] ?? false)) {
            return $duration;
        }

        $breakStart = $schedule['break_start'] ? (int) substr($schedule['break_start'], 0, 2) * 60 + (int) substr($schedule['break_start'], 3, 2) : 0;
        $breakEnd = $schedule['break_end'] ? (int) substr($schedule['break_end'], 0, 2) * 60 + (int) substr($schedule['break_end'], 3, 2) : 0;

        return max(0, $duration - max(0, min($endMinute, $breakEnd) - max($startMinute, $breakStart)));
    };
    $freeMinutes = ! $isFreeDay && $lastEnd ? $effectiveIntervalMinutes($lastEnd, $toMinutes($schedule['end_time'])) : 0;
    $agendaSlotData = $agendas->map(fn ($agenda): array => [
        'id' => $agenda->id,
        'startTime' => $agenda->start_time ? substr((string) $agenda->start_time, 0, 5) : null,
        'endTime' => $agenda->end_time ? substr((string) $agenda->end_time, 0, 5) : null,
        'durationMinutes' => $agenda->duration_minutes,
        'status' => $agenda->status,
        'isOutsideSchedule' => (bool) $agenda->is_outside_schedule,
    ])->values()->all();
    $defaultDuration = (int) old('duration_minutes', 30);
    $hasOldStart = filled(old('start_time'));
    $defaultStartMinutes = $hasOldStart
        ? $toMinutes((string) old('start_time'))
        : ($isFreeDay ? null : ($lastEnd ?: $toMinutes($schedule['start_time'])));
    if (! $hasOldStart && ! $isFreeDay && $defaultStartMinutes !== null) {
        $breakStart = $toMinutes((string) $schedule['break_start']);
        $breakEnd = $toMinutes((string) $schedule['break_end']);
        if (($defaultStartMinutes >= $breakStart && $defaultStartMinutes < $breakEnd)
            || ($defaultStartMinutes < $breakStart && $defaultStartMinutes + $defaultDuration > $breakStart)) {
            $defaultStartMinutes = $breakEnd;
        }
    }
    $defaultEndMinutes = $defaultStartMinutes !== null ? $defaultStartMinutes + $defaultDuration : null;
    $defaultStart = $defaultStartMinutes !== null ? $formatMinutes($defaultStartMinutes) : '';
    $defaultEnd = $defaultEndMinutes !== null ? $formatMinutes($defaultEndMinutes) : '';
    $defaultRemaining = ! $isFreeDay && $defaultEndMinutes !== null
        ? max(0, $receiptSummary['target_minutes'] - $receiptSummary['normal_minutes'] - $effectiveIntervalMinutes($defaultStartMinutes, $defaultEndMinutes))
        : null;
    $breakExcludedNote = ($schedule['break_excluded'] ?? false)
        ? ' · Jam istirahat '.str_replace(':', '.', substr((string) $schedule['break_start'], 0, 5)).'–'.str_replace(':', '.', substr((string) $schedule['break_end'], 0, 5)).' tidak dihitung'
        : '';
@endphp

<section id="agenda-list" class="sales-receipt-workspace {{ $daySubmission ? 'is-submitted-mode' : '' }}" aria-labelledby="{{ $agendaSectionLabelId }}">
    @if($isWeekendDay)
        <span id="agenda-weekend-title" class="sr-only">Rencana akhir pekan</span>
    @elseif($isFreeDay)
        <span id="agenda-free-day-title" class="sr-only">Rencana hari libur</span>
    @else
        <span id="agenda-workspace-title" class="sr-only">Rencana Harian Sales {{ $agendaDate->locale('id')->translatedFormat('l, d M Y') }}</span>
    @endif
    @include('crm.sales-pocketbook.partials.agenda-week-navigation')

    @if(! $project)
        <div class="sales-receipt-warning" role="alert">
            Proyek utama belum ditentukan. Hubungi admin untuk menetapkan proyek sebelum membuat agenda.
        </div>
    @endif

    @if($isAllAgendas)
        @include('crm.sales-pocketbook.partials.agenda-history')
    @elseif($isFreeDay && ! $daySubmission && $agendas->isNotEmpty())
        @include('crm.sales-pocketbook.partials.agenda-weekend-list', ['freeDayLabel' => $freeDayLabel])
    @else
        @if($daySubmission)
            <div class="sales-submitted-plan {{ $isFreeDay ? 'is-weekend' : '' }}" data-tour-target="work-summary" data-sales-submitted-plan>
                <div class="sales-receipt-desk">
                <div class="sales-receipt-paper sales-receipt-inline-paper sales-submitted-receipt">
                    <div class="sales-receipt-stamp-host" data-sales-receipt-stamp-host data-stamp-date="{{ $agendaDate->toDateString() }}" aria-hidden="true">
                        <span class="sales-receipt-stamp" data-sales-stamp="terkirim">TERKIRIM {{ rtrim(rtrim(number_format($receiptSummary['normal_minutes'] / 60, 1, '.', ''), '0'), '.') }} JAM</span>
                    </div>
                    <div class="sales-receipt-paper-heading sales-receipt-heading--stamped">
                        <span class="sales-receipt-paper-date">{{ $agendaDate->locale('id')->translatedFormat('l, d M Y') }}@if($isFreeDay) · {{ strtoupper($freeDayLabel) }}@endif</span>
                        <strong>Rencana terkirim, {{ $daySubmission->submitted_at?->format('H.i') ?: '-' }}</strong>
                    </div>
                    <p class="sales-receipt-inline-summary">{{ $validNormalAgendas->count() }} kegiatan, total {{ $formatHours($receiptSummary['normal_minutes']) }}</p>
                    <ol class="sales-receipt-inline-list">
                        @foreach($validNormalAgendas as $submittedAgenda)
                            <li><span>{{ $submittedAgenda->start_time && $submittedAgenda->end_time ? str_replace(':', '.', substr((string) $submittedAgenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $submittedAgenda->end_time, 0, 5)) : 'Fleksibel' }}</span><strong>{{ $submittedAgenda->title }}</strong><span>{{ $formatHours((int) $submittedAgenda->duration_minutes) }}</span></li>
                        @endforeach
                    </ol>
                </div>
                </div>
                <div class="sales-agenda-rows-box sales-submitted-activities">
                    <div class="sales-submitted-activities-heading"><h4>Kegiatan hari ini</h4><span>Ketuk Ubah untuk lapor hasil</span></div>
                    <ol class="sales-submitted-list">
                        @foreach($buildTimelineRows($visibleAgendas) as $timelineRow)
                            @if($timelineRow['type'] === 'break')
                                <li class="sales-agenda-break-row">Istirahat {{ sprintf('%02d.%02d–%02d.%02d', intdiv($timelineRow['start'], 60), $timelineRow['start'] % 60, intdiv($timelineRow['end'], 60), $timelineRow['end'] % 60) }}</li>
                            @elseif($timelineRow['type'] === 'gap')
                                @include('crm.sales-pocketbook.partials.agenda-gap-row', ['gapStart' => $timelineRow['start'], 'gapEnd' => $timelineRow['end'], 'withFillButton' => false])
                            @else
                                @php
                                    $agenda = $timelineRow['agenda'];
                                    $isRunning = false;
                                    if ($agenda->start_time && $agenda->end_time && $agenda->scheduled_date) {
                                        $startsAt = \Carbon\CarbonImmutable::parse($agenda->scheduled_date->format('Y-m-d').' '.substr((string) $agenda->start_time, 0, 5), config('app.timezone'));
                                        $endsAt = \Carbon\CarbonImmutable::parse($agenda->scheduled_date->format('Y-m-d').' '.substr((string) $agenda->end_time, 0, 5), config('app.timezone'));
                                        $isRunning = $agenda->status !== 'done' && now(config('app.timezone'))->betweenIncluded($startsAt, $endsAt);
                                    }
                                    [$submittedStatusLabel, $submittedStatusVariant] = $isRunning ? ['Berjalan', 'info'] : ($agendaStatuses[$agenda->status] ?? [ucfirst(str_replace('_', ' ', $agenda->status)), 'neutral']);
                                    $submittedShowDelete = $agenda->is_outside_schedule && in_array($agenda->status, ['planned', 'done'], true);
                                    $submittedDeleteLabel = $agenda->status === 'done' || filled($agenda->activity_result) || $agenda->hasActiveEvidence() ? 'Batalkan' : 'Hapus';
                                    $submittedExtraLabels = [];
                                    if ($agenda->is_outside_schedule) {
                                        $submittedExtraLabels[] = 'Kegiatan tambahan · di luar target';
                                    }
                                    if ($isBreakAgenda($agenda)) {
                                        $submittedExtraLabels[] = 'Kegiatan jam istirahat';
                                    }
                                @endphp
                                @include('crm.sales-pocketbook.partials.agenda-row', [
                                    'agenda' => $agenda,
                                    'showStatus' => true,
                                    'statusLabel' => $submittedStatusLabel,
                                    'statusClass' => $isRunning ? 'is-running' : (in_array($agenda->status, ['done', 'confirmed'], true) ? 'is-done' : 'is-pending'),
                                    'showDelete' => $submittedShowDelete,
                                    'deleteLabel' => $submittedDeleteLabel,
                                    'canEdit' => ! $submittedShowDelete && $agendaService->canEditSubmitted(auth()->user(), $agenda, true),
                                    'updateUrl' => route('sales-agendas.submitted-plan.update', $agenda),
                                    'deleteUrl' => route('sales-agendas.plan.destroy', $agenda),
                                    'deleteCancel' => $agenda->status === 'done' || filled($agenda->activity_result) || $agenda->hasActiveEvidence() ? 'true' : 'false',
                                    'categorySuffix' => implode(' · ', $submittedExtraLabels),
                                    'submittedRow' => true,
                                    'isBreak' => $isBreakAgenda($agenda),
                                ])
                            @endif
                        @endforeach
                    </ol>
                </div>
                @if($isFreeDay)<div class="sales-receipt-weekend-total"><span>TOTAL {{ $receiptSummary['normal_minutes'] }} menit</span><span>TANPA TARGET</span></div>@endif
                @include('crm.sales-pocketbook.partials.cancelled-agenda-summary', ['cancelledAgendas' => $cancelledAgendas])
            </div>
            @if($project)
                <div id="agenda-input" class="sales-receipt-add-panel sales-reference-bottom-action sales-receipt-bottom-bar" data-tour-target="add-plan-action"><button type="button" class="sales-receipt-add-trigger" @click="openAgendaSheet($event)" aria-haspopup="dialog" aria-controls="sales-agenda-create-sheet"><span>+ Tambah agenda tambahan</span></button></div>
            @endif
        @else
            <section class="sales-reference-summary {{ $isFreeDay ? 'is-weekend' : '' }}" aria-label="Ringkasan {{ $isFreeDay ? $freeDayLabel : 'jam kerja harian' }}" data-tour-target="work-summary">
                @if($isFreeDay)
                    <div class="sales-reference-summary-heading"><span>{{ $freeDayTitle }} · bebas</span><strong>Tanpa target</strong><small>Jam dan durasi bebas · buat rencana bila ada usaha ekstra</small><b class="sales-weekend-inline-stamp">{{ strtoupper($freeDayTitle) }}</b></div>
                @else
                     <div class="sales-reference-summary-heading"><span>Target {{ $agendaDate->locale('id')->translatedFormat('l') }}: minimal {{ $formatHours($receiptSummary['target_minutes']) }}</span><strong>Minimal {{ $receiptSummary['target_minutes'] }} menit</strong><small>Agenda boleh di jam berapa saja{{ $breakExcludedNote }}</small></div>
                    <div class="sales-reference-progress"><div><span>{{ $formatHours($receiptSummary['normal_minutes']) }} / {{ $formatHours($receiptSummary['target_minutes']) }}</span><strong>target hari ini</strong></div><div class="sales-reference-progress-track" role="progressbar" aria-label="Progress rencana hari ini" aria-valuemin="0" aria-valuemax="{{ $receiptSummary['target_minutes'] }}" aria-valuenow="{{ $receiptSummary['normal_minutes'] }}"><span style="width: {{ min(100, ($receiptSummary['normal_minutes'] / max(1, $receiptSummary['target_minutes'])) * 100) }}%"></span></div></div>
                @endif
            </section>
             @if($hasCompletedAgendas)
                  <div class="sales-reference-empty sales-reference-complete-list sales-agenda-rows-box" data-tour-target="agenda-row" role="status">
                      <div class="sales-agenda-rows-box-heading"><strong>Rencana hari ini</strong><span>Semua kegiatan sudah selesai. Kirim ke koordinator bila target tercapai.</span></div>
                      <ol>
                          @foreach($buildTimelineRows($visibleAgendas) as $timelineRow)
                              @if($timelineRow['type'] === 'agenda')
                                  @include('crm.sales-pocketbook.partials.agenda-row', [
                                      'agenda' => $timelineRow['agenda'],
                                      'showStatus' => true,
                                      'statusLabel' => 'Selesai',
                                      'statusClass' => 'is-done',
                                      'canEdit' => $agendaService->canEditDraft(auth()->user(), $timelineRow['agenda'], false),
                                      'updateUrl' => route('sales-agendas.plan.update', $timelineRow['agenda']),
                                      'deleteUrl' => route('sales-agendas.plan.destroy', $timelineRow['agenda']),
                                      'deleteCancel' => $timelineRow['agenda']->status === 'done' || filled($timelineRow['agenda']->activity_result) || $timelineRow['agenda']->hasActiveEvidence() ? 'true' : 'false',
                                  ])
                              @elseif($timelineRow['type'] === 'break')
                                  <li class="sales-agenda-break-row">Istirahat {{ sprintf('%02d.%02d–%02d.%02d', intdiv($timelineRow['start'], 60), $timelineRow['start'] % 60, intdiv($timelineRow['end'], 60), $timelineRow['end'] % 60) }}</li>
                              @else
                                  @include('crm.sales-pocketbook.partials.agenda-gap-row', ['gapStart' => $timelineRow['start'], 'gapEnd' => $timelineRow['end'], 'withFillButton' => true])
                              @endif
                          @endforeach
                      </ol>
                      <button type="button" class="sales-draft-add-trigger" @click="openAgendaSheet($event)" aria-haspopup="dialog" aria-controls="sales-agenda-create-sheet"><span>+ Tambah agenda</span></button>
                  </div>
             @elseif($hasDraftAgendas)
                  <div class="sales-reference-empty sales-reference-draft-list sales-agenda-rows-box" data-tour-target="agenda-row" role="status">
                      <div class="sales-agenda-rows-box-heading"><strong>Draft rencana</strong><span>{{ $draftAgendas->count() }} kegiatan, belum dikirim</span></div>
                      <ol>
                          @foreach($buildTimelineRows($draftAgendas) as $timelineRow)
                              @if($timelineRow['type'] === 'agenda')
                                  @include('crm.sales-pocketbook.partials.agenda-row', [
                                      'agenda' => $timelineRow['agenda'],
                                      'canEdit' => $agendaService->canEditDraft(auth()->user(), $timelineRow['agenda'], false),
                                      'updateUrl' => route('sales-agendas.plan.update', $timelineRow['agenda']),
                                      'deleteUrl' => route('sales-agendas.plan.destroy', $timelineRow['agenda']),
                                      'deleteCancel' => $timelineRow['agenda']->status === 'done' || filled($timelineRow['agenda']->activity_result) || $timelineRow['agenda']->hasActiveEvidence() ? 'true' : 'false',
                                  ])
                              @elseif($timelineRow['type'] === 'break')
                                  <li class="sales-agenda-break-row">Istirahat {{ sprintf('%02d.%02d–%02d.%02d', intdiv($timelineRow['start'], 60), $timelineRow['start'] % 60, intdiv($timelineRow['end'], 60), $timelineRow['end'] % 60) }}</li>
                              @else
                                  @include('crm.sales-pocketbook.partials.agenda-gap-row', ['gapStart' => $timelineRow['start'], 'gapEnd' => $timelineRow['end'], 'withFillButton' => true])
                              @endif
                          @endforeach
                      </ol>
                      <button type="button" class="sales-draft-add-trigger" @click="openAgendaSheet($event)" aria-haspopup="dialog" aria-controls="sales-agenda-create-sheet"><span>+ Tambah agenda</span></button>
                  </div>
             @elseif($hasDraftAgendas)
                  <div class="sales-reference-empty sales-reference-draft-list" data-tour-target="agenda-row" role="status"><div class="sales-reference-empty-mark" aria-hidden="true">✓</div><strong>Draft rencana tersimpan</strong><span>{{ $draftAgendas->count() }} kegiatan belum dikirim ke Koordinator.</span><ol>@foreach($draftAgendas as $draftAgenda)<li><span class="sales-draft-row-main"><small>{{ $draftAgenda->start_time && $draftAgenda->end_time ? str_replace(':', '.', substr((string) $draftAgenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $draftAgenda->end_time, 0, 5)).' · '.$formatHours((int) $draftAgenda->duration_minutes) : 'Fleksibel' }}</small><strong>{{ $draftAgenda->title }}</strong><small>{{ $draftAgenda->sales_activity_category ?: 'Lainnya' }}</small></span>@if($agendaService->canEditDraft(auth()->user(), $draftAgenda, false))<span class="sales-reference-draft-actions"><button type="button" data-agenda-edit data-agenda-id="{{ $draftAgenda->id }}" data-agenda-update-url="{{ route('sales-agendas.plan.update', $draftAgenda) }}" data-agenda-token="{{ app('App\Services\OptimisticLockService')->token($draftAgenda) }}" data-agenda-title="{{ $draftAgenda->title }}" data-agenda-category="{{ $draftAgenda->sales_activity_category }}" data-agenda-start="{{ substr((string) $draftAgenda->start_time, 0, 5) }}" data-agenda-end="{{ substr((string) $draftAgenda->end_time, 0, 5) }}" data-agenda-location="{{ $draftAgenda->location }}" data-agenda-delete-url="{{ route('sales-agendas.plan.destroy', $draftAgenda) }}" data-agenda-cancel="{{ $draftAgenda->status === 'done' || filled($draftAgenda->activity_result) || $draftAgenda->hasActiveEvidence() ? 'true' : 'false' }}" @click="openAgendaEdit($event)">Ubah</button></span>@endif</li>@endforeach</ol><button type="button" class="sales-draft-add-trigger" @click="openAgendaSheet($event)" aria-haspopup="dialog" aria-controls="sales-agenda-create-sheet"><span>+ Tambah agenda</span></button></div>
             @elseif($hasDraftAgendas)
                  <div class="sales-reference-empty sales-reference-draft-list" data-tour-target="agenda-row" role="status"><div class="sales-reference-empty-mark" aria-hidden="true">✓</div><strong>Draft rencana tersimpan</strong><span>{{ $draftAgendas->count() }} kegiatan belum dikirim ke Koordinator.</span><ol>@foreach($draftAgendas as $draftAgenda)<li><span><b>{{ str_replace(':', '.', substr((string) $draftAgenda->start_time, 0, 5)) }}–{{ str_replace(':', '.', substr((string) $draftAgenda->end_time, 0, 5)) }}</b><strong>{{ $draftAgenda->title }}</strong><small>{{ $draftAgenda->sales_activity_category }} · {{ $formatHours((int) $draftAgenda->duration_minutes) }}</small></span>@if($agendaService->canEditDraft(auth()->user(), $draftAgenda, false))<span class="sales-reference-draft-actions"><button type="button" data-agenda-edit data-agenda-id="{{ $draftAgenda->id }}" data-agenda-update-url="{{ route('sales-agendas.plan.update', $draftAgenda) }}" data-agenda-token="{{ app('App\Services\OptimisticLockService')->token($draftAgenda) }}" data-agenda-title="{{ $draftAgenda->title }}" data-agenda-category="{{ $draftAgenda->sales_activity_category }}" data-agenda-start="{{ substr((string) $draftAgenda->start_time, 0, 5) }}" data-agenda-end="{{ substr((string) $draftAgenda->end_time, 0, 5) }}" data-agenda-location="{{ $draftAgenda->location }}" @click="openAgendaEdit($event)">Ubah</button><button type="button" data-agenda-delete data-agenda-id="{{ $draftAgenda->id }}" data-agenda-delete-url="{{ route('sales-agendas.plan.destroy', $draftAgenda) }}" data-agenda-token="{{ app('App\Services\OptimisticLockService')->token($draftAgenda) }}" data-agenda-title="{{ $draftAgenda->title }}" @click="requestAgendaDelete($event)">Hapus</button></span>@endif</li>@endforeach</ol></div>
             @else
                 <div class="sales-reference-empty" data-tour-target="agenda-row" role="status"><div class="sales-reference-empty-mark" aria-hidden="true">＋</div><strong>{{ $isFreeDay ? 'Belum ada rencana '.$freeDayLabel : 'Belum ada rencana hari ini' }}</strong><span>{{ $isFreeDay ? 'Tambahkan aktivitas bila ada rencana usaha ekstra.' : 'Atur jam kegiatan dan kirim rencana ke Koordinator.' }}</span><span class="sr-only">Belum ada agenda</span></div>
             @endif
            @include('crm.sales-pocketbook.partials.cancelled-agenda-summary', ['cancelledAgendas' => $cancelledAgendas])
            @if(! $isFreeDay && $incompletePreviousAgendas->isNotEmpty() && $isToday)
                <a class="sales-receipt-warning" role="status" href="{{ route('sales-agendas.index', ['tab' => 'agenda', 'view' => 'all', 'work_date' => $agendaDate->subDay()->toDateString()]) }}"><strong>{{ $incompletePreviousAgendas->count() }} rencana kemarin belum lengkap</strong><span>{{ $incompletePreviousAgendas->count() }} kegiatan belum ada bukti foto. Lengkapi sekarang</span></a>
            @endif
            @if(! $isFreeDay && ! $daySubmission && $receiptSummary['target_minutes'] > 0 && $receiptSummary['normal_minutes'] >= $receiptSummary['target_minutes'] && $validNormalAgendas->isNotEmpty())
                <div class="sales-receipt-desk">
                <div class="sales-receipt-paper sales-receipt-inline-paper" data-sales-inline-receipt>
                    <div class="sales-receipt-paper-heading"><span class="sales-receipt-paper-date">{{ $agendaDate->locale('id')->translatedFormat('l, d M Y') }}</span><strong>Rencana hari ini</strong></div>
                    <p class="sales-receipt-inline-summary">{{ $validNormalAgendas->count() }} kegiatan, total {{ $formatHours($receiptSummary['normal_minutes']) }}</p>
                    <ol class="sales-receipt-inline-list">
                        @foreach($validNormalAgendas as $inlineAgenda)
                            <li><span>{{ $inlineAgenda->start_time && $inlineAgenda->end_time ? str_replace(':', '.', substr((string) $inlineAgenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $inlineAgenda->end_time, 0, 5)) : 'Fleksibel' }}</span><strong>{{ $inlineAgenda->title }}</strong><span>{{ $formatHours((int) $inlineAgenda->duration_minutes) }}</span></li>
                        @endforeach
                    </ol>
                </div>
                </div>
            @endif
            @if($project)
                 <div id="agenda-input" class="sales-receipt-add-panel sales-reference-bottom-action sales-receipt-bottom-bar" data-tour-target="add-plan-action">
                     @if(! $isFreeDay && ! $daySubmission && $agendas->isNotEmpty())
                         @if($receiptSummary['normal_minutes'] >= $receiptSummary['target_minutes'])
                             <form method="POST" action="{{ route('sales-agendas.submit') }}" class="sales-receipt-submit-form sales-receipt-submit-form--workspace" data-receipt-submit data-receipt-stamp-hours="{{ rtrim(rtrim(number_format($receiptSummary['normal_minutes'] / 60, 1, '.', ''), '0'), '.') }}">
                                 @csrf
                                 <input type="hidden" name="scheduled_date" value="{{ $agendaDate->toDateString() }}">
                                 <button type="submit" class="crm-button crm-button--primary crm-button--lg" data-accent="sales">Sobek dan kirim ke koordinator</button>
                             </form>
                         @else
                             <p class="sales-receipt-submit-help">Tambah {{ $remainingHoursLabel }} jam lagi supaya bisa dikirim.</p>
                             <button type="button" class="crm-button crm-button--lg sales-receipt-submit-disabled" disabled>Sobek dan kirim ke koordinator</button>
                         @endif
                     @else
                         <button type="button" class="sales-receipt-add-trigger" @click="openAgendaSheet($event)" aria-haspopup="dialog" aria-controls="{{ $isFreeDay ? 'sales-agenda-create-sheet' : 'sales-agenda-receipt-preview' }}"><span>+ Tambah agenda</span></button>
                     @endif
                 </div>
            @endif
        @endif
    @endif

    <div data-agenda-delete-modal="sales-agenda-delete-confirm">
        <x-crm.modal name="sales-agenda-delete-confirm" title="Batalkan agenda" description="Agenda yang dibatalkan tetap tercatat dalam riwayat." size="sm">
            <form method="POST" action="#" x-bind:action="deleteAgendaUrl" @submit="deletePending = true">
                @csrf
                @method('DELETE')
                <input type="hidden" name="expected_updated_at" x-bind:value="deleteAgendaToken">
                <div x-show="deleteRequiresReason" x-cloak>
                    <x-crm.field label="Alasan pembatalan" for="sales-agenda-delete-reason" required hint="Minimal 10 karakter.">
                        <textarea id="sales-agenda-delete-reason" class="sales-input" name="reason" rows="3" minlength="10" :required="deleteRequiresReason"></textarea>
                    </x-crm.field>
                </div>
                <p class="mb-4 text-sm" x-text="deleteRequiresReason ? 'Batalkan agenda ' + deleteAgendaTitle + '?' : 'Hapus rencana ' + deleteAgendaTitle + '?'"></p>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" class="crm-button crm-button--secondary crm-button--md" :disabled="deletePending" @click="$dispatch('oasis:modal-close', { name: 'sales-agenda-delete-confirm' })">Batal</button>
                    <button type="submit" class="crm-button crm-button--danger crm-button--md" :disabled="deletePending" :aria-busy="deletePending" x-text="deletePending ? (deleteRequiresReason ? 'Membatalkan...' : 'Menghapus...') : (deleteRequiresReason ? 'Batalkan agenda' : 'Hapus rencana')"></button>
                </div>
            </form>
        </x-crm.modal>
    </div>

    @if(! $isAllAgendas)
        <a class="sales-agenda-history-action" href="{{ route('sales-agendas.index', ['tab' => 'agenda', 'view' => 'all', 'work_date' => $agendaDate->toDateString()]) }}">
            <span><strong>Lihat semua agenda</strong><small>Riwayat agenda Anda lintas tanggal</small></span>
            @if($incompleteAgendaCount > 0)<b>{{ $incompleteAgendaCount }} belum selesai</b>@endif
        </a>
    @endif

    @if(! $isAllAgendas && ! $isFreeDay && $project && ! $daySubmission && $agendas->isNotEmpty())
        @include('crm.sales-pocketbook.partials.agenda-receipt-canvas', ['isReceiptPreview' => true])
    @endif

    @include('crm.sales-pocketbook.partials.agenda-create-sheet')
</section>
