@php
    $sales = $salesDetail['sales'];
    $detailDate = $salesDetail['selected_date'];
    $phone = preg_replace('/\D+/', '', (string) ($sales->phone ?? '')) ?: '';
    $waPhone = str_starts_with($phone, '0') ? '62'.substr($phone, 1) : $phone;
    $receipt = $salesDetail['receipt_summary'];
    $fmtMinutes = static fn (int $minutes): string => intdiv($minutes, 60).' jam '.($minutes % 60 > 0 ? ($minutes % 60).' mnt' : '');
    $panelReason = ($salesDetail['backlog']->isNotEmpty() || $receipt['remaining_minutes'] > 0) ? 'result' : 'plan';
    $activeAgendas = collect($salesDetail['agendas'])->filter(fn ($agenda) => ! is_array($agenda) && ! in_array($agenda->status, ['cancelled', 'rescheduled'], true));
@endphp
<div class="spv-detail-backdrop" data-spv-detail-close aria-hidden="true"></div>
<aside id="sales-detail" class="spv-sales-detail" role="dialog" aria-modal="true" aria-labelledby="spv-detail-name" tabindex="-1">
    <div class="spv-detail-head">
        <div class="spv-detail-head-main">
            <p class="spv-detail-coordinator">{{ $sales->branch?->name ?? '-' }} · {{ $sales->resolved_project_name ?: 'Proyek belum ditentukan' }}</p>
            <h2 id="spv-detail-name">{{ $sales->name }}</h2>
        </div>
        <button type="button" class="spv-detail-close" data-spv-detail-close aria-label="Tutup detail sales">✕</button>
    </div>

    @if($phone)
        @php
            $panelWaSender = auth()->user()->name.' ('.app(\App\Services\FallbackCoordinatorService::class)->positionLabel(auth()->user()).')';
        @endphp
        <a class="spv-detail-wa" href="https://wa.me/{{ $waPhone }}?text={{ rawurlencode('Saya '.$panelWaSender.'.') }}">Chat lewat WhatsApp</a>
    @endif

    <div class="spv-detail-summary-box">
        {{ $receipt['submitted'] ? 'Rencana terkirim' : 'Rencana belum terkirim' }} untuk {{ $detailDate->locale('id')->translatedFormat('l, j F') }}.
        {{ $receipt['normal_minutes'] }} dari {{ $receipt['target_minutes'] }} menit target.
        @if($salesDetail['backlog']->isNotEmpty()) {{ $salesDetail['backlog']->count() }} kegiatan sebelumnya belum lengkap. @endif
    </div>

    <div class="team-detail-actions">
        <button type="button" @click="$dispatch('team-remind', { ids: [{{ $sales->id }}], reason: '{{ $panelReason }}' })">Ingatkan</button>
        <button type="button" @click="$dispatch('team-activity', { salesId: {{ $sales->id }} })">+ Kegiatan</button>
    </div>

    <section class="spv-detail-box">
        <h3>Minggu ini</h3>
        <nav class="coordinator-week-strip" aria-label="Pilih hari dalam minggu ini">
            @foreach($salesDetail['week'] as $day)
                @php
                    [$daySymbol, $dayText] = match ($day['state']) {
                        'complete' => ['✓', 'Lengkap'],
                        'incomplete' => ['!', 'Perlu dilengkapi'],
                        'weekend_empty' => ['–', 'Akhir pekan'],
                        default => ['▫', 'Hari kerja tanpa rencana'],
                    };
                @endphp
                <a href="{{ route('sales-pocketbook.index', array_filter(['tab' => 'today', 'monitor_date' => $day['date']->toDateString(), 'detail_sales_id' => $sales->id, 'detail_date' => $day['date']->toDateString()])) }}"
                   @if($detailDate->isSameDay($day['date'])) aria-current="date" @endif
                   aria-label="{{ $day['date']->locale('id')->translatedFormat('l j F') }}: {{ $dayText }}">
                    <span>{{ $day['label'] }}</span><strong>{{ $daySymbol }}</strong><small>{{ $day['date']->format('j') }}</small>
                </a>
            @endforeach
        </nav>
    </section>

    <section class="spv-detail-box">
        <h3>Kegiatan · {{ $detailDate->locale('id')->translatedFormat('l, j F') }}</h3>
        @if($salesDetail['agendas']->isEmpty())
            <p class="spv-detail-box-empty">Belum ada rencana pada tanggal ini.</p>
        @else
            <ol class="spv-detail-agendas">
                @foreach($salesDetail['agendas'] as $agenda)
                    @if(is_array($agenda))
                        <li><span class="spv-detail-agenda-body"><strong>Ringkasan kegiatan</strong><span>{{ $agenda['activity_count'] ?? 0 }} kegiatan · {{ $agenda['total_minutes'] ?? 0 }} menit</span></span></li>
                    @else
                        <li>
                            <small class="spv-detail-agenda-time">{{ $agenda->start_time && $agenda->end_time ? str_replace(':', '.', substr((string) $agenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $agenda->end_time, 0, 5)) : 'Fleksibel' }}</small>
                            <span class="spv-detail-agenda-body">
                                <strong>{{ $agenda->title }}</strong>
                                <span class="spv-detail-agenda-result">{{ filled($agenda->activity_result) ? $agenda->activity_result : 'Belum ada hasil' }}</span>
                                @foreach($agenda->evidence->whereNull('purged_at') as $evidence)
                                    <a href="{{ route('sales-agendas.evidence.show', [$agenda, $evidence]) }}">{{ $evidence->original_name }}</a>
                                @endforeach
                            </span>
                            <em class="spv-detail-agenda-status is-{{ $agenda->status === 'done' ? 'done' : 'waiting' }}">{{ $agenda->status === 'done' ? 'Selesai' : 'Menunggu' }}</em>
                        </li>
                    @endif
                @endforeach
            </ol>
        @endif
    </section>

    @if($activeAgendas->isNotEmpty())
        <section class="spv-detail-box">
            <h3>Minta ubah kegiatan</h3>
            <p class="spv-detail-box-desc">Koordinator tidak mengubah kegiatan buatan Sales. Kirim catatan agar Sales memperbaikinya.</p>
            @foreach($activeAgendas as $agenda)
                @if((int) $agenda->created_by !== (int) auth()->id())
                    <details class="team-change-request">
                        <summary>Minta ubah "{{ $agenda->title }}"</summary>
                        <form method="POST" action="{{ route('coordinator-agendas.change-request', $agenda) }}" class="team-change-request-form">
                            @csrf
                            <label for="change-note-{{ $agenda->id }}">Catatan untuk Sales (10–200 karakter)</label>
                            <textarea id="change-note-{{ $agenda->id }}" name="catatan" minlength="10" maxlength="200" rows="2" required placeholder="Contoh: Jam selesai keliru, mohon sesuaikan."></textarea>
                            <button type="submit">Kirim permintaan</button>
                        </form>
                    </details>
                @endif
            @endforeach
        </section>
    @endif
</aside>
