@php
    $canViewRecap = auth()->check() && app(\App\Services\SalesAttendanceRecapService::class)->canAccess(auth()->user());
    $canReviewLeaves = auth()->user()?->can('review', \App\Models\SalesAttendanceLeave::class);
@endphp
@if($canViewRecap || $canReviewLeaves)
    <div class="flex flex-wrap items-center justify-between gap-2 border-2 border-black bg-[var(--oasis-yellow)] p-3">
        <p class="text-sm font-bold">{{ $canViewRecap ? 'Rekap Absensi OJT' : 'Absensi OJT' }}</p>
        <div class="flex w-full flex-wrap gap-2 sm:w-auto">
            @if($canReviewLeaves)
                <x-crm.button size="sm" class="grow" :href="route('sales-attendance-approvals.index')">
                    Persetujuan izin/sakit ({{ $pendingLeaveCount ?? 0 }} menunggu)
                </x-crm.button>
            @endif
            @if($canViewRecap)
                <x-crm.button size="sm" class="grow" :href="route('sales-attendance-recap.index')">Lihat rekap absensi</x-crm.button>
            @endif
        </div>
    </div>
@endif
