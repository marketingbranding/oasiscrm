@php
    $monitorDateValue = $monitorDateValue ?? now()->toDateString();
    $waSender = $waSender ?? (auth()->user() ? auth()->user()->name.' ('.app(\App\Services\FallbackCoordinatorService::class)->positionLabel(auth()->user()).')' : '');
@endphp
<div @team-remind.window="openReminder($event.detail)" @team-activity.window="openActivity($event.detail)"
     x-data="{
        reminderSheet: false,
        reminderReason: 'plan',
        reminderIds: [],
        reminderNotes: '',
        reminderDate: @js($monitorDateValue),
        activitySheet: false,
        activitySales: @js((string) ($salesUsers->first()?->id ?? '')),
        activityProject: '',
        activityDate: @js($monitorDateValue),
        activityCategory: '',
        activityStart: '',
        activityEnd: '',
        projectsBySales: @js($projectsBySales),
        salesMap: @js($salesMap),
        agendasBySales: @js($activityAgendasBySales),
        schedulesBySales: @js($scheduleBySales),
        waSender: @js($waSender),
        get activityProjects() { return this.projectsBySales[this.activitySales] || [] },
        salesChanged() {
            const projects = this.activityProjects;
            this.activityProject = projects.length === 1 ? projects[0].id : '';
        },
        openReminder(detail) {
            this.reminderIds = (detail.ids || []).map(Number).filter(Boolean);
            this.reminderReason = detail.reason || 'result';
            this.reminderNotes = '';
            this.reminderDate = @js($monitorDateValue);
            this.reminderSheet = true;
        },
        openActivity(detail) {
            if (detail && detail.salesId) { this.activitySales = String(detail.salesId); }
            this.activityDate = @js($monitorDateValue);
            this.salesChanged();
            this.activitySheet = true;
        },
        waLink(id) {
            const sales = this.salesMap[String(id)];
            if (!sales || !sales.phone) return null;
            const phone = sales.phone.startsWith('0') ? '62' + sales.phone.slice(1) : sales.phone;
            const text = this.waSender ? '?text=' + encodeURIComponent('Pengingat dari ' + this.waSender + '.') : '';
            return 'https://wa.me/' + phone + text;
        },
        workWindow() {
            const schedule = this.schedulesBySales[this.activitySales] || {};
            return {
                start: this.toMinutes(schedule.start_time || '08:00'),
                end: this.toMinutes(schedule.end_time || '17:00'),
                breakStart: schedule.break_start ? this.toMinutes(schedule.break_start) : null,
                breakEnd: schedule.break_end ? this.toMinutes(schedule.break_end) : null,
            };
        },
        toMinutes(time) { const parts = String(time || '00:00').slice(0,5).split(':'); return Number(parts[0]) * 60 + Number(parts[1]); },
        toTime(minutes) {
            if (minutes >= 24 * 60) return '23:55';
            const h = Math.floor(minutes / 60), m = minutes % 60;
            return String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0');
        },
        agendaBlocks() {
            const window = this.workWindow();
            const length = Math.max(1, window.end - window.start);
            return (this.agendasBySales[this.activitySales] || []).map((block) => {
                const start = Math.max(window.start, this.toMinutes(block.start));
                const end = Math.min(window.end, this.toMinutes(block.end));
                return { title: block.title, left: ((start - window.start) / length) * 100, width: Math.max(2, ((end - start) / length) * 100) };
            });
        },
        freeSlots() {
            const window = this.workWindow();
            const busy = (this.agendasBySales[this.activitySales] || []).map((block) => [this.toMinutes(block.start), this.toMinutes(block.end)]);
            if (window.breakStart !== null && window.breakEnd !== null) { busy.push([window.breakStart, window.breakEnd]); }
            busy.sort((a, b) => a[0] - b[0]);
            const slots = [];
            let cursor = window.start;
            busy.forEach(([start, end]) => {
                if (start - cursor >= 30) { slots.push([cursor, start]); }
                cursor = Math.max(cursor, end);
            });
            if (window.end - cursor >= 30) { slots.push([cursor, window.end]); }
            return slots.slice(0, 6);
        },
        fillSlot(start, end) {
            this.activityStart = this.toTime(start);
            this.activityEnd = this.toTime(Math.min(end, start + 60));
        },
        bump(minutes) {
            if (!this.activityStart) { this.activityStart = '08:00'; }
            this.activityEnd = this.toTime(this.toMinutes(this.activityStart) + minutes);
        },
        submitReminder(event) {
            if (!this.reminderIds.length) { event.preventDefault(); }
        }
     }">

    @if($canCreateActivity)
        <div class="coordinator-sheet-backdrop" x-show="activitySheet" x-cloak @click.self="activitySheet = false" @keydown.escape.window="activitySheet = false">
            <form method="POST" action="{{ route('sales-agendas.store') }}" class="coordinator-sheet coordinator-activity-sheet">
                @csrf
                <input type="hidden" name="operation_uuid" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <h2>Kegiatan untuk sales</h2>
                <p class="coordinator-sheet-note">Dari atasan. Sales tetap mengisi hasil dan bukti.</p>
                <div class="coordinator-sheet-grid">
                    <x-crm.field label="Untuk sales" for="activity-sales" required>
                        <select id="activity-sales" name="sales_user_id" x-model="activitySales" @change="salesChanged()" required>
                            <option value="">Pilih Sales</option>
                            @foreach($salesUsers as $sales)<option value="{{ $sales->id }}">{{ $sales->name }}</option>@endforeach
                        </select>
                    </x-crm.field>
                    <x-crm.field label="Tanggal" for="activity-date" required><x-crm.date-field id="activity-date" name="scheduled_date" :value="$monitorDateValue" x-model="activityDate" required /></x-crm.field>
                    <x-crm.field label="Proyek" for="activity-project" required>
                        <select id="activity-project" name="project_id" x-model="activityProject" required>
                            <option value="">Pilih proyek</option>
                            <template x-for="item in activityProjects" :key="item.id"><option :value="item.id" x-text="item.name"></option></template>
                        </select>
                        <p x-show="activityProjects.length === 0" class="mt-1 text-xs text-red-700">Sales belum memiliki proyek aktif.</p>
                    </x-crm.field>
                    <x-crm.field label="Kategori" for="activity-category" required>
                        <input type="hidden" name="sales_activity_category" :value="activityCategory">
                        <div class="coordinator-category-chips" role="group" aria-label="Kategori kegiatan">
                            @foreach(\App\Models\ContentItem::SALES_ACTIVITY_CATEGORIES as $category)
                                <button type="button" @click="activityCategory = @js($category)" :class="activityCategory === @js($category) ? 'is-active' : ''">{{ $category }}</button>
                            @endforeach
                        </div>
                    </x-crm.field>
                </div>
                <x-crm.field label="Judul kegiatan" for="activity-title" required><input id="activity-title" name="title" value="{{ old('title') }}" maxlength="255" required></x-crm.field>

                <div class="coordinator-activity-time">
                    <label>Mulai<input type="time" name="start_time" x-model="activityStart" step="300" required></label>
                    <label>Selesai<input type="time" name="end_time" x-model="activityEnd" step="300" required></label>
                    <div class="coordinator-activity-bumps">
                        <button type="button" @click="bump(30)">+30 mnt</button>
                        <button type="button" @click="bump(60)">+1 jam</button>
                        <button type="button" @click="bump(120)">+2 jam</button>
                        <button type="button" @click="bump(240)">+4 jam</button>
                    </div>
                </div>

                <div class="coordinator-activity-ruler" aria-label="Jadwal kegiatan sales">
                    <div class="coordinator-activity-ruler-track">
                        <template x-for="(block, index) in agendaBlocks()" :key="index">
                            <span class="coordinator-activity-block" :style="`left:${block.left}%;width:${block.width}%`" :title="block.title"></span>
                        </template>
                    </div>
                    <div class="coordinator-activity-slots">
                        <template x-for="(slot, index) in freeSlots()" :key="index">
                            <button type="button" @click="fillSlot(slot[0], slot[1])">Isi <span x-text="toTime(slot[0]).replace(':', '.')"></span>–<span x-text="toTime(slot[1]).replace(':', '.')"></span></button>
                        </template>
                    </div>
                </div>

                <x-crm.field label="Lokasi" for="activity-location"><input id="activity-location" name="location" maxlength="255" value="{{ old('location') }}"></x-crm.field>
                <div class="coordinator-sheet-actions">
                    <button type="button" @click="activitySheet = false">Batal</button>
                    <button type="submit" class="is-primary" x-bind:disabled="!activitySales || !activityProject || !activityCategory || !activityStart || !activityEnd">Tambah kegiatan</button>
                </div>
            </form>
        </div>
    @endif

    <div class="coordinator-sheet-backdrop" x-show="reminderSheet" x-cloak @click.self="reminderSheet = false" @keydown.escape.window="reminderSheet = false">
        <form method="POST" action="{{ route('coordinator-agenda-reminders.store') }}" class="coordinator-sheet coordinator-reminder-sheet" @submit="submitReminder($event)">
            @csrf
            <input type="hidden" name="reason" :value="reminderReason">
            <input type="hidden" name="date" :value="reminderDate">
            <template x-for="id in reminderIds" :key="id"><input type="hidden" name="sales_ids[]" :value="id"></template>
            <h2>Ingatkan <span x-text="reminderIds.length"></span> sales</h2>
            <p class="coordinator-sheet-note" x-text="reminderReason === 'plan' ? 'Pesan otomatis: susun Rencana Harian untuk tanggal ini.' : 'Pesan otomatis: lengkapi hasil atau bukti kegiatan minggu ini.'"></p>
            <label class="coordinator-reminder-note">Catatan (opsional, maksimal 200 karakter)<textarea name="notes" maxlength="200" rows="2" x-model="reminderNotes" placeholder="Contoh: Prioritaskan lead yang sudah tatap muka."></textarea></label>
            <ul class="coordinator-recipients">
                <template x-for="id in reminderIds" :key="id">
                    <li>
                        <span x-text="salesMap[String(id)]?.name || 'Sales'"></span>
                        <a x-show="waLink(id)" :href="waLink(id)" target="_blank" rel="noopener" class="coordinator-wa">WA</a>
                    </li>
                </template>
            </ul>
            <div class="coordinator-sheet-actions">
                <button type="button" @click="reminderSheet = false">Batal</button>
                <button type="submit" class="is-primary is-green">Kirim pengingat ke <span x-text="reminderIds.length"></span> sales</button>
            </div>
        </form>
    </div>
</div>
