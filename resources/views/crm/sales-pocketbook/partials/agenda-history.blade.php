@php
    $agendaStatuses = [
        'planned' => ['Menunggu', 'pending'],
        'confirmed' => ['Dikonfirmasi', 'success'],
        'done' => ['Selesai', 'success'],
        'cancelled' => ['Dibatalkan', 'inactive'],
        'rescheduled' => ['Ditunda ke besok', 'warning'],
    ];
@endphp

<section class="sales-agenda-history" aria-labelledby="sales-agenda-history-title">
    <header class="sales-agenda-history-header">
        <div>
            <span class="sales-agenda-history-eyebrow">Rencana Harian Sales</span>
            <h2 id="sales-agenda-history-title">Semua kegiatan</h2>
            <p>Kegiatan Anda dari tanggal sebelumnya, hari ini, dan rencana mendatang.</p>
        </div>
        <a href="{{ route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => $agendaDate->toDateString()]) }}">Kembali ke hari terpilih</a>
    </header>

    @if($allAgendas->isEmpty())
        <x-crm.empty-state title="Belum ada kegiatan" description="Kegiatan Anda akan tampil di sini setelah dibuat." />
    @else
        <div class="sales-agenda-history-list" role="list">
            @foreach($allAgendas as $agenda)
                @php
                    [$agendaStatusLabel, $agendaStatusVariant] = $agendaStatuses[$agenda->status] ?? [ucfirst(str_replace('_', ' ', $agenda->status)), 'neutral'];
                    if ($agenda->status === 'planned' && $agenda->scheduled_date && $agenda->scheduled_date->toDateString() < today(config('app.timezone'))->toDateString()) {
                        $agendaStatusLabel = 'Belum selesai';
                        $agendaStatusVariant = 'warning';
                    }
                    $submitted = $submissionDates[$agenda->scheduled_date?->toDateString()] ?? false;
                    $canEditDraft = app(\App\Services\SalesAgendaReceiptService::class)->canEditDraft(auth()->user(), $agenda, $submitted);
                    $canEditSubmitted = app(\App\Services\SalesAgendaReceiptService::class)->canEditSubmitted(auth()->user(), $agenda, $submitted);
                @endphp
                <article class="sales-agenda-history-compact-row" role="listitem">
                    <div class="sales-agenda-history-compact-main">
                        <div class="sales-agenda-history-compact-time" aria-label="Jadwal kegiatan">
                            <strong>{{ $agenda->start_time && $agenda->end_time ? substr((string) $agenda->start_time, 0, 5).'–'.substr((string) $agenda->end_time, 0, 5) : 'Fleksibel' }}</strong>
                            @if($agenda->duration_minutes)<small>{{ \App\Support\SalesAgendaDurationFormatter::format((int) $agenda->duration_minutes) }}</small>@endif
                        </div>
                        <div class="sales-agenda-history-compact-content">
                            <div class="sales-agenda-history-compact-meta">
                                <span>{{ $agenda->scheduled_date->format('d/m/Y') }}</span>
                                <span class="sales-agenda-history-compact-category">{{ $agenda->sales_activity_category ?: 'Aktivitas Sales' }}</span>
                            </div>
                            <h3>{{ $agenda->title }}</h3>
                            <div class="sales-agenda-history-compact-status">
                                <x-crm.status-badge :variant="$agendaStatusVariant">{{ $agendaStatusLabel }}</x-crm.status-badge>
                            </div>
                            <div class="sales-agenda-history-actions"><a class="sales-agenda-history-detail" href="{{ route('sales-agendas.show', [$agenda, 'return_view' => 'all', 'return_work_date' => $agendaDate->toDateString()]) }}">Detail</a>@if($canEditDraft || $canEditSubmitted)<button type="button" class="sales-agenda-history-edit" data-agenda-edit data-agenda-id="{{ $agenda->id }}" data-agenda-update-url="{{ route($canEditSubmitted ? 'sales-agendas.submitted-plan.update' : 'sales-agendas.plan.update', $agenda) }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-category="{{ $agenda->sales_activity_category }}" data-agenda-start="{{ substr((string) $agenda->start_time, 0, 5) }}" data-agenda-end="{{ substr((string) $agenda->end_time, 0, 5) }}" data-agenda-location="{{ $agenda->location }}" @click="openAgendaEdit($event)">Ubah</button>@endif</div>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
        <x-crm.pagination :collection="$allAgendas" :show-per-page="false" />
    @endif
</section>
