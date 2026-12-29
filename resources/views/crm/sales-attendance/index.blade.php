@extends('layouts.crm')

@section('title', 'Absensi Sales OJT - Oasis CRM')

@section('content')
    <main class="mx-auto max-w-3xl space-y-6 px-4 py-6" data-sales-attendance>
        <header>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">Absensi Sales OJT</p>
            <h1 class="mt-2 text-2xl font-bold text-slate-900">Absen masuk dan pulang</h1>
            <p class="mt-1 text-sm text-slate-600">Tanggal server: {{ $serverDate }}</p>
        </header>

        @if (session('success'))
            <p class="rounded border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('success') }}</p>
        @endif

        <section class="rounded border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-700">
                {{ $state['is_free_day'] ? 'Absen tambahan' : 'Jadwal kerja hari ini' }}
            </p>
            @if ($state['location_points'] === [])
                <p class="mt-3 text-sm text-amber-700">Belum ada titik lokasi absen yang tersedia.</p>
            @else
                <p class="mt-3 text-sm text-slate-600">Titik lokasi absen siap diperiksa setelah lokasi GPS diaktifkan.</p>
            @endif
        </section>
    </main>
@endsection
