@php($hasActivityReminder = in_array(\App\Services\SalesDailyReminderService::KEY, $dailyReminder['reminderKeys'], true))
<div x-data="salesDailyReminder(@js([
        ...$dailyReminder,
        'userId' => auth()->id(),
        'reminderKey' => \App\Services\SalesDailyReminderService::KEY,
        'attendanceKey' => \App\Services\SalesDailyReminderService::ATTENDANCE_KEY,
    ]))"
     x-show="open" x-cloak
     @keydown.escape.window="if (open && !conflictOpen()) close()"
     @click.self="if (!conflictOpen()) close()"
     @oasis:announcement-open.window="open = false; restoreBodyScroll()"
     class="sales-daily-reminder-backdrop fixed inset-0 z-[900] flex items-center justify-center bg-black/70 p-4">
    <div x-ref="dialog" @keydown.tab="trapFocus($event)" role="dialog" aria-modal="true" aria-labelledby="sales-daily-reminder-title"
         aria-describedby="sales-daily-reminder-description"
         class="sales-daily-reminder-dialog w-full max-w-lg border-2 border-black bg-white shadow-[7px_7px_0_#000]">
        <div class="sales-daily-reminder-header">
            <div><span class="sales-daily-reminder-eyebrow">Buku Saku Sales</span><h2 id="sales-daily-reminder-title">Pengingat Hari Ini</h2></div>
            <button type="button" @click="close()" class="sales-daily-reminder-close" aria-label="Tutup pengingat">&times;</button>
        </div>
        <div class="sales-daily-reminder-body">
            <p id="sales-daily-reminder-description">Periksa catatan hari ini di Buku Saku Sales.</p>
            <div class="sales-daily-reminder-status" aria-label="Aktivitas yang perlu diperhatikan">
                @if($hasActivityReminder && ! $dailyReminder['hasAssignedProject'])
                    <p x-show="showActivity" class="sales-daily-reminder-status-item sales-daily-reminder-status-item--danger"><strong>Proyek belum tersedia</strong><span>Anda belum ditugaskan ke proyek. Hubungi admin pusat.</span></p>
                @endif
                @if($hasActivityReminder && $dailyReminder['todayLeadCount'] === 0 && $dailyReminder['hasAssignedProject'])
                    <p x-show="showActivity" class="sales-daily-reminder-status-item"><strong>Lead hari ini</strong><span>Belum ada lead yang dicatat hari ini.</span></p>
                @endif
                @if($hasActivityReminder && $dailyReminder['todayAgendaCount'] === 0)
                    <p x-show="showActivity" class="sales-daily-reminder-status-item"><strong>Kegiatan hari ini</strong><span>Belum ada kegiatan hari ini.</span></p>
                @endif
                @if($hasActivityReminder && $dailyReminder['missingAgendaResultCount'] > 0)
                    <p x-show="showActivity" class="sales-daily-reminder-status-item sales-daily-reminder-status-item--warning"><strong>Hasil belum lengkap</strong><span>Ada {{ $dailyReminder['missingAgendaResultCount'] }} kegiatan selesai yang belum memiliki hasil.</span></p>
                @endif
                @if($dailyReminder['attendanceNeedsAction'])
                    <p x-show="showAttendance" class="sales-daily-reminder-status-item sales-daily-reminder-status-item--warning"><strong>Absensi belum lengkap</strong><span>{{ $dailyReminder['attendanceAction'] }} untuk mencatat absensi hari ini.</span></p>
                @endif
            </div>
            @if($hasActivityReminder)
                <label x-show="showActivity" for="sales-daily-reminder-hide-today" class="sales-daily-reminder-option">
                    <input id="sales-daily-reminder-hide-today" type="checkbox" x-model="hideToday">
                    <span>Sembunyikan pengingat Lead dan Agenda untuk hari ini</span>
                </label>
            @endif
            @if($dailyReminder['attendanceNeedsAction'])
                <label x-show="showAttendance" for="sales-attendance-hide-today" class="sales-daily-reminder-option">
                    <input id="sales-attendance-hide-today" type="checkbox" x-model="hideAttendanceToday">
                    <span>Sembunyikan pengingat absensi hari ini</span>
                </label>
            @endif
            <div class="sales-daily-reminder-actions">
                @if($hasActivityReminder && $dailyReminder['hasAssignedProject'])
                    <x-crm.button x-show="showActivity" type="button" variant="primary" accent="sales" ::disabled="actionPending" ::aria-busy="actionPending" data-lead-input-url="{{ $dailyReminder['leadInputUrl'] }}" @click="navigate($el.dataset.leadInputUrl)">Input Lead</x-crm.button>
                @endif
                @if($hasActivityReminder)
                    <button x-show="showActivity" type="button" :disabled="actionPending" :aria-busy="actionPending" data-agenda-input-url="{{ $dailyReminder['agendaInputUrl'] }}" @click="navigate($el.dataset.agendaInputUrl)" class="crm-button crm-button--secondary crm-button--md">Isi Kegiatan</button>
                @endif
                @if($hasActivityReminder && $dailyReminder['missingAgendaResultCount'] > 0)
                    <x-crm.button x-show="showActivity" type="button" variant="secondary" ::disabled="actionPending" ::aria-busy="actionPending" data-missing-result-url="{{ $dailyReminder['missingResultUrl'] }}" @click="navigate($el.dataset.missingResultUrl)">Lengkapi Hasil</x-crm.button>
                @endif
                @if($dailyReminder['attendanceNeedsAction'])
                    <x-crm.button x-show="showAttendance" type="button" variant="primary" accent="sales" ::disabled="actionPending" ::aria-busy="actionPending" data-attendance-url="{{ $dailyReminder['attendanceUrl'] }}" @click="navigate($el.dataset.attendanceUrl)">{{ $dailyReminder['attendanceAction'] }}</x-crm.button>
                @endif
                <x-crm.button type="button" variant="ghost" ::disabled="actionPending" ::aria-busy="actionPending" @click="close()">Nanti Saja</x-crm.button>
                <span class="sr-only" aria-live="polite" x-text="actionPending ? 'Tindakan sedang diproses.' : ''"></span>
            </div>
        </div>
    </div>
</div>
