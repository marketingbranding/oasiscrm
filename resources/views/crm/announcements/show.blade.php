@extends('layouts.crm')

@section('title', 'Pengumuman')

@section('content')
<div class="crm-page mx-auto max-w-2xl">
    <x-crm.page-header
        variant="canonical"
        eyebrow="Pengumuman"
        title="{{ $announcement->title }}"
        description="Dari {{ $announcement->sentBy?->name ?? 'Superadmin' }} · {{ $announcement->sent_at?->format('d/m/Y H:i') }}"
    />

    <x-crm.card padding="lg">
        <x-crm.announcement-body :html="$bodyHtml" />

        <div class="mt-6 flex justify-end">
            <x-crm.button :href="route(auth()->user()->landingRouteName())" variant="secondary">Kembali</x-crm.button>
        </div>
    </x-crm.card>
</div>
@endsection
