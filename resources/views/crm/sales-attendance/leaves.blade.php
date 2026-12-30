@extends('layouts.crm')

@section('title', 'Izin/Sakit Saya - Oasis CRM')

@section('content')
    @php
        $isImpersonating = app(\App\Services\ImpersonationService::class)->isActive(request());
        $today = now(config('app.timezone'))->startOfDay();
        $earliest = $today->copy()->subDays($backdateDays)->toDateString();
        $type = old('type') === 'sakit' ? 'sakit' : 'izin';
    @endphp
    <div class="mx-auto max-w-4xl space-y-5">
        <x-crm.page-header variant="canonical" eyebrow="Absensi OJT" title="Izin/Sakit Saya">
            <x-slot:actions>
                <x-crm.button size="sm" :href="route('sales-agendas.index')">Kembali ke Buku Saku</x-crm.button>
                @can('view', \App\Models\SalesAttendance::class)
                    <x-crm.button size="sm" :href="route('sales-attendance.index')">Absensi OJT</x-crm.button>
                @endcan
            </x-slot:actions>
        </x-crm.page-header>

        @if($errors->any())
            <x-crm.alert variant="error" title="Pengajuan belum diproses.">{{ $errors->first() }}</x-crm.alert>
        @endif
        @if($isImpersonating)
            <x-crm.alert>Dalam mode impersonasi, Anda hanya dapat melihat riwayat pengajuan.</x-crm.alert>
        @elseif(! config('app.read_only'))
            @can('create', \App\Models\SalesAttendanceLeave::class)
                <form method="POST" action="{{ route('sales-attendance.leaves.store') }}" enctype="multipart/form-data"
                      class="grid gap-4 border-2 border-black bg-white p-4 sm:p-5" aria-labelledby="leave-heading"
                      x-data="{ type: @js($type), sending: false }" @submit="sending = true">
                    @csrf
                    <div>
                        <h2 id="leave-heading" class="crm-type-section-title">Ajukan izin/sakit</h2>
                        <p class="mt-1 text-sm text-[var(--oasis-text-muted)]">
                            {{ $backdateDays ? "Tanggal mulai boleh mundur hingga {$backdateDays} hari kalender." : 'Tanggal mulai paling awal hari ini.' }}
                            Maksimal {{ $maxDays }} hari kerja, tidak termasuk akhir pekan dan hari libur nasional atau cabang.
                        </p>
                    </div>
                    <div class="grid items-start gap-3 sm:grid-cols-3">
                        <x-crm.field label="Jenis pengajuan" for="leave-type" required :error="$errors->first('type')">
                            <select id="leave-type" name="type" required x-model="type" @error('type') aria-invalid="true" aria-describedby="leave-type-error" @enderror>
                                <option value="izin" @selected($type === 'izin')>Izin</option>
                                <option value="sakit" @selected($type === 'sakit')>Sakit</option>
                            </select>
                        </x-crm.field>
                        @foreach(['start_date' => 'Tanggal mulai', 'end_date' => 'Tanggal selesai'] as $field => $label)
                            <x-crm.field :label="$label" :for="$field" required :error="$errors->first($field)">
                                <x-crm.date-field :id="$field" :name="$field" :aria-label="$label" :aria-describedby="$errors->has($field) ? $field.'-error' : null"
                                                  :value="is_string(old($field)) ? old($field) : $today->toDateString()"
                                                  :min="$earliest" required tabindex="-1" />
                            </x-crm.field>
                        @endforeach
                    </div>
                    <x-crm.field label="Alasan" for="leave-reason" required :error="$errors->first('reason')">
                        <textarea id="leave-reason" name="reason" rows="3" required maxlength="2000"
                                  @error('reason') aria-invalid="true" aria-describedby="leave-reason-error" @enderror>{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
                    </x-crm.field>
                    <x-crm.field label="Foto bukti" for="leave-photo" class="min-w-0 grid-cols-1" :error="$errors->first('photo')"
                                 hint="Wajib untuk Sakit, opsional untuk Izin. JPEG, PNG, atau WebP maksimal 10 MB.">
                        <input id="leave-photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"
                               :required="type === 'sakit'"
                               @error('photo') aria-invalid="true" aria-describedby="leave-photo-hint leave-photo-error" @enderror
                               class="min-w-0 file:mr-3 file:cursor-pointer file:border file:border-black file:px-2 file:py-1 file:font-bold">
                    </x-crm.field>
                    <x-crm.button type="submit" variant="primary" accent="sales" class="sm:justify-self-end" ::disabled="sending" ::aria-busy="sending"
                                  x-text="sending ? 'Mengirim…' : 'Kirim pengajuan'">Kirim pengajuan</x-crm.button>
                </form>
            @endcan
        @endif

        <section aria-labelledby="history-heading" class="border-2 border-black bg-white">
            <h2 id="history-heading" class="crm-type-section-title border-b-2 border-black bg-[var(--oasis-yellow)] px-4 py-3">Riwayat pengajuan</h2>
            <div class="divide-y divide-[var(--oasis-border)]">
                @forelse($leaves as $leave)
                    @php
                        $period = $leave->start_date->locale('id')->translatedFormat('d M Y').' – '.$leave->end_date->locale('id')->translatedFormat('d M Y');
                        $variant = match ($leave->status) {
                            'approved' => 'success', 'rejected' => 'danger', 'pending' => 'pending', default => 'neutral',
                        };
                    @endphp
                    <article class="grid gap-2 p-4 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-bold">{{ ucfirst($leave->type) }} · {{ $period }}</h3>
                            <x-crm.status-badge :variant="$variant">{{ $leave->statusLabel() }}</x-crm.status-badge>
                        </div>
                        <p class="text-[var(--oasis-text-muted)]">{{ $leave->branch?->name }}</p>
                        @can('photo', $leave)
                            <p class="whitespace-pre-line break-words"><strong>Alasan:</strong> {{ $leave->reason }}</p>
                            @if($leave->rejection_reason)
                                <p class="whitespace-pre-line break-words text-[var(--oasis-danger)]"><strong>Alasan penolakan:</strong> {{ $leave->rejection_reason }}</p>
                            @endif
                            @if($leave->photo_path)
                                <x-crm.button size="sm" class="justify-self-start" :href="route('sales-attendance.leaves.photo', $leave)" target="_blank" rel="noopener">Lihat foto bukti <span class="sr-only">(tab baru)</span></x-crm.button>
                            @endif
                        @endcan
                        @if($leave->status === 'pending' && ! $isImpersonating && ! config('app.read_only'))
                            @can('cancel', $leave)
                                <x-crm.button variant="danger" size="sm" class="justify-self-start" @click="$dispatch('oasis:modal-open', { name: 'cancel-leave-{{ $leave->id }}', trigger: $el })">Batalkan pengajuan</x-crm.button>
                                <x-crm.modal name="cancel-leave-{{ $leave->id }}" title="Batalkan pengajuan?" size="sm">
                                    <p>{{ ucfirst($leave->type) }} · {{ $period }}</p>
                                    <p class="mt-2">Pembatalan tidak bisa diurungkan. Anda dapat membuat pengajuan baru.</p>
                                    <form method="POST" action="{{ route('sales-attendance.leaves.cancel', $leave) }}" class="mt-4 flex flex-wrap justify-end gap-2">
                                        @csrf
                                        <x-crm.button @click="hide()">Kembali</x-crm.button>
                                        <x-crm.button type="submit" variant="danger">Ya, batalkan pengajuan</x-crm.button>
                                    </form>
                                </x-crm.modal>
                            @endcan
                        @endif
                    </article>
                @empty
                    <x-crm.empty-state title="Belum ada pengajuan izin/sakit." />
                @endforelse
            </div>
            @if($leaves->hasPages())
                <x-crm.pagination :collection="$leaves" :show-per-page="false" />
            @endif
        </section>
    </div>
@endsection
