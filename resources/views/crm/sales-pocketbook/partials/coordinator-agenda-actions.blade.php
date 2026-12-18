@php
    $agendaActionService = app(\App\Services\CoordinatorAgendaActionService::class);
    $canActAgenda = $agendaActionService->canAct(auth()->user(), $agenda);
    $agendaDate = $agenda->scheduled_date ? \Carbon\CarbonImmutable::parse($agenda->scheduled_date) : now();
    $moveMin = $agendaDate->subDays(14)->toDateString();
    $moveMax = $agendaDate->addDays(14)->toDateString();
    $agendaToken = app(\App\Services\OptimisticLockService::class)->token($agenda);
    $mustCancelAgenda = $agenda->status === 'done' || filled($agenda->activity_result) || $agenda->hasActiveEvidence();
    $agendaEffectiveMinutes = $mustCancelAgenda
        ? app(\App\Services\SalesAgendaReceiptService::class)->effectiveMinutes($agendaDate, $agenda->start_time, $agenda->end_time, $agenda->owner?->branch_id ?? $agenda->branch_id)
        : 0;
@endphp
@if($canActAgenda)
    <details class="coordinator-agenda-menu">
        <summary class="coordinator-agenda-menu-trigger" aria-label="Aksi kegiatan {{ $agenda->title }}">⋯</summary>
        <div class="coordinator-agenda-menu-panel" role="group" aria-label="Aksi untuk kegiatan {{ $agenda->title }}">
            @if((int) $agenda->created_by !== (int) auth()->id())
                <form method="POST" action="{{ route('coordinator-agendas.change-request', $agenda) }}" class="coordinator-agenda-action-form">
                    @csrf
                    <h4>Minta ubah</h4>
                    <label for="change-note-{{ $agenda->id }}">Catatan untuk Sales (10–200 karakter)</label>
                    <textarea id="change-note-{{ $agenda->id }}" name="catatan" minlength="10" maxlength="200" rows="2" required placeholder="Contoh: Jam selesai keliru, mohon sesuaikan."></textarea>
                    <button type="submit">Kirim permintaan ubah</button>
                </form>
            @endif

            <form method="POST" action="{{ route('coordinator-agendas.move', $agenda) }}" class="coordinator-agenda-action-form">
                @csrf
                <input type="hidden" name="expected_updated_at" value="{{ $agendaToken }}">
                <h4>Pindah tanggal</h4>
                <label for="move-date-{{ $agenda->id }}">Tanggal tujuan</label>
                <input id="move-date-{{ $agenda->id }}" type="date" name="tanggal_tujuan" min="{{ $moveMin }}" max="{{ $moveMax }}" value="{{ $agendaDate->toDateString() }}" required>
                <button type="submit">Pindah tanggal</button>
            </form>

            <form method="POST" action="{{ route('coordinator-agendas.delete', $agenda) }}" class="coordinator-agenda-action-form" x-data="{ alasan: '' }">
                @csrf
                @method('DELETE')
                <input type="hidden" name="expected_updated_at" value="{{ $agendaToken }}">
                <h4>Hapus kegiatan</h4>
                <label for="delete-reason-{{ $agenda->id }}">Alasan</label>
                <select id="delete-reason-{{ $agenda->id }}" name="alasan" x-model="alasan" required>
                    <option value="">— Pilih alasan —</option>
                    @foreach(\App\Services\CoordinatorAgendaActionService::CANCEL_REASONS as $cancelReason)
                        <option value="{{ $cancelReason }}">{{ $cancelReason }}</option>
                    @endforeach
                </select>
                <label for="delete-note-{{ $agenda->id }}">Keterangan (opsional, maks. 120 karakter)</label>
                <input id="delete-note-{{ $agenda->id }}" type="text" name="keterangan" maxlength="120">
                @if($mustCancelAgenda)
                    <p class="coordinator-agenda-cancel-warning">Kegiatan ini sudah selesai atau punya bukti: foto tetap tersimpan, {{ $agendaEffectiveMinutes }} menit tidak lagi dihitung.</p>
                @endif
                <button type="submit" class="coordinator-agenda-delete-button" :disabled="!alasan">Hapus kegiatan</button>
            </form>
        </div>
    </details>
@endif
