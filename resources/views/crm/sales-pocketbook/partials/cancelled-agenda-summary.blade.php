@php
    $cancelledAgendas = collect($cancelledAgendas ?? [])->filter(fn ($agenda): bool => $agenda instanceof \App\Models\ContentItem);
    app(\App\Services\CoordinatorAgendaActionService::class)->annotateCancellationReasons($cancelledAgendas);
@endphp
@if($cancelledAgendas->isNotEmpty())
    <details class="cancelled-agenda-summary">
        <summary>{{ $cancelledAgendas->count() }} kegiatan dibatalkan</summary>
        <ul>
            @foreach($cancelledAgendas as $cancelledAgenda)
                <li>
                    <strong>{{ $cancelledAgenda->title }}</strong>
                    @if($cancelledAgenda->cancellation_reason)
                        <span>— {{ $cancelledAgenda->cancellation_reason }}@if($cancelledAgenda->cancellation_note) ({{ $cancelledAgenda->cancellation_note }})@endif</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif
