@extends('layouts.crm')

@section('title', 'Absensi Sales OJT - Oasis CRM')

@section('content')
    @php
        $attendance = $state['attendance'];
        $statusLabel = $state['status_label'];
    @endphp
    <main class="sales-attendance-page mx-auto max-w-3xl space-y-5 px-4 py-6 sm:px-6" data-server-date="{{ now(config('app.timezone'))->toDateString() }}"
          x-data="salesAttendance(@js([
              'points' => $state['location_points'],
              'attendance' => $attendance,
              'schedule' => $state['schedule'],
              'isFreeDay' => $state['is_free_day'],
              'csrf' => csrf_token(),
              'submitUrl' => route('sales-attendance.check-in'),
              'checkOutUrl' => $attendance ? route('sales-attendance.check-out', $attendance) : null,
          ]))">
        <header class="border-b-2 border-black pb-4">
            <div class="mb-4 flex flex-wrap justify-between gap-2">
                <x-crm.button variant="secondary" size="sm" :href="route('sales-agendas.index')">Kembali ke Buku Saku</x-crm.button>
                @can('create', \App\Models\SalesAttendanceLeave::class)
                    <x-crm.button size="sm" :href="route('sales-attendance.leaves.index')">
                        {{ app(\App\Services\ImpersonationService::class)->isActive(request()) ? 'Riwayat izin/sakit' : 'Ajukan izin/sakit' }}
                    </x-crm.button>
                @endcan
            </div>
            <p class="crm-type-label uppercase tracking-[0.18em] text-[var(--oasis-text-muted)]">Buku Saku Sales</p>
            <h1 class="crm-type-page-title mt-2">Absensi OJT</h1>
            <p class="crm-type-body mt-1 text-[var(--oasis-text-muted)]">{{ now(config('app.timezone'))->isoFormat('dddd, D MMMM Y') }}</p>
        </header>

        @if (session('success'))
            <div class="border-2 border-[var(--oasis-success)] bg-green-50 p-3 text-sm text-[var(--oasis-success)]" role="status">{{ session('success') }}</div>
        @endif

        <section class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_14rem]" aria-label="Status absensi">
            <div class="border-2 border-black bg-white p-4 shadow-[4px_4px_0_rgba(17,17,15,.14)]">
                <p class="crm-type-label uppercase tracking-wide text-[var(--oasis-text-muted)]">Status hari ini</p>
                @if ($statusLabel)
                    <p class="crm-type-section-title mt-2">{{ $statusLabel }}</p>
                @endif
                <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-[var(--oasis-text-muted)]">Masuk</dt>
                        <dd class="mt-1 font-semibold">{{ $attendance?->check_in_at?->timezone(config('app.timezone'))->format('H:i') ?? '-' }}</dd>
                        @if ($attendance?->check_in_status)
                            <dd>{{ $attendance->check_in_status->label() }}</dd>
                        @endif
                    </div>
                    <div>
                        <dt class="text-[var(--oasis-text-muted)]">Pulang</dt>
                        <dd class="mt-1 font-semibold">{{ $attendance?->check_out_at?->timezone(config('app.timezone'))->format('H:i') ?? '-' }}</dd>
                        @if ($attendance?->check_out_status)
                            <dd>{{ $attendance->check_out_status->label() }}</dd>
                        @endif
                    </div>
                </dl>
            </div>
            <div class="border-2 border-black bg-[var(--oasis-yellow)] p-4">
                <p class="crm-type-label uppercase tracking-wide">Jadwal</p>
                @if ($state['is_free_day'])
                    <p class="mt-2 text-lg font-black">Hari bebas</p>
                    <p class="mt-1 text-sm">Hari bebas tetap dapat dicatat.</p>
                @else
                    <p class="mt-2 text-lg font-black">{{ $state['schedule']['start_time'] ?? '-' }}–{{ $state['schedule']['end_time'] ?? '-' }}</p>
                    <p class="mt-1 text-sm">Waktu mengikuti Pengaturan.</p>
                    <p class="mt-3 text-xs text-[var(--oasis-text-muted)]">Status: Tepat waktu, Terlambat, atau Pulang cepat.</p>
                @endif
            </div>
        </section>

        <section x-show="!complete" x-cloak class="border-2 border-black bg-[var(--oasis-sales-paper)] p-4 shadow-[4px_4px_0_rgba(17,17,15,.14)]" aria-labelledby="camera-title">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="crm-type-label uppercase tracking-wide text-[var(--oasis-text-muted)]">Bukti kamera</p>
                    <h2 id="camera-title" class="crm-type-section-title mt-1">Ambil foto langsung</h2>
                </div>
                <span class="border border-black px-2 py-1 text-xs font-bold" x-text="cameraState === 'captured' ? 'Foto siap' : cameraState === 'ready' ? 'Kamera aktif' : 'Belum siap'">Belum siap</span>
            </div>
            <div x-ref="cameraFrame" class="mt-4 overflow-hidden border-2 border-black bg-black" style="aspect-ratio: 16 / 9;">
                <video x-ref="video" x-show="!photo" class="h-full w-full object-contain" autoplay playsinline muted aria-label="Pratinjau kamera"></video>
                <canvas x-ref="canvas" x-show="photo" x-cloak class="h-full w-full object-contain" role="img" aria-label="Pratinjau foto"></canvas>
            </div>
            <p class="mt-3 text-sm text-[var(--oasis-text-muted)]">Galeri tidak digunakan. Foto diproses dan disimpan privat.</p>
            <div class="mt-4 flex flex-col gap-2 sm:flex-row">
                <x-crm.button type="button" variant="secondary" x-show="!stream && !photo" ::disabled="complete || cameraState === 'starting'" @click="startCamera()">Aktifkan kamera</x-crm.button>
                <x-crm.button type="button" variant="secondary" x-show="stream" x-cloak ::disabled="cameraState !== 'ready'" @click="switchCamera()">Ganti kamera</x-crm.button>
                <x-crm.button type="button" variant="primary" accent="sales" x-show="!photo" ::disabled="cameraState !== 'ready'" @click="capture()">Ambil foto</x-crm.button>
                <x-crm.button type="button" variant="secondary" x-show="photo" x-cloak ::disabled="pending || locating" @click="startCamera()">Ambil ulang</x-crm.button>
            </div>
        </section>

        <section x-show="!complete" x-cloak class="border-2 border-black bg-white p-4" aria-labelledby="location-title">
            <p class="crm-type-label uppercase tracking-wide text-[var(--oasis-text-muted)]">Lokasi perangkat</p>
            <h2 id="location-title" class="crm-type-section-title mt-1">GPS akurasi maksimal 100 meter</h2>
            <p class="mt-2 text-sm" role="status" x-text="locating ? 'Memeriksa lokasi…' : locationSummary">Lokasi belum diperiksa.</p>
            <x-crm.button type="button" variant="secondary" class="mt-3" x-show="photo" x-cloak ::disabled="pending || locating" @click="locate()">Cek lokasi lagi</x-crm.button>
            <template x-if="points.length === 0">
                <p class="mt-3 border-l-4 border-[var(--oasis-danger)] bg-red-50 p-3 text-sm text-[var(--oasis-danger)]">Belum ada titik lokasi absen aktif untuk cabang atau proyek Anda. Mutasi dinonaktifkan.</p>
            </template>
            <template x-if="points.length > 0 && nearest">
                <p class="mt-3 text-xs text-[var(--oasis-text-muted)]">Titik terdekat ditampilkan sebagai perkiraan. Server memilih ulang titik dan radius saat dikirim.</p>
            </template>
            <ul class="mt-3 space-y-1 text-xs text-[var(--oasis-text-muted)]" aria-label="Titik lokasi yang dapat digunakan">
                @foreach ($state['location_points'] as $point)
                    <li>{{ $point['name'] }} · radius {{ $point['radius_meter'] }} meter</li>
                @endforeach
            </ul>
        </section>

        <div x-show="error" x-cloak class="border-2 border-[var(--oasis-danger)] bg-red-50 p-3 text-sm text-[var(--oasis-danger)]" role="alert" x-text="error"></div>
        <p x-show="pending" x-cloak class="text-sm text-[var(--oasis-text-muted)]" role="status">Menyimpan absensi…</p>

        <section class="border-t-2 border-black pt-4">
            <x-crm.button type="button" variant="primary" accent="sales" size="lg" class="w-full sm:w-auto" x-show="!complete" x-cloak ::disabled="!canSubmit" ::aria-busy="pending" @click="submit()" x-text="actionLabel">{{ $attendance?->check_in_at && ! $attendance?->check_out_at ? 'Absen pulang' : 'Absen masuk' }}</x-crm.button>
            <p class="mt-2 text-xs text-[var(--oasis-text-muted)]" x-show="!complete">Ambil foto dan aktifkan GPS sebelum mengirim absensi.</p>
            <p class="mt-2 text-sm font-semibold text-[var(--oasis-success)]" x-show="complete">Absensi hari ini sudah lengkap.</p>
        </section>
    </main>
@endsection
