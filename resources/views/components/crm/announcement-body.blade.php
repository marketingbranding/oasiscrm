@props(['body' => null, 'html' => null])

@php
    $rendered = $html ?? app(\App\Services\AnnouncementService::class)->bodyHtml((string) $body);
@endphp

<div {{ $attributes->class(['announcement-body']) }}>{!! $rendered !!}</div>
