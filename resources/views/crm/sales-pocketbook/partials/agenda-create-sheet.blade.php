@php
    $isFreeDay = $receiptSummary['schedule']['is_free_day'];
    $schedule = $receiptSummary['schedule'];
    $toMinutes = static function (?string $time): int {
        if (blank($time)) {
            return 0;
        }
        [$hours, $minutes] = array_map('intval', explode(':', substr((string) $time, 0, 5)));
        return ($hours * 60) + $minutes;
    };
    $agendaSlotData = $agendas->map(fn ($agenda): array => [
        'id' => $agenda->id,
        'startTime' => $agenda->start_time ? substr((string) $agenda->start_time, 0, 5) : null,
        'endTime' => $agenda->end_time ? substr((string) $agenda->end_time, 0, 5) : null,
        'durationMinutes' => $agenda->duration_minutes,
        'status' => $agenda->status,
        'isOutsideSchedule' => (bool) $agenda->is_outside_schedule,
    ])->values()->all();
    $defaultDuration = 60;
    $lastEnd = $agendas->filter(fn ($agenda): bool => filled($agenda->end_time))->max(fn ($agenda): int => $toMinutes((string) $agenda->end_time));
    $defaultStartMinutes = filled(old('start_time')) ? $toMinutes((string) old('start_time')) : ($isFreeDay ? null : ($lastEnd ?: $toMinutes($schedule['start_time'])));
    $defaultStart = $defaultStartMinutes !== null ? sprintf('%02d:%02d', intdiv($defaultStartMinutes, 60), $defaultStartMinutes % 60) : '';
    $defaultEndMinutes = $defaultStartMinutes !== null ? min(23 * 60 + 55, $defaultStartMinutes + $defaultDuration) : null;
    $defaultEnd = $defaultEndMinutes !== null ? sprintf('%02d:%02d', intdiv($defaultEndMinutes, 60), $defaultEndMinutes % 60) : '';
    $timeOptions = collect(range(0, 23 * 60, 30))->push(23 * 60 + 55)->map(fn (int $minutes): string => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60));
    $defaultRemaining = $defaultStartMinutes !== null && ! $isFreeDay
        ? max(0, (int) ($receiptSummary['target_minutes'] ?? 0) - $agendas->sum('duration_minutes'))
        : null;
@endphp

@if($project)
    <div x-show="agendaOpen" x-cloak
         x-transition:enter="sales-sheet-transition-enter"
         x-transition:enter-start="sales-sheet-transition-enter-start"
         x-transition:enter-end="sales-sheet-transition-enter-end"
         x-transition:leave="sales-sheet-transition-leave"
         x-transition:leave-start="sales-sheet-transition-enter-end"
         x-transition:leave-end="sales-sheet-transition-leave-end"
         class="sales-sheet-backdrop" @click.self="closeSheet()" @keydown="handleSheetKeydown($event)" role="dialog" aria-modal="true" aria-labelledby="sales-agenda-create-title" aria-describedby="sales-agenda-create-description">
        <div id="sales-agenda-create-sheet" x-ref="agendaPanel" class="sales-bottom-sheet">
            <div class="sales-bottom-sheet-handle" aria-hidden="true"></div>
            <div class="sales-bottom-sheet-header"><div><span class="sales-bottom-sheet-eyebrow">Agenda {{ $agendaDate->locale('id')->translatedFormat('d F Y') }}</span><h2 id="sales-agenda-create-title" x-ref="agendaFormTitle">Tambah Rencana</h2></div><button type="button" x-ref="sheetClose" @click="closeSheet()" class="sales-bottom-sheet-close" aria-label="Tutup form agenda">&times;</button></div>
            <p id="sales-agenda-create-description" class="sales-bottom-sheet-description">Pilih kategori, isi judul, lalu pilih jam mulai dan jam selesai kegiatan.</p>
            <form method="POST" action="{{ route('sales-agendas.store') }}" class="sales-receipt-form" data-agenda-slot-form data-create-action="{{ route('sales-agendas.store') }}" data-create-label="{{ $daySubmission ? 'Simpan agenda tambahan' : 'Tambahkan Rencana' }}" data-agenda-date="{{ $agendaDate->toDateString() }}" data-agenda-submitted="{{ $daySubmission ? 'true' : 'false' }}" data-agendas='@json($agendaSlotData)' data-schedule='@json($schedule)' x-data="{ submitting: false }" @submit="const result = syncSlot(); if (result && !result.ok) { $event.preventDefault(); submitting = false } else if (submitting) { $event.preventDefault() } else { submitting = true }" :aria-busy="submitting" @keydown="handleAgendaFormKeydown($event)">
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
                <x-crm.field label="Dari jam" for="sales-agenda-start-time" required><select id="sales-agenda-start-time" class="sales-input sales-agenda-start-input" name="start_time" required @change="syncSlot()" data-slot-start>@foreach($timeOptions as $time)<option value="{{ $time }}" @selected(old('start_time', $defaultStart) === $time)>{{ str_replace(':', '.', $time) }}</option>@endforeach</select></x-crm.field>
                <x-crm.field label="Sampai jam" for="sales-agenda-end-time" required><select id="sales-agenda-end-time" class="sales-input sales-agenda-end-input" name="end_time" required @change="syncSlot()" data-slot-end>@foreach($timeOptions as $time)<option value="{{ $time }}" @selected(old('end_time', $defaultEnd) === $time)>{{ str_replace(':', '.', $time) }}</option>@endforeach</select><span class="sales-field-error" data-slot-error role="alert" aria-live="polite"></span><div class="sales-duration-chips" aria-label="Tambah durasi"><button type="button" class="sales-duration-chip" data-duration-add="30">+30 mnt</button><button type="button" class="sales-duration-chip" data-duration-add="60">+1 jam</button><button type="button" class="sales-duration-chip" data-duration-add="120">+2 jam</button><button type="button" class="sales-duration-chip" data-duration-add="240">+4 jam</button></div><span class="sales-field-preview" data-end-preview aria-live="polite">{{ $defaultEnd ? 'Durasi '.intdiv(max(0, $defaultEndMinutes - ($defaultStartMinutes ?? 0)), 60).' jam'.((($defaultEndMinutes - ($defaultStartMinutes ?? 0)) % 60) ? ' '.(($defaultEndMinutes - ($defaultStartMinutes ?? 0)) % 60).' menit' : '') : 'Pilih jam mulai dan jam selesai.' }}</span><span class="sales-field-total" data-total-preview aria-live="polite">{{ $defaultEnd ? 'Total '.intdiv(max(0, $defaultEndMinutes - ($defaultStartMinutes ?? 0)), 60).' jam · selesai jam '.str_replace(':', '.', $defaultEnd) : 'Total agenda akan tampil di sini.' }}</span></x-crm.field>
                <input type="hidden" name="duration_minutes" value="" data-duration-hidden>
                <x-crm.field label="Lokasi" for="sales-agenda-location"><input id="sales-agenda-location" class="sales-input" name="location" value="{{ old('location') }}"></x-crm.field>
                <x-crm.field label="Hasil awal" for="sales-agenda-result" hint="Opsional; isi setelah kegiatan bila belum tersedia." class="md:col-span-2"><textarea id="sales-agenda-result" class="sales-input" name="activity_result" rows="2">{{ old('activity_result') }}</textarea></x-crm.field>
                <div class="sales-receipt-form-actions"><button type="submit" class="crm-button crm-button--primary crm-button--md" data-accent="sales" x-ref="agendaFormSubmit" x-bind:disabled="submitting"><span data-agenda-submit-label x-show="!submitting">{{ $daySubmission ? 'Simpan agenda tambahan' : 'Tambahkan Rencana' }}</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><span class="sr-only" aria-live="polite" x-text="submitting ? 'Agenda sedang disimpan.' : ''"></span></div>
            </form>
        </div>
    </div>
@endif