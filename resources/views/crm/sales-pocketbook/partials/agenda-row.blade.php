@php
    $rowTimeLabel = $agenda->start_time && $agenda->end_time
        ? str_replace(':', '.', substr((string) $agenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $agenda->end_time, 0, 5))
        : 'Fleksibel';
    $rowDurationLabel = \App\Support\SalesAgendaDurationFormatter::format((int) $agenda->duration_minutes);
@endphp
<li @class(['sales-agenda-row', 'sales-submitted-row' => $submittedRow ?? false, 'is-break' => $isBreak ?? false])>
    <span class="sales-agenda-row-main">
        <small class="sales-agenda-row-time">{{ $rowTimeLabel }} · {{ $rowDurationLabel }}</small>
        <strong>{{ $agenda->title }}</strong>
        <span class="sales-agenda-row-meta">
            <small>{{ $agenda->sales_activity_category ?: 'Lainnya' }}{{ isset($categorySuffix) && filled($categorySuffix) ? ' · '.$categorySuffix : '' }}@if((int) $agenda->created_by !== (int) $agenda->owner_user_id && $agenda->creator?->hasPrimaryRole('sales_coordinator')) · Dari koordinator @endif</small>
            @if($showStatus ?? false)<span class="sales-agenda-row-status {{ $statusClass ?? '' }}">{{ $statusLabel ?? '' }}</span>@endif
        </span>
    </span>
    <span class="sales-agenda-row-action">
        @if($showDelete ?? false)
            <button type="button" class="sales-receipt-row-action sales-receipt-row-action--delete" data-agenda-delete data-agenda-id="{{ $agenda->id }}" data-agenda-delete-url="{{ $deleteUrl }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-cancel="{{ $deleteCancel ?? 'false' }}" @click="requestAgendaDelete($event)">{{ $deleteLabel ?? 'Hapus' }}</button>
        @elseif($canEdit ?? false)
            <button type="button" class="sales-agenda-row-edit" data-agenda-edit data-agenda-id="{{ $agenda->id }}" data-agenda-update-url="{{ $updateUrl }}" data-agenda-token="{{ app(\App\Services\OptimisticLockService::class)->token($agenda) }}" data-agenda-title="{{ $agenda->title }}" data-agenda-category="{{ $agenda->sales_activity_category }}" data-agenda-start="{{ substr((string) $agenda->start_time, 0, 5) }}" data-agenda-end="{{ substr((string) $agenda->end_time, 0, 5) }}" data-agenda-location="{{ $agenda->location }}" data-agenda-delete-url="{{ $deleteUrl ?? '' }}" data-agenda-cancel="{{ $deleteCancel ?? 'false' }}" @click="openAgendaEdit($event)">Ubah</button>
        @endif
    </span>
</li>
