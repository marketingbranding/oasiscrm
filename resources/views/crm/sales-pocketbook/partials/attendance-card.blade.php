@if(isset($attendanceCard) && $attendanceCard)
    @php
        $cardAttendance = $attendanceCard['attendance'];
        $cardSchedule = $attendanceCard['schedule'];
        $cardIsFreeDay = $attendanceCard['is_free_day'];
        $checkInTime = $cardAttendance?->check_in_at?->timezone(config('app.timezone'))->format('H:i');
        $checkOutTime = $cardAttendance?->check_out_at?->timezone(config('app.timezone'))->format('H:i');
        $checkInStatusLabel = $cardIsFreeDay ? null : $cardAttendance?->check_in_status?->label();
        $checkOutStatusLabel = $cardIsFreeDay ? null : $cardAttendance?->check_out_status?->label();
    @endphp
    <section class="sales-attendance-card border-2 border-black bg-[var(--oasis-yellow)] p-3 sm:p-4" aria-labelledby="attendance-card-title" data-attendance-card>
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="attendance-card-title" class="crm-type-section-title">Absensi hari ini</h2>
                    @if($cardIsFreeDay)
                        <span class="border border-black bg-white px-2 py-0.5 text-xs font-bold">Absen tambahan</span>
                    @endif
                </div>
                @if(! $checkInTime)
                    <p class="mt-1 text-sm">
                        @if($cardIsFreeDay)
                            Hari bebas — belum absen masuk.
                        @else
                            Jadwal masuk {{ substr((string) ($cardSchedule['start_time'] ?? '-'), 0, 5) }} · belum absen masuk.
                        @endif
                    </p>
                @elseif(! $checkOutTime)
                    <p class="mt-1 text-sm">Masuk <strong>{{ $checkInTime }}</strong>@if($checkInStatusLabel) · {{ $checkInStatusLabel }}@endif</p>
                @else
                    <p class="mt-1 text-sm">Masuk <strong>{{ $checkInTime }}</strong>@if($checkInStatusLabel) · {{ $checkInStatusLabel }}@endif</p>
                    <p class="text-sm">Pulang <strong>{{ $checkOutTime }}</strong>@if($checkOutStatusLabel) · {{ $checkOutStatusLabel }}@endif</p>
                @endif
            </div>
            <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                @if(! $checkInTime || ! $checkOutTime)
                    <x-crm.button variant="primary" accent="sales" size="sm" class="min-h-11 grow" :href="route('sales-attendance.index')">{{ $checkInTime ? 'Absen pulang' : 'Absen masuk' }}</x-crm.button>
                @endif
                @can('create', \App\Models\SalesAttendanceLeave::class)
                    <x-crm.button size="sm" class="min-h-11 grow" :href="route('sales-attendance.leaves.index')">
                        {{ app(\App\Services\ImpersonationService::class)->isActive(request()) ? 'Riwayat izin/sakit' : 'Ajukan izin/sakit' }}
                    </x-crm.button>
                @endcan
            </div>
        </div>
    </section>
@endif
