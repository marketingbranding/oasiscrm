@if(auth()->check() && app(\App\Services\SalesAttendanceRecapService::class)->canAccess(auth()->user()))
    <div class="border-2 border-black bg-[var(--oasis-yellow)] p-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm font-bold">Rekap Absensi OJT</p>
            <x-crm.button variant="secondary" size="sm" class="w-full sm:w-auto" :href="route('sales-attendance-recap.index')">Lihat rekap absensi</x-crm.button>
        </div>
    </div>
@endif
