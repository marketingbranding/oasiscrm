@extends('layouts.crm')

@section('title', 'Persetujuan Izin/Sakit - Oasis CRM')

@section('content')
    @php
        $isImpersonating = app(\App\Services\ImpersonationService::class)->isActive(request());
    @endphp
    <div class="mx-auto max-w-4xl space-y-5">
        <x-crm.page-header variant="canonical" eyebrow="Absensi OJT" title="Persetujuan izin/sakit">
            <x-slot:actions>
                @can('viewAny', \App\Models\SalesLead::class)
                    <x-crm.button size="sm" :href="route('sales-pocketbook.index')">Kembali ke Buku Saku</x-crm.button>
                @endcan
                @if(app(\App\Services\SalesAttendanceRecapService::class)->canAccess(auth()->user()))
                    <x-crm.button size="sm" :href="route('sales-attendance-recap.index')">Rekap Absensi OJT</x-crm.button>
                @endif
            </x-slot:actions>
        </x-crm.page-header>

        @if($isImpersonating)
            <x-crm.alert>Dalam mode impersonasi, Anda hanya dapat melihat pengajuan.</x-crm.alert>
        @endif
        @if($errors->any() && ! $errors->has('rejection_reason'))
            <x-crm.alert variant="error" title="Keputusan belum tersimpan.">{{ $errors->first() }}</x-crm.alert>
        @endif

        <section aria-labelledby="pending-heading" class="border-2 border-black bg-white">
            <h2 id="pending-heading" class="crm-type-section-title border-b-2 border-black bg-[var(--oasis-yellow)] px-4 py-3">
                Menunggu persetujuan ({{ $leaves->count() }})
            </h2>
            <div class="divide-y divide-[var(--oasis-border)]">
                @forelse($leaves as $leave)
                    @php
                        $period = $leave->start_date->locale('id')->translatedFormat('d M Y').' – '.$leave->end_date->locale('id')->translatedFormat('d M Y');
                        $rejectError = in_array(old('leave_id'), [$leave->id, (string) $leave->id], true) ? $errors->first('rejection_reason') : null;
                    @endphp
                    <article class="grid gap-3 p-4 text-sm" aria-labelledby="leave-{{ $leave->id }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 id="leave-{{ $leave->id }}" class="font-bold break-words">{{ $leave->user->name }} · {{ $leave->branch?->name }}</h3>
                            <p><strong>{{ ucfirst($leave->type) }}</strong> · {{ $period }}</p>
                        </div>
                        @can('photo', $leave)
                            <p class="whitespace-pre-line break-words"><strong>Alasan:</strong> {{ $leave->reason }}</p>
                            @if($leave->photo_path)
                                <x-crm.button size="sm" class="justify-self-start" :href="route('sales-attendance.leaves.photo', $leave)" target="_blank" rel="noopener">Lihat foto bukti <span class="sr-only">(tab baru)</span></x-crm.button>
                            @endif
                        @endcan
                        @if(! $isImpersonating && ! config('app.read_only'))
                            @can('decide', $leave)
                                <div class="flex flex-wrap justify-end gap-2" x-data="{ rejecting: @js((bool) $rejectError) }">
                                    <x-crm.button variant="danger" class="grow sm:grow-0" @click="rejecting = true; $dispatch('oasis:modal-open', { name: 'decide-leave-{{ $leave->id }}', trigger: $el })">Tolak</x-crm.button>
                                    <x-crm.button variant="primary" accent="sales" class="grow sm:grow-0" @click="rejecting = false; $dispatch('oasis:modal-open', { name: 'decide-leave-{{ $leave->id }}', trigger: $el })">Setujui</x-crm.button>
                                    <x-crm.modal name="decide-leave-{{ $leave->id }}" title="Konfirmasi keputusan" :initially-open="(bool) $rejectError" size="sm">
                                        <p class="font-bold break-words">{{ $leave->user->name }} · {{ $leave->branch?->name }}</p>
                                        <p>{{ ucfirst($leave->type) }} · {{ $period }}</p>
                                        <form x-show="rejecting" class="mt-4 grid gap-4" method="POST" action="{{ route('sales-attendance-approvals.reject', $leave) }}">
                                            @csrf
                                            <input type="hidden" name="leave_id" value="{{ $leave->id }}">
                                            <x-crm.field label="Alasan penolakan" for="rejection-{{ $leave->id }}" required :error="$rejectError">
                                                <textarea id="rejection-{{ $leave->id }}" name="rejection_reason" rows="3" required maxlength="2000"
                                                          @if($rejectError) aria-invalid="true" aria-describedby="rejection-{{ $leave->id }}-error" @endif>{{ $rejectError && is_string(old('rejection_reason')) ? old('rejection_reason') : '' }}</textarea>
                                            </x-crm.field>
                                            <div class="flex flex-wrap justify-end gap-2">
                                                <x-crm.button @click="hide()">Kembali</x-crm.button>
                                                <x-crm.button variant="danger" type="submit">Tolak pengajuan</x-crm.button>
                                            </div>
                                        </form>
                                        <form x-show="!rejecting" class="mt-4 flex flex-wrap justify-end gap-2" method="POST" action="{{ route('sales-attendance-approvals.approve', $leave) }}">
                                            @csrf
                                            <x-crm.button @click="hide()">Kembali</x-crm.button>
                                            <x-crm.button variant="primary" accent="sales" type="submit">Setujui pengajuan</x-crm.button>
                                        </form>
                                    </x-crm.modal>
                                </div>
                            @endcan
                        @endif
                    </article>
                @empty
                    <x-crm.empty-state title="Tidak ada pengajuan yang menunggu persetujuan." />
                @endforelse
            </div>
        </section>
    </div>
@endsection
