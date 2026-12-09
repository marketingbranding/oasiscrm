@php
    $today = \Carbon\CarbonImmutable::today(config('app.timezone'));
    $isWeekendDay = $receiptSummary['is_weekend'];
    $isFreeDay = $receiptSummary['schedule']['is_free_day'];
    $isWeekend = $isWeekendDay;
    $freeDayLabel = $isWeekendDay ? 'akhir pekan' : 'hari libur';
    $freeDayTitle = $isWeekendDay ? 'Akhir pekan' : 'Hari libur';
    $isAllAgendas = ($agendaView ?? 'day') === 'all';
    $hasDraftAgendas = ! $isAllAgendas && ! $daySubmission && ! $isFreeDay && $agendas->isNotEmpty();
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
    $lastEnd = $validNormalAgendas->filter(fn ($agenda): bool => filled($agenda->end_time))->max(fn ($agenda): int => $toMinutes((string) $agenda->end_time));
    $formatMinutes = static function (?int $minutes): string {
        $minutes ??= 0;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    };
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
        if ($duration === 0 || $isFreeDay) {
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
            <div class="sales-submitted-plan {{ $isFreeDay ? 'is-weekend' : '' }}" data-tour-target="work-summary">
                 <div class="sales-submitted-meter"><strong>{{ $isFreeDay ? ucfirst($freeDayLabel).' · '.$receiptSummary['normal_minutes'].' menit' : $receiptSummary['normal_minutes'].' / '.$receiptSummary['target_minutes'].' menit' }}</strong><span>{{ $isFreeDay ? 'Tersimpan langsung' : 'Terkirim ke Koordinator' }}</span>@if(! $isFreeDay && $receiptSummary['remaining_minutes'] > 0)<b>Rencana kurang {{ $receiptSummary['remaining_minutes'] }} menit</b>@else<b>Target tercapai</b>@endif @if($isFreeDay)<b class="sales-weekend-inline-stamp">{{ strtoupper($freeDayLabel) }}</b>@endif</div>
                <p class="sales-submitted-note">{{ $isFreeDay ? ucfirst($freeDayLabel).' bebas jam dan menit.' : 'Agenda hari ini dapat dikoreksi dengan alasan minimal 10 karakter. Perubahan tercatat dalam riwayat.' }}</p>
                @if($receiptSummary['target_minutes'])<div class="sales-submitted-meter-track"><span style="width:100%"></span></div>@endif
                <div class="sales-submitted-count">{{ $receiptSummary['completed_count'] }} dari {{ $receiptSummary['agenda_count'] }} kegiatan selesai</div>
                <ol class="sales-submitted-list">
                    @php $breakRendered = false; @endphp
                    @foreach($agendas as $agenda)
                        @if(! $isFreeDay && ! $breakRendered && filled($agenda->start_time) && $toMinutes((string) $agenda->start_time) >= $toMinutes($schedule['break_end']))
                            @php $breakRendered = true; @endphp
                            <li class="sales-agenda-break-row">Istirahat {{ $schedule['break_start'] }}–{{ $schedule['break_end'] }}</li>
                        @endif
                        @php
                            $isRunning = false;
                            if ($agenda->start_time && $agenda->end_time && $agenda->scheduled_date) {
                                $startsAt = \Carbon\CarbonImmutable::parse($agenda->scheduled_date->format('Y-m-d').' '.substr((string) $agenda->start_time, 0, 5), config('app.timezone'));
                                $endsAt = \Carbon\CarbonImmutable::parse($agenda->scheduled_date->format('Y-m-d').' '.substr((string) $agenda->end_time, 0, 5), config('app.timezone'));
                                $isRunning = $agenda->status !== 'done' && now(config('app.timezone'))->betweenIncluded($startsAt, $endsAt);
                            }
                             [$agendaStatusLabel, $agendaStatusVariant] = $isRunning ? ['Berjalan', 'info'] : ($agendaStatuses[$agenda->status] ?? [ucfirst(str_replace('_', ' ', $agenda->status)), 'neutral']);
                             $breakAgenda = $isBreakAgenda($agenda);
                             $agendaLabels = [];
                             if ($agenda->is_outside_schedule) {
                                 $agendaLabels[] = 'Kegiatan tambahan · di luar target';
                             }
                             if ($breakAgenda) {
                                 $agendaLabels[] = 'Kegiatan jam istirahat';
                             }
                             if ($agendaLabels === []) {
                                 $agendaLabels[] = $agenda->sales_activity_category ?: 'Lainnya';
                             }
                         @endphp
                         <li class="sales-submitted-row {{ $breakAgenda ? 'is-break' : '' }}" data-tour-target="agenda-row">
                             <a href="{{ route('sales-agendas.show', [$agenda, 'return_work_date' => $agendaDate->toDateString()]) }}" class="sales-submitted-row-main"><span class="sales-submitted-row-time">{{ $agenda->start_time && $agenda->end_time ? substr((string) $agenda->start_time, 0, 5).'–'.substr((string) $agenda->end_time, 0, 5) : 'Fleksibel' }}@if($agenda->start_time && $agenda->end_time)<small>{{ $agenda->duration_minutes }} mnt</small>@endif</span><span class="sales-submitted-row-copy"><strong>{{ $agenda->title }}</strong><em>{{ implode(' · ', $agendaLabels) }}</em></span></a>
                            <x-crm.status-badge :variant="$agendaStatusVariant">{{ $agendaStatusLabel }}</x-crm.status-badge>
                            @if($agenda->is_outside_schedule && in_array($agenda->status, ['planned', 'done'], true))
                                 <button type="button" class="sales-receipt-row-action sales-receipt-row-action--delete" data-agenda-delete data-agenda-id="{{ $agenda->id }}" data-agenda-delete-url="{{ route('sales-agendas.plan.destroy', $agenda) }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-cancel="{{ $agenda->status === 'done' || filled($agenda->activity_result) || $agenda->hasActiveEvidence() ? 'true' : 'false' }}" @click="requestAgendaDelete($event)">{{ $agenda->status === 'done' || filled($agenda->activity_result) || $agenda->hasActiveEvidence() ? 'Batalkan' : 'Hapus' }}</button>
                             @elseif(! $isFreeDay && ! in_array($agenda->status, ['done', 'cancelled', 'rescheduled'], true) && $agenda->scheduled_date?->isToday())
                                <button type="button" class="sales-receipt-row-action sales-receipt-row-action--edit" data-agenda-edit data-agenda-id="{{ $agenda->id }}" data-agenda-update-url="{{ route('sales-agendas.submitted-plan.update', $agenda) }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-category="{{ $agenda->sales_activity_category }}" data-agenda-start="{{ $agenda->start_time ? substr((string) $agenda->start_time, 0, 5) : '' }}" data-agenda-end="{{ $agenda->end_time ? substr((string) $agenda->end_time, 0, 5) : '' }}" data-agenda-location="{{ $agenda->location }}" @click="openAgendaEdit($event)">Edit</button>
                            @endif
                        </li>
                    @endforeach
                </ol>
                @if($isFreeDay)<div class="sales-receipt-weekend-total"><span>TOTAL {{ $receiptSummary['normal_minutes'] }} MENIT</span><span>TANPA TARGET</span></div>@endif
            </div>
            @if($project)
                <div id="agenda-input" class="sales-receipt-add-panel sales-reference-bottom-action" data-tour-target="add-plan-action"><button type="button" class="sales-receipt-add-trigger" @click="{{ $isFreeDay ? 'openAgendaSheet($event)' : 'openAgendaPreview($event)' }}" aria-haspopup="dialog" aria-controls="{{ $isFreeDay ? 'sales-agenda-create-sheet' : 'sales-agenda-receipt-preview' }}"><span>+ Tambah rencana {{ $isFreeDay ? $freeDayLabel : 'hari ini' }}</span></button></div>
            @endif
        @else
            <section class="sales-reference-summary {{ $isFreeDay ? 'is-weekend' : '' }}" aria-label="Ringkasan {{ $isFreeDay ? $freeDayLabel : 'jam kerja harian' }}" data-tour-target="work-summary">
                @if($isFreeDay)
                    <div class="sales-reference-summary-heading"><span>{{ $freeDayTitle }} · bebas</span><strong>Tanpa target</strong><small>Jam dan durasi bebas · buat rencana bila ada usaha ekstra</small><b class="sales-weekend-inline-stamp">{{ strtoupper($freeDayTitle) }}</b></div>
                @else
                     <div class="sales-reference-summary-heading"><span>Target {{ $agendaDate->locale('id')->translatedFormat('l') }}: minimal {{ $receiptSummary['target_minutes'] }} menit</span><strong>Minimal {{ $receiptSummary['target_minutes'] }} menit</strong><small>Agenda boleh di jam berapa saja</small></div>
                    <div class="sales-reference-progress"><div><span>{{ $receiptSummary['normal_minutes'] }} / {{ $receiptSummary['target_minutes'] }} menit</span><strong>target hari ini</strong></div><div class="sales-reference-progress-track" role="progressbar" aria-label="Progress rencana hari ini" aria-valuemin="0" aria-valuemax="{{ $receiptSummary['target_minutes'] }}" aria-valuenow="{{ $receiptSummary['normal_minutes'] }}"><span style="width: {{ min(100, ($receiptSummary['normal_minutes'] / max(1, $receiptSummary['target_minutes'])) * 100) }}%"></span></div></div>
                @endif
            </section>
             @if($hasDraftAgendas)
                 <div class="sales-reference-empty" data-tour-target="agenda-row" role="status"><div class="sales-reference-empty-mark" aria-hidden="true">✓</div><strong>Draft rencana tersimpan</strong><span>{{ $agendas->total() }} kegiatan belum dikirim ke Koordinator.</span></div>
             @else
                 <div class="sales-reference-empty" data-tour-target="agenda-row" role="status"><div class="sales-reference-empty-mark" aria-hidden="true">＋</div><strong>{{ $isFreeDay ? 'Belum ada rencana '.$freeDayLabel : 'Belum ada rencana hari ini' }}</strong><span>{{ $isFreeDay ? 'Tambahkan aktivitas bila ada rencana usaha ekstra.' : 'Tulis rencana minimal 480 menit di struk, lalu sobek dan kirim ke Koordinator.' }}</span><span class="sr-only">Belum ada agenda</span></div>
             @endif
            @if(! $isFreeDay && $incompletePreviousAgendas->isNotEmpty() && $isToday)
                <div class="sales-receipt-warning" role="status"><strong>{{ $incompletePreviousAgendas->count() }} rencana kemarin belum lengkap</strong><span>{{ $incompletePreviousAgendas->count() }} kegiatan belum ada bukti foto · lengkapi sekarang</span></div>
            @endif
            @if($project)
                 <div id="agenda-input" class="sales-receipt-add-panel sales-reference-bottom-action" data-tour-target="add-plan-action">
                     @if(! $isFreeDay && ! $daySubmission && $receiptSummary['normal_minutes'] >= $receiptSummary['target_minutes'])
                         <form method="POST" action="{{ route('sales-agendas.submit') }}" class="sales-receipt-submit-form sales-receipt-submit-form--workspace" data-receipt-submit>
                             @csrf
                             <input type="hidden" name="scheduled_date" value="{{ $agendaDate->toDateString() }}">
                             <div class="sales-receipt-submit-help">Minimal {{ $receiptSummary['target_minutes'] }} menit tercapai. Kirim rencana ke Koordinator.</div>
                             <button type="submit" class="crm-button crm-button--primary crm-button--lg" data-accent="sales">Sobek &amp; kirim ke Koordinator</button>
                         </form>
                     @else
                         <button type="button" class="sales-receipt-add-trigger" @click="{{ $isFreeDay ? 'openAgendaSheet($event)' : ($hasDraftAgendas ? 'openAgendaPreview($event, true)' : 'openAgendaPreview($event)') }}" aria-haspopup="dialog" aria-controls="{{ $isFreeDay ? 'sales-agenda-create-sheet' : 'sales-agenda-receipt-preview' }}"><span>{{ $hasDraftAgendas ? 'Lanjutkan Draft' : '+ Tambah rencana '.($isFreeDay ? $freeDayLabel : 'hari ini') }}</span></button>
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
                <p class="mb-4 text-sm" x-text="deleteRequiresReason ? 'Batalkan agenda ' + deleteAgendaTitle + '?' : 'Hapus rencana ' + deleteAgendaTitle + ' dari struk?'"></p>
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

    @if(! $isAllAgendas && ! $isFreeDay && $project)
        @include('crm.sales-pocketbook.partials.agenda-receipt-canvas', ['isReceiptPreview' => true])
    @endif

    @if($project)
        <div x-show="agendaOpen" x-cloak
             x-transition:enter="sales-sheet-transition-enter"
             x-transition:enter-start="sales-sheet-transition-enter-start"
             x-transition:enter-end="sales-sheet-transition-enter-end"
             x-transition:leave="sales-sheet-transition-leave"
             x-transition:leave-start="sales-sheet-transition-leave-start"
             x-transition:leave-end="sales-sheet-transition-leave-end"
             class="sales-sheet-backdrop" @click.self="closeSheet()" @keydown="handleSheetKeydown($event)" role="dialog" aria-modal="true" aria-labelledby="sales-agenda-create-title" aria-describedby="sales-agenda-create-description">
            <div id="sales-agenda-create-sheet" x-ref="agendaPanel" class="sales-bottom-sheet">
                <div class="sales-bottom-sheet-handle" aria-hidden="true"></div>
                <div class="sales-bottom-sheet-header"><div><span class="sales-bottom-sheet-eyebrow">Agenda {{ $agendaDate->locale('id')->translatedFormat('d F Y') }}</span><h2 id="sales-agenda-create-title" x-ref="agendaFormTitle">Tambah Rencana</h2></div><button type="button" x-ref="sheetClose" @click="closeSheet()" class="sales-bottom-sheet-close" aria-label="Tutup form agenda">&times;</button></div>
                <p id="sales-agenda-create-description" class="sales-bottom-sheet-description">Pilih kategori, isi judul, lalu atur waktu dan durasi kegiatan.</p>
                <form method="POST" action="{{ route('sales-agendas.store') }}" class="sales-receipt-form" data-agenda-slot-form data-create-action="{{ route('sales-agendas.store') }}" data-create-label="{{ $daySubmission ? 'Simpan agenda tambahan' : 'Tambahkan Rencana' }}" data-agenda-date="{{ $agendaDate->toDateString() }}" data-agenda-submitted="{{ $daySubmission ? 'true' : 'false' }}" data-agendas='@json($agendaSlotData)' data-schedule='@json($schedule)' x-data="{ submitting: false }" @submit="if (submitting) { $event.preventDefault() } else { submitting = true }" :aria-busy="submitting" @keydown="handleAgendaFormKeydown($event)">
                      @csrf
                      <input type="hidden" name="operation_uuid" value="{{ old('operation_uuid', (string) \Illuminate\Support\Str::uuid()) }}">
                      <input type="hidden" name="_method" value="" data-agenda-method>
                     <input type="hidden" name="expected_updated_at" value="" data-agenda-expected-updated-at>
                     <input type="hidden" name="scheduled_date" value="{{ $agendaDate->toDateString() }}">
                     <input type="hidden" name="receipt_context" value="0" data-receipt-context>
                     <div class="sales-submitted-edit-reason" data-submitted-edit-reason hidden>
                         <x-crm.field label="Alasan perubahan" for="sales-agenda-reason" required hint="Minimal 10 karakter."><textarea id="sales-agenda-reason" class="sales-input" name="reason" rows="3" minlength="10"></textarea></x-crm.field>
                     </div>
                    <x-crm.field label="Kategori" for="sales-agenda-category" required><select id="sales-agenda-category" class="sales-input sales-chip-select" name="sales_activity_category" required><option value="">Pilih kategori</option>@foreach(\App\Models\ContentItem::SALES_ACTIVITY_CATEGORIES as $category)<option value="{{ $category }}" @selected(old('sales_activity_category') === $category)>{{ $category }}</option>@endforeach</select><div class="sales-category-chips" aria-label="Kategori agenda">@foreach(\App\Models\ContentItem::SALES_ACTIVITY_CATEGORIES as $category)<button type="button" class="sales-category-chip" data-category-option="{{ $category }}">{{ $category }}</button>@endforeach</div></x-crm.field>
                    <x-crm.field label="Judul agenda" for="sales-agenda-title" required><input id="sales-agenda-title" class="sales-input" name="title" value="{{ old('title') }}" required></x-crm.field>
                    <x-crm.field label="Mulai" for="sales-agenda-start-time" required><input id="sales-agenda-start-time" class="sales-input sales-agenda-start-input" name="start_time" type="time" value="{{ old('start_time', $defaultStart) }}" required @change="syncSlot()" @input="syncSlot()" data-slot-start><span class="sales-field-error" data-slot-error role="alert" aria-live="polite"></span></x-crm.field>
                     <x-crm.field label="Durasi" for="sales-agenda-duration" required><select id="sales-agenda-duration" class="sr-only" name="duration_minutes" @change="syncSlot()"><option value="">Pilih durasi</option>@foreach([30, 60, 90, 120] as $duration)<option value="{{ $duration }}" @selected($defaultDuration === $duration)>{{ $duration }} menit</option>@endforeach</select><div class="sales-duration-chips" aria-label="Durasi agenda">@foreach([30, 60, 90, 120] as $duration)<button type="button" class="sales-duration-chip" data-duration-option="{{ $duration }}">{{ $duration }}</button>@endforeach<button type="button" class="sales-duration-chip" data-duration-option="custom">Custom</button><input type="number" min="5" step="5" class="sales-input sales-custom-duration" name="custom_duration_minutes" placeholder="menit" aria-label="Durasi custom dalam menit" @input="syncCustomDuration()"></div><span class="sales-field-preview" data-end-preview aria-live="polite">{{ $defaultEnd ? 'Selesai '.$defaultEnd.($defaultRemaining !== null ? ' · sisa '.$defaultRemaining.' menit' : '') : 'Pilih jam mulai untuk menghitung waktu selesai.' }}</span></x-crm.field>
                    <input type="hidden" name="end_time" value="{{ old('end_time', $defaultEnd) }}" data-slot-end>
                    <x-crm.field label="Lokasi" for="sales-agenda-location"><input id="sales-agenda-location" class="sales-input" name="location" value="{{ old('location') }}"></x-crm.field>
                    <x-crm.field label="Hasil awal" for="sales-agenda-result" hint="Opsional; isi setelah kegiatan bila belum tersedia." class="md:col-span-2"><textarea id="sales-agenda-result" class="sales-input" name="activity_result" rows="2">{{ old('activity_result') }}</textarea></x-crm.field>
                      <div class="sales-receipt-form-actions"><button type="submit" class="crm-button crm-button--primary crm-button--md" data-accent="sales" x-ref="agendaFormSubmit" x-bind:disabled="submitting"><span data-agenda-submit-label x-show="!submitting">{{ $daySubmission ? 'Simpan agenda tambahan' : 'Tambahkan Rencana' }}</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><span class="sr-only" aria-live="polite" x-text="submitting ? 'Agenda sedang disimpan.' : ''"></span></div>
                </form>
            </div>
        </div>
    @endif
</section>
