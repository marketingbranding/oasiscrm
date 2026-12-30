@extends('layouts.crm')

@section('title', 'Rekap Absensi OJT - Oasis CRM')

@section('content')
@php
    $formatDistance = static function ($meters): string {
        if ($meters === null || ! is_numeric($meters)) {
            return '-';
        }
        $meters = (float) $meters;

        return $meters < 1000
            ? ((int) round($meters)).' m'
            : (((($km = $meters / 1000)) >= 10) ? ((int) round($km)).' km' : rtrim(rtrim(number_format($km, 2, '.', ''), '0'), '.').' km');
    };
    $formatAccuracy = static function ($accuracy): string {
        if ($accuracy === null || ! is_numeric($accuracy)) {
            return '-';
        }

        return '±'.rtrim(rtrim(number_format((float) $accuracy, 2, '.', ''), '0'), '.').' m';
    };
    $formatTime = static function ($at): string {
        return $at ? $at->timezone(config('app.timezone'))->format('H:i') : '-';
    };
    $statusLabels = [
        'checked_in' => 'Sudah masuk',
        'late' => 'Terlambat',
        'not_yet' => 'Belum absen',
        'izin' => 'Izin',
        'sakit' => 'Sakit',
        'pending' => 'Menunggu persetujuan',
    ];
@endphp

<x-crm.page-header variant="canonical" eyebrow="Absensi Sales" title="Rekap Absensi OJT" description="Lihat absensi harian dan status pengajuan izin atau sakit.">
    @can('review', \App\Models\SalesAttendanceLeave::class)
        <x-slot:actions>
            <x-crm.button variant="secondary" :href="route('sales-attendance-approvals.index')">Persetujuan izin/sakit</x-crm.button>
        </x-slot:actions>
    @endcan
</x-crm.page-header>

<div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6" aria-label="Ringkasan absensi">
    @foreach($statusLabels as $key => $label)
        <div class="flex flex-col justify-between gap-1 border-2 border-black bg-white p-3">
            <p class="text-sm text-[var(--oasis-text-muted)]">{{ $label }}</p>
            <p class="text-2xl font-black">{{ $summary[$key] }}</p>
        </div>
    @endforeach
</div>

<form method="GET" action="{{ route('sales-attendance-recap.index') }}">
    <x-crm.toolbar label="Filter rekap absensi OJT">
        <x-crm.field label="Tanggal" for="recap-date">
            <x-crm.date-field id="recap-date" name="date" :value="$filterDate" required />
        </x-crm.field>
        @if($branches->count() > 1)
            <x-crm.field label="Cabang" for="recap-branch">
                <select id="recap-branch" name="branch_id" class="crm-control">
                    <option value="" @selected($selectedBranchId === null)>Semua cabang</option>
                    @foreach($branches as $branchOption)
                        <option value="{{ $branchOption->id }}" @selected((int) $selectedBranchId === (int) $branchOption->id)>{{ $branchOption->name }}</option>
                    @endforeach
                </select>
            </x-crm.field>
        @elseif($branches->count() === 1)
            <input type="hidden" name="branch_id" value="{{ $branches->first()->id }}">
        @endif
        <x-crm.field label="Nama" for="recap-name">
            <input id="recap-name" type="text" name="q" class="crm-control" value="{{ $filterName }}" placeholder="Cari nama sales" autocomplete="off">
        </x-crm.field>
        <x-slot:actions>
            <x-crm.button variant="secondary" :href="route('sales-attendance-recap.index')">Atur Ulang</x-crm.button>
            <x-crm.button type="submit" variant="primary" accent="sales">Terapkan Filter</x-crm.button>
        </x-slot:actions>
    </x-crm.toolbar>
</form>

<x-crm.section id="attendance-recap-results" title="Hasil Rekap" description="Absensi pada {{ \Carbon\CarbonImmutable::parse($filterDate, config('app.timezone'))->locale('id')->translatedFormat('l, d F Y') }}.">
    <div class="crm-table-scroll">
        <table class="crm-data-table">
            <thead>
                <tr><th>Nama</th><th>Cabang</th><th>Masuk</th><th>Pulang</th><th>Titik</th><th>Jarak</th><th>Akurasi</th><th>Foto</th></tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                    @php($attendance = $row['attendance'])
                    <tr>
                        <td>
                            <strong>{{ $row['user']->name }}</strong>
                            @if($row['is_free_day'] && $attendance)
                                <span class="ml-1 border border-black bg-[var(--oasis-yellow)] px-1.5 py-0.5 text-xs font-bold">Absen tambahan</span>
                            @endif
                        </td>
                        <td>{{ $row['branch']?->name ?? '-' }}</td>
                        <td>
                            @if($attendance?->check_in_at)
                                <strong>{{ $formatTime($attendance->check_in_at) }}</strong>
                                @if($row['is_free_day'])
                                    <span class="text-xs font-bold">Absen tambahan</span>
                                @elseif($attendance->check_in_status)
                                    <span class="text-xs">{{ $attendance->check_in_status->label() }}</span>
                                @endif
                            @else
                                <span class="font-bold">{{ $statusLabels[$row['status']] }}</span>
                            @endif
                        </td>
                        <td>
                            @if($attendance?->check_out_at)
                                <strong>{{ $formatTime($attendance->check_out_at) }}</strong>
                                @if(! $row['is_free_day'] && $attendance->check_out_status)
                                    <span class="text-xs">{{ $attendance->check_out_status->label() }}</span>
                                @endif
                                <span class="block text-xs text-[var(--oasis-text-muted)]">{{ $attendance->check_out_location_name ?? '-' }} · {{ $formatDistance($attendance->check_out_distance_meter) }} · {{ $formatAccuracy($attendance->check_out_accuracy_meter) }}</span>
                            @elseif($attendance)
                                <span class="text-[var(--oasis-text-muted)]">Belum pulang</span>
                            @else
                                <span>-</span>
                            @endif
                        </td>
                        <td>{{ $attendance?->check_in_location_name ?? '-' }}</td>
                        <td>{{ $formatDistance($attendance?->check_in_distance_meter) }}</td>
                        <td>{{ $formatAccuracy($attendance?->check_in_accuracy_meter) }}</td>
                        <td class="crm-actions">
                            @if($attendance?->check_in_photo_path)
                                <x-crm.button variant="secondary" size="sm" target="_blank" rel="noopener" :href="route('sales-attendance-recap.photo', [$attendance, 'check_in'])">Foto masuk</x-crm.button>
                            @endif
                            @if($attendance?->check_out_photo_path)
                                <x-crm.button variant="secondary" size="sm" target="_blank" rel="noopener" :href="route('sales-attendance-recap.photo', [$attendance, 'check_out'])">Foto pulang</x-crm.button>
                            @endif
                            @if(! $attendance?->check_in_photo_path && ! $attendance?->check_out_photo_path)
                                <span>-</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8"><x-crm.empty-state title="Tidak ada data absensi untuk filter ini." /></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-crm.section>
@endsection
