@extends('layouts.crm')

@section('title', 'Buku Saku Tim - Oasis CRM')
@section('body-class', 'coordinator-workspace-page')

@section('content')
@php
    $initialSalesId = (string) old('sales_user_id', $salesUsers->first()?->id ?? '');
    $initialProjects = $projectsBySales->get($initialSalesId, collect());
    $initialProjectId = (string) old('project_id', $initialProjects->count() === 1 ? $initialProjects->first()['id'] : '');
    $baseParams = array_filter([
        'period' => $filters['period'] ?? null,
        'date_from' => $filters['date_from'] ?? null,
        'date_to' => $filters['date_to'] ?? null,
        'sales_id' => $filters['sales_id'] ?? null,
        'q' => $filters['q'] ?? null,
        'lead_chip' => $filters['lead_chip'] ?? null,
        'monitor_date' => $monitorDateValue,
        'target_month' => request('target_month'),
    ], fn ($value) => filled($value));
    $url = fn (array $changes = []) => route('sales-pocketbook.index', array_filter(array_merge($baseParams, $changes), fn ($value) => filled($value)));
    $tabUrl = fn (string $target) => $url(['tab' => $target, 'picker' => null, 'detail_sales_id' => null, 'detail_date' => null]);
    $chipUrl = fn (string $chip) => $url(['tab' => 'lead', 'lead_chip' => $chip, 'focus' => $chip === 'attention' ? 'attention' : null, 'picker' => null]);
    $todayUrl = $url(['tab' => 'today', 'monitor_date' => $todayJakarta->toDateString(), 'picker' => null]);
    $tomorrowUrl = $url(['tab' => 'today', 'monitor_date' => $todayJakarta->addDay()->toDateString(), 'picker' => null]);
    $pickableLeads = $leads->getCollection()->filter(fn ($lead) => ! is_array($lead))->pluck('id')->map(fn ($id) => (int) $id)->values();
    $salesMap = $salesUsers->mapWithKeys(fn ($sales) => [(string) $sales->id => [
        'name' => $sales->name,
        'phone' => preg_replace('/\D+/', '', (string) ($sales->phone ?? '')) ?: '',
        'project_id' => (string) ($sales->assignedProjects->firstWhere('pivot.is_primary', true)?->id ?? $sales->assignedProjects->first()?->id ?? ''),
    ]])->all();
    $todayBadge = $attention['belum_kirim']->count() + $attention['missing_result_count'];
    $leadBadge = (int) $attentionCount;
    $reminderConfirmation = session('coordinator_reminder_confirmation');
    $performanceTotals = [
        'submitted_days' => collect($performanceRows)->sum('submitted_days'),
        'workdays' => collect($performanceRows)->sum('workdays'),
        'total_minutes' => collect($performanceRows)->sum('total_minutes'),
        'new_leads' => collect($performanceRows)->sum('new_leads'),
        'dihubungi' => collect($performanceRows)->sum(fn ($row) => $row['movement']['dihubungi'] ?? 0),
        'tatap_muka' => collect($performanceRows)->sum(fn ($row) => $row['movement']['tatap_muka'] ?? 0),
        'survey' => collect($performanceRows)->sum(fn ($row) => $row['movement']['survey'] ?? 0),
        'utj' => collect($performanceRows)->sum(fn ($row) => $row['movement']['utj'] ?? 0),
        'stale' => collect($performanceRows)->sum('stale_count'),
    ];
    $periodRangeLabel = $period['from']->locale('id')->translatedFormat('l d').' – '.$period['to']->locale('id')->translatedFormat('l d M Y');
    $monthProgress = min(1, $todayJakarta->day / $todayJakarta->daysInMonth);
@endphp
<div class="spv-mon-page coordinator-page sales-pocketbook-workspace space-y-4 {{ $detailSalesId ? 'has-sales-detail' : '' }}"
     x-data="{
        menuOpen: false,
        activitySheet: false,
        leadSheet: @js(request()->boolean('create')),
        reminderSheet: false,
        reminderReason: 'plan',
        reminderIds: [],
        reminderNotes: '',
        reminderDate: @js($monitorDateValue),
        selected: [],
        transferOpen: false,
        transferTarget: '',
        transferReason: '',
        transferConfirmed: false,
        transferNotes: '',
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
        toggleAll() {
            const all = @js($pickableLeads);
            this.selected = this.selected.length === all.length ? [] : all.slice();
        },
        selectAllChecked() { return @js($pickableLeads).length > 0 && this.selected.length === @js($pickableLeads).length },
        waLink(id) {
            const sales = this.salesMap[String(id)];
            if (!sales || !sales.phone) return null;
            const phone = sales.phone.startsWith('0') ? '62' + sales.phone.slice(1) : sales.phone;
            return 'https://wa.me/' + phone;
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
     }"
     @team-remind.window="openReminder($event.detail)"
     @team-activity.window="openActivity($event.detail)">

    @if($errors->any())<x-crm.alert variant="error" title="Data belum tersimpan">{{ $errors->first() }}</x-crm.alert>@endif

    @if($reminderConfirmation)
        <aside class="coordinator-reminder-confirm" role="alert">
            <strong>Pengingat dalam 24 jam terakhir</strong>
            <span>{{ count($reminderConfirmation['sales_ids']) }} sales perlu konfirmasi untuk dikirimi ulang. {{ session('coordinator_reminder_sent', 0) }} sales lainnya sudah dikirimi.</span>
            <form method="POST" action="{{ route('coordinator-agenda-reminders.store') }}">@csrf
                @foreach($reminderConfirmation['sales_ids'] as $salesId)<input type="hidden" name="sales_ids[]" value="{{ $salesId }}">@endforeach
                <input type="hidden" name="reason" value="{{ $reminderConfirmation['reason'] ?? 'result' }}">
                <input type="hidden" name="date" value="{{ $reminderConfirmation['date'] ?? $monitorDateValue }}">
                @if(filled($reminderConfirmation['notes'] ?? null))<input type="hidden" name="notes" value="{{ $reminderConfirmation['notes'] }}">@endif
                <input type="hidden" name="confirm_recent" value="1">
                <button type="submit">Konfirmasi kirim ulang</button>
            </form>
        </aside>
    @endif

    <x-crm.page-header variant="canonical" class="coordinator-header" eyebrow="Koordinator · {{ $salesUsers->count() }} sales · {{ auth()->user()->branch?->name ?? 'Cabang belum ditentukan' }}" title="Buku Saku Tim">
        <x-slot:actions>
            @if($canCreate)
                <x-crm.button variant="primary" accent="sales" :href="$url(['tab' => 'lead', 'lead_chip' => 'all', 'create' => 1, 'picker' => null])">+ Lead untuk tim</x-crm.button>
            @endif
            @if($canManageAgenda)
                <button type="button" class="coordinator-action-button" @click="openActivity({})">+ Kegiatan untuk sales</button>
            @endif
            <div class="coordinator-more" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                <button type="button" class="coordinator-action-button" @click="open = ! open" :aria-expanded="open" aria-haspopup="menu">Lainnya ▾</button>
                <div class="coordinator-more-panel" x-show="open" x-cloak role="menu">
                    @if($canExport)<a href="{{ route('coordinator-leads.export', array_filter(['period' => $filters['period'] ?? null, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null, 'sales_id' => $filters['sales_id'] ?? null])) }}" role="menuitem">Unduh lead</a>@endif
                    @if($canSync)
                        <form method="POST" action="{{ route('coordinator-leads.sync') }}">@csrf<button type="submit" role="menuitem">Sinkron Sheet</button></form>
                    @endif
                </div>
            </div>
        </x-slot:actions>
    </x-crm.page-header>

    <div class="spv-tabs-row">
        <nav class="spv-main-tabs coordinator-tabs crm-horizontal-tabs" data-horizontal-tabs aria-label="Tab Buku Saku Tim">
            <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini @if($todayBadge > 0)<span class="coordinator-tab-count">{{ $todayBadge }}</span>@endif</a>
            <a href="{{ $tabUrl('lead') }}" class="{{ $tab === 'lead' ? 'is-active' : '' }}">Lead tim @if($leadBadge > 0)<span class="coordinator-tab-count">{{ $leadBadge }}</span>@endif</a>
            <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Laporan</a>
        </nav>
        <p class="spv-tabs-sentence">{{ $tab === 'today' ? 'Rencana dan kegiatan tim pada tanggal ini.' : ($tab === 'lead' ? 'Lead tim, termasuk yang belum punya pemilik.' : 'Kinerja rencana dan lead tim pada periode ini.') }}</p>
    </div>

    @if($tab === 'today')
        <div class="spv-date-bar">
            <div class="spv-date-nav">
                @include('crm.sales-pocketbook.partials.team-date-picker', [
                    'calendar' => $calendar,
                    'selectedDate' => $monitorDate,
                    'open' => $calendarOpen,
                    'dateParam' => 'monitor_date',
                    'query' => $url,
                ])
                <a class="spv-date-today {{ $monitorDate->isSameDay($todayJakarta) ? 'is-today' : '' }}" href="{{ $todayUrl }}">Hari ini</a>
                <a class="spv-date-today" href="{{ $tomorrowUrl }}">Besok</a>
            </div>
            <p class="spv-date-meta">Diperbarui {{ $teamMonitoring['now']->format('H.i') }} · Target hari ini {{ $teamMonitoring['target_label'] }}@if(filled($teamMonitoring['groups_all'][0]['rows'][0]['break_start'] ?? null)) · Istirahat {{ str_replace(':', '.', substr($teamMonitoring['groups_all'][0]['rows'][0]['break_start'], 0, 5)) }}–{{ str_replace(':', '.', substr($teamMonitoring['groups_all'][0]['rows'][0]['break_end'], 0, 5)) }}@endif</p>
        </div>

        @include('crm.sales-pocketbook.partials.team-day-numbers', ['dayBoard' => $teamMonitoring])

        <section class="coordinator-attention" aria-labelledby="coordinator-attention-title">
            <h2 id="coordinator-attention-title">Perlu tindakan</h2>
            @if($attention['all_clear'])
                <p class="coordinator-attention-clear">Semua beres hari ini.</p>
            @else
                <div class="coordinator-attention-grid">
                    @if($attention['belum_kirim']->isNotEmpty())
                        <article class="coordinator-attention-card is-plan">
                            <strong>{{ $attention['belum_kirim']->count() }}</strong>
                            <span>Sales belum mengirim rencana.</span>
                            <small>{{ $attention['belum_kirim']->take(3)->pluck('name')->implode(', ') }}{{ $attention['belum_kirim']->count() > 3 ? ' +'.($attention['belum_kirim']->count() - 3).' lainnya' : '' }}</small>
                            <button type="button" @click="openReminder({ ids: @js($attention['belum_kirim']->pluck('id')->values()), reason: 'plan' })">Ingatkan {{ $attention['belum_kirim']->count() }} sales</button>
                        </article>
                    @endif
                    @if($attention['missing_result_count'] > 0)
                        <article class="coordinator-attention-card is-result">
                            <strong>{{ $attention['missing_result_count'] }}</strong>
                            <span>Sales dengan kegiatan tanpa hasil.</span>
                            @php
                                $lastResultReminder = collect($lastReminded)->filter(fn ($time, $key) => str_ends_with((string) $key, '|coordinator_agenda_reminder'))->last();
                            @endphp
                            <small>{{ $lastResultReminder ? 'Terakhir diingatkan '.$lastResultReminder : 'Belum diingatkan hari ini' }}</small>
                            <button type="button" @click="openReminder({ ids: @js($attention['missing_result_ids']), reason: 'result' })">Ingatkan</button>
                        </article>
                    @endif
                    @if($attention['unowned_count'] > 0)
                        <article class="coordinator-attention-card is-unowned">
                            <strong>{{ $attention['unowned_count'] }}</strong>
                            <span>Lead tanpa pemilik.</span>
                            <small>Perlu dibagikan ke Sales.</small>
                            <a href="{{ $chipUrl('unowned') }}">Bagikan lead</a>
                        </article>
                    @endif
                    @if($attention['stale_count'] > 0)
                        <article class="coordinator-attention-card is-stale">
                            <strong>{{ $attention['stale_count'] }}</strong>
                            <span>Lead Tatap muka/Survey tanpa kabar.</span>
                            <small>Sudah ≥ {{ $staleDays }} hari tidak ada kabar.</small>
                            <a href="{{ $chipUrl('attention') }}">Lihat lead</a>
                        </article>
                    @endif
                </div>
            @endif
        </section>

        <div class="spv-day-main">
            @include('crm.sales-pocketbook.partials.team-day-board', [
                'dayBoard' => $teamMonitoring,
                'detailSalesId' => $detailSalesId,
                'mode' => 'coordinator',
                'rowUrl' => fn (array $row) => $url(['tab' => 'today', 'monitor_date' => $monitorDateValue, 'detail_sales_id' => $row['id'], 'detail_date' => $monitorDateValue]),
            ])
        </div>
    @elseif($tab === 'lead')
        <nav class="coordinator-lead-chips" aria-label="Saringan lead tim">
            <a href="{{ $chipUrl('all') }}" class="{{ $leadChip === 'all' ? 'is-active' : '' }}">Semua lead ({{ $allLeadCount }})</a>
            <a href="{{ $chipUrl('attention') }}" class="{{ $leadChip === 'attention' ? 'is-active' : '' }}">Perlu tindakan ({{ $attentionCount }})</a>
            <a href="{{ $chipUrl('unowned') }}" class="{{ $leadChip === 'unowned' ? 'is-active' : '' }}">Tanpa pemilik ({{ $unownedCount }})</a>
        </nav>

        <form method="GET" class="coordinator-lead-search" action="{{ route('sales-pocketbook.index') }}">
            <input type="hidden" name="tab" value="lead">
            <input type="hidden" name="lead_chip" value="{{ $leadChip }}">
            @if(filled($filters['period'] ?? null))<input type="hidden" name="period" value="{{ $filters['period'] }}">@endif
            @if(filled($filters['date_from'] ?? null))<input type="hidden" name="date_from" value="{{ $filters['date_from'] }}">@endif
            @if(filled($filters['date_to'] ?? null))<input type="hidden" name="date_to" value="{{ $filters['date_to'] }}">@endif
            <label><span class="sr-only">Cari nama atau nomor HP</span><input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="Cari nama / HP"></label>
            <label><span class="sr-only">Sales</span><select name="sales_id" onchange="this.form.submit()"><option value="">Semua sales</option>@foreach($salesUsers as $sales)<option value="{{ $sales->id }}" @selected((int) ($filters['sales_id'] ?? 0) === (int) $sales->id)>{{ $sales->name }}</option>@endforeach</select></label>
            <button type="submit">Cari</button>
        </form>

        @if($leadChip === 'unowned')
            <section class="coordinator-unowned" aria-labelledby="coordinator-unowned-title">
                <h2 id="coordinator-unowned-title">Lead tanpa pemilik aktif</h2>
                @forelse($unownedQueue as $queue)
                    <article class="coordinator-unowned-item">
                        <strong>{{ $queue->lead?->customer_name }}</strong>
                        <span>{{ $queue->lead?->project?->project_name ?: '-' }} @if($queue->queue_coordinator_user_id) · Ditangani Koordinator {{ $queue->coordinator?->name }} @endif</span>
                        @if(! $queue->queue_coordinator_user_id)
                            <form method="POST" action="{{ route('coordinator-leads.transfers.store') }}">@csrf
                                <input type="hidden" name="queue_id" value="{{ $queue->id }}">
                                <input type="hidden" name="lead_ids[]" value="{{ $queue->sales_lead_id }}">
                                <select name="target_user_id" required><option value="">Sales tujuan</option>@foreach($queueTransferTargets->where('branch_id', $queue->lead?->branch_id) as $target)<option value="{{ $target->id }}">{{ $target->name }}</option>@endforeach</select>
                                <select name="reason" required><option value="">Alasan</option>@foreach($transferReasons as $transferReason)<option value="{{ $transferReason }}">{{ $transferReason }}</option>@endforeach</select>
                                <input name="notes" placeholder="Catatan">
                                <button type="submit">Alihkan</button>
                            </form>
                        @endif
                    </article>
                @empty
                    <x-crm.empty-state title="Tidak ada lead tanpa pemilik." />
                @endforelse
            </section>
        @endif

        @if($canCreate && $salesUsers->isNotEmpty())
            <div class="coordinator-sheet-backdrop" x-show="leadSheet" x-cloak @click.self="leadSheet = false" @keydown.escape.window="leadSheet = false">
                <div class="coordinator-sheet coordinator-lead-sheet" role="dialog" aria-modal="true" aria-labelledby="coordinator-lead-sheet-title">
                    <div class="coordinator-sheet-head"><h2 id="coordinator-lead-sheet-title">Input Lead Tim</h2><button type="button" @click="leadSheet = false">Tutup</button></div>
                <form method="POST" action="{{ route('sales-leads.store') }}" class="coordinator-lead-wizard" x-data="{ leadStep: 1, sales: @js($initialSalesId), project: @js($initialProjectId), branch: @js((string) old('branch_id', $initialProjects->count() === 1 ? $initialProjects->first()['branch_id'] : '')), leadDate: @js($leadDate), promo: @js(old('promo_name', 'No Promo')), promos: @js($promos), promoEndpoint: @js($promoOptionsEndpoint), stageV3EnabledBranches: @js($stageV3EnabledBranches), projectsBySales: @js($projectsBySales), get projects() { return this.projectsBySales[this.sales] || [] }, salesChanged() { this.project = this.projects.length === 1 ? this.projects[0].id : ''; this.projectChanged() }, projectChanged() { this.branch = this.projects.find(item => item.id === this.project)?.branch_id || ''; this.loadPromos() }, async loadPromos() { if (!this.project || !this.leadDate) { this.promos = ['No Promo']; this.promo = 'No Promo'; return } const url = new URL(this.promoEndpoint.replace('PROJECT_ID', this.project), window.location.origin); url.searchParams.set('date', this.leadDate); const response = await fetch(url, { headers: { Accept: 'application/json' } }); if (!response.ok) { this.promos = ['No Promo']; this.promo = 'No Promo'; return } this.promos = (await response.json()).options; if (!this.promos.includes(this.promo)) this.promo = 'No Promo' } }" novalidate>
                    @csrf
                    <input type="hidden" name="operation_uuid" value="{{ old('operation_uuid', (string) Illuminate\Support\Str::uuid()) }}">
                    <div class="coordinator-wizard-progress" aria-live="polite"><strong x-text="`Langkah ${leadStep} dari 3`"></strong><span x-show="leadStep === 1">Sales & proyek</span><span x-show="leadStep === 2">Data konsumen</span><span x-show="leadStep === 3">Sumber & status</span></div>
                    <fieldset class="coordinator-wizard-step" x-ref="stepOne" x-show="leadStep === 1"><legend>1. Sales & proyek</legend><input type="hidden" name="branch_id" x-model="branch"><x-crm.field label="Sales PIC" for="coordinator-lead-sales" required><select id="coordinator-lead-sales" class="sales-input" name="sales_user_id" x-model="sales" @change="salesChanged()" required><option value="">Pilih Sales</option>@foreach($salesUsers as $sales)<option value="{{ $sales->id }}">{{ $sales->name }}</option>@endforeach</select></x-crm.field><x-crm.field label="Proyek" for="coordinator-lead-project" required><select id="coordinator-lead-project" class="sales-input" name="project_id" x-model="project" @change="projectChanged()" required><option value="">Pilih proyek</option><template x-for="item in projects" :key="item.id"><option :value="item.id" x-text="item.name"></option></template></select><p x-show="projects.length === 0" class="mt-1 text-xs text-red-700">Sales belum memiliki proyek aktif. Lead tidak dapat disimpan.</p></x-crm.field><div class="crm-field"><span class="crm-field-label">Cabang</span><div class="crm-field-control border border-gray-400 bg-gray-100 px-3 py-2 text-sm" x-text="projects.find(item => item.id === project)?.branch_name || 'Dipilih otomatis dari proyek'"></div></div><button type="button" @click="if ($refs.stepOne.reportValidity()) leadStep = 2" :disabled="!sales || !project" class="is-primary">Lanjut ke data konsumen</button></fieldset>
                    <fieldset class="coordinator-wizard-step" x-ref="stepTwo" x-show="leadStep === 2" x-cloak><legend>2. Data konsumen</legend><x-crm.field label="Tanggal Lead" for="coordinator-lead-date" required><x-crm.date-field id="coordinator-lead-date" name="lead_date" :value="$leadDate" x-model="leadDate" @change="loadPromos()" required /></x-crm.field><x-crm.field label="Nama Calon Konsumen" for="coordinator-lead-name" required><input id="coordinator-lead-name" class="sales-input" name="customer_name" value="{{ old('customer_name') }}" placeholder="Masukkan nama calon konsumen" required></x-crm.field><x-crm.field label="No. WhatsApp / Telepon" for="coordinator-lead-phone" required><input id="coordinator-lead-phone" class="sales-input" name="phone" value="{{ old('phone') }}" placeholder="Contoh: 081234567890" required></x-crm.field><div class="coordinator-wizard-actions"><button type="button" @click="leadStep = 1" class="is-secondary">Kembali</button><button type="button" @click="if ($refs.stepTwo.reportValidity()) leadStep = 3" class="is-primary">Lanjut ke sumber &amp; status</button></div></fieldset>
                    <fieldset class="coordinator-wizard-step" x-show="leadStep === 3" x-cloak><legend>3. Sumber & status</legend>@foreach([['Sumber Lead','source',$sources,'Pilih sumber lead'],['Kanal Masuk','platform',$channels,'Pilih kanal masuk'],['Aktivitas Lead','campaign_name',$activities,'Pilih aktivitas lead']] as [$label,$name,$options,$placeholder])<x-crm.field :label="$label" :for="'coordinator-lead-'.$name" required><select id="coordinator-lead-{{ $name }}" class="sales-input" name="{{ $name }}" required><option value="">{{ $placeholder }}</option>@foreach($options as $option)<option value="{{ $option }}" @selected(old($name) === $option)>{{ $option }}</option>@endforeach</select></x-crm.field>@endforeach<x-crm.field label="Nama Promo" for="coordinator-lead-promo" hint="Pilih promo sesuai proyek dan tanggal lead."><select id="coordinator-lead-promo" class="sales-input" name="promo_name" x-model="promo"><template x-for="option in promos" :key="option"><option :value="option" x-text="option"></option></template></select></x-crm.field><template x-if="!stageV3EnabledBranches.includes(Number(branch))"><x-crm.field label="Status Lead" for="coordinator-lead-status" required><select id="coordinator-lead-status" class="sales-input" name="current_status" required><option value="">Pilih status lead</option>@foreach($statuses as $status)<option value="{{ $status->value }}" @selected(old('current_status', 'no_response') === $status->value)>{{ $status->label() }}</option>@endforeach</select></x-crm.field></template><template x-if="stageV3EnabledBranches.includes(Number(branch))"><input type="hidden" name="lead_stage" value="{{ old('lead_stage', 'lead_baru') }}"></template><x-crm.field label="Catatan" for="coordinator-lead-notes"><textarea id="coordinator-lead-notes" class="sales-input" name="notes" rows="2" placeholder="Tambahkan catatan lead">{{ old('notes') }}</textarea></x-crm.field><div class="coordinator-wizard-actions"><button type="button" @click="leadStep = 2" class="is-secondary">Kembali</button><x-crm.button type="submit" variant="primary" accent="sales" x-bind:disabled="!branch || !project">Simpan Lead</x-crm.button></div></fieldset>
                </form>
                </div>
            </div>
        @endif

        <x-crm.section id="coordinator-team-leads" title="Lead Tim" description="Lead yang dicatat untuk Sales aktif dalam tim Anda." class="sales-pocketbook-screen-section">
            @if($leadChip !== 'unowned')
                <div class="coordinator-lead-cards">
                    @forelse($leads as $lead)
                        @if(is_array($lead))
                            <article class="coordinator-lead-card"><div><strong>{{ $lead['name'] }}</strong><span>{{ $lead['stage'] ?: '-' }}</span></div><p>{{ $lead['sales_name'] ?: 'Tanpa pemilik' }} · {{ $lead['lead_date'] ? \Illuminate\Support\Carbon::parse($lead['lead_date'])->format('d/m/Y') : '-' }}</p><small>Ringkasan turunan</small></article>
                        @else
                            <a class="coordinator-lead-card" href="{{ route('sales-leads.show', $lead) }}">
                                <div><strong>{{ $lead->customer_name }}</strong><span>{{ \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id) ? $lead->stageV3Label() : $lead->current_status->label() }}</span></div>
                                <p>{{ $lead->project?->project_name ?: '-' }} · {{ $lead->sales?->name ?: 'Tanpa pemilik' }}</p>
                                <small>Masuk {{ $lead->lead_date->format('d/m/Y') }}</small>
                            </a>
                        @endif
                    @empty
                        <x-crm.empty-state title="Belum ada lead tim" description="Lead anggota aktif tim Anda akan muncul di sini." />
                    @endforelse
                </div>

                <div class="crm-table-scroll coordinator-lead-table">
                    <table class="crm-data-table">
                        <thead><tr><th><input type="checkbox" :checked="selectAllChecked()" @change="toggleAll()" aria-label="Pilih semua lead"></th><th>Konsumen</th><th>Proyek</th><th>Sales</th><th>Tahap</th><th>Kabar terakhir</th><th>Tanggal</th><th></th></tr></thead>
                        <tbody>
                            @forelse($leads as $lead)
                                @if(is_array($lead))
                                    <tr><td>-</td><td>{{ $lead['name'] }}</td><td>{{ $lead['project_name'] ?: '-' }}</td><td>{{ $lead['sales_name'] ?: 'Tanpa pemilik' }}</td><td>{{ $lead['stage'] ?: '-' }}</td><td>-</td><td>{{ $lead['lead_date'] ? \Illuminate\Support\Carbon::parse($lead['lead_date'])->format('d/m/Y') : '-' }}</td><td>-</td></tr>
                                @else
                                    @php
                                        $stage = $lead->resolveStageV3();
                                        $lastActivity = $lead->lastActivityAt();
                                        $isStale = $lead->needs_attention && in_array($stage, ['tatap_muka', 'survey'], true);
                                    @endphp
                                    <tr>
                                        <td>@if($canTransferTeam)<input type="checkbox" value="{{ $lead->id }}" x-model="selected" aria-label="Pilih {{ $lead->customer_name }}">@else-@endif</td>
                                        <td><a href="{{ route('sales-leads.show', $lead) }}" class="font-bold underline">{{ $lead->customer_name }}</a></td>
                                        <td>{{ $lead->project?->project_name ?: '-' }}</td>
                                        <td class="{{ $lead->sales?->name ? '' : 'font-bold text-red-700' }}">{{ $lead->sales?->name ?: 'Tanpa pemilik' }}</td>
                                        <td><span class="spv-lead-stage-badge is-{{ $stage }}">{{ \App\Models\SalesLead::STAGE_V3_LABELS[$stage] ?? $lead->current_status->label() }}</span></td>
                                        <td class="{{ $isStale ? 'font-bold text-red-700' : '' }}">{{ $isStale ? 'Tanpa kabar ≥ '.$staleDays.' hari' : ($lastActivity?->diffForHumans() ?? 'Belum dihubungi') }}</td>
                                        <td>{{ $lead->lead_date->format('d/m/Y') }}</td>
                                        <td><a href="{{ route('sales-leads.show', $lead) }}">Buka ›</a></td>
                                    </tr>
                                @endif
                            @empty
                                <tr><td colspan="8"><x-crm.empty-state title="Belum ada lead tim" description="Lead anggota aktif tim Anda akan muncul di sini." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-crm.pagination :collection="$leads" :show-per-page="false" />
            @endif
        </x-crm.section>
    @else
        <div class="spv-period-bar">
            <nav class="spv-period-segments" aria-label="Periode laporan">
                @foreach(['today' => 'Hari ini', 'week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'month' => 'Bulan ini'] as $value => $label)
                    <a href="{{ $url(['tab' => 'report', 'period' => $value, 'date_from' => null, 'date_to' => null, 'picker' => null]) }}" class="{{ ($filters['period'] ?? 'week') === $value ? 'is-active' : '' }}">{{ $label }}</a>
                @endforeach
                <a href="{{ $url(['tab' => 'report', 'period' => 'custom', 'picker' => 1]) }}" class="{{ ($filters['period'] ?? '') === 'custom' ? 'is-active' : '' }}">Rentang</a>
            </nav>
            <strong class="spv-period-label">{{ $periodRangeLabel }}</strong>
            <p class="spv-period-workdays">Hari kerja dalam periode: {{ $performanceWorkdays }}</p>
        </div>
        @if(($filters['period'] ?? '') === 'custom')
            <form method="GET" class="spv-range-form" action="{{ route('sales-pocketbook.index') }}">
                <input type="hidden" name="tab" value="report">
                <input type="hidden" name="period" value="custom">
                <x-crm.field label="Dari" for="coordinator-perf-from"><x-crm.date-field id="coordinator-perf-from" name="date_from" :value="$filters['date_from'] ?? ''" /></x-crm.field>
                <x-crm.field label="Sampai" for="coordinator-perf-to"><x-crm.date-field id="coordinator-perf-to" name="date_to" :value="$filters['date_to'] ?? ''" /></x-crm.field>
                <button type="submit" class="spv-range-submit">Tampilkan</button>
            </form>
        @endif

        @include('crm.sales-pocketbook.partials.team-performance-table', [
            'perfRows' => $performanceRows,
            'perfTotals' => $performanceTotals,
            'detailSalesId' => $detailSalesId,
            'query' => fn (array $changes = []) => $url(['tab' => 'report'] + $changes),
            'rowLink' => fn (array $row) => $url(['tab' => 'today', 'detail_sales_id' => $row['id'], 'monitor_date' => $monitorDateValue, 'detail_date' => $monitorDateValue]),
            'cellLink' => fn (array $row, string $stage) => null,
        ])

        <x-crm.section id="coordinator-target" title="Target lead {{ $targetMonth->locale('id')->translatedFormat('F Y') }}" description="Laju hari berjalan {{ round($monthProgress * 100) }}% dari bulan." class="sales-pocketbook-screen-section">
            <div class="coordinator-target-grid">
                @forelse($targetSummaries as $salesId => $summary)
                    @php
                        $targetSales = $salesUsers->firstWhere('id', $salesId);
                        $pace = $summary['target'] !== null ? (int) round($summary['target'] * $monthProgress) : null;
                        $onPace = $summary['target'] !== null && $summary['actual'] >= $pace;
                        $percent = $summary['target'] ? min(100, round($summary['actual'] / max(1, $summary['target']) * 100)) : 0;
                    @endphp
                    <article class="coordinator-target-card {{ $onPace ? 'is-on-pace' : 'is-behind' }}">
                        <div><strong>{{ $targetSales?->name }}</strong><span>{{ $summary['target'] === null ? 'Belum ditetapkan' : $summary['achievement'].'%' }}</span></div>
                        <p><strong>{{ $summary['actual'] }}</strong> / {{ $summary['target'] ?? '—' }} lead</p>
                        <span class="coordinator-target-track"><span style="width: {{ $percent }}%"></span></span>
                        <small>{{ $summary['target'] === null ? 'Target belum ditetapkan.' : 'Laju hari berjalan: '.$pace.' lead.' }}</small>
                    </article>
                @empty
                    <x-crm.empty-state title="Belum ada Sales pada cakupan ini." />
                @endforelse
            </div>
        </x-crm.section>
    @endif

    <div id="spv-detail-root">@if($salesDetail)@include('crm.sales-pocketbook.partials.coordinator-sales-panel', ['salesDetail' => $salesDetail])@endif</div>

    @if($canTransferTeam)
        <div class="coordinator-bulk-bar" x-show="selected.length > 0" x-cloak>
            <span><strong x-text="selected.length"></strong> dipilih</span>
            <button type="button" @click="transferOpen = true">Alihkan ke…</button>
        </div>
        <div class="coordinator-sheet-backdrop" x-show="transferOpen" x-cloak @click.self="transferOpen = false" @keydown.escape.window="transferOpen = false">
            <form method="POST" action="{{ route('coordinator-leads.transfers.store') }}" class="coordinator-sheet" @submit="if (!selected.length || !transferTarget || !transferReason || !transferConfirmed) { $event.preventDefault(); }">
                @csrf
                <template x-for="id in selected" :key="id"><input type="hidden" name="lead_ids[]" :value="id"></template>
                <h2>Alihkan <span x-text="selected.length"></span> lead</h2>
                <x-crm.field label="Sales tujuan" for="transfer-target"><select id="transfer-target" name="target_user_id" x-model="transferTarget" required class="sales-input"><option value="">Pilih Sales</option>@foreach($transferTargets as $target)<option value="{{ $target->id }}">{{ $target->name }}</option>@endforeach</select></x-crm.field>
                <x-crm.field label="Alasan" for="transfer-reason"><select id="transfer-reason" name="reason" x-model="transferReason" required class="sales-input"><option value="">Pilih alasan</option>@foreach($transferReasons as $transferReason)<option value="{{ $transferReason }}">{{ $transferReason }}</option>@endforeach</select></x-crm.field>
                <x-crm.field label="Catatan" for="transfer-notes"><input id="transfer-notes" name="notes" x-model="transferNotes" class="sales-input"></x-crm.field>
                <label class="coordinator-check"><input type="checkbox" x-model="transferConfirmed"> Konfirmasi alih lead</label>
                <div class="coordinator-sheet-actions">
                    <button type="button" @click="transferOpen = false">Batal</button>
                    <button type="submit" class="is-primary" x-bind:disabled="!selected.length || !transferTarget || !transferReason || !transferConfirmed">Alihkan ke <span x-text="transferTarget ? (salesMap[String(transferTarget)]?.name || 'Sales') : 'Sales'"></span></button>
                </div>
            </form>
        </div>
    @endif

    @if($canManageAgenda)
        <div class="coordinator-sheet-backdrop" x-show="activitySheet" x-cloak @click.self="activitySheet = false" @keydown.escape.window="activitySheet = false">
            <form method="POST" action="{{ route('sales-agendas.store') }}" class="coordinator-sheet coordinator-activity-sheet">
                @csrf
                <input type="hidden" name="operation_uuid" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <h2>Kegiatan untuk sales</h2>
                <p class="coordinator-sheet-note">Dari koordinator. Sales tetap mengisi hasil dan bukti.</p>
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

    <nav class="coordinator-bottom-nav" aria-label="Navigasi Buku Saku Tim">
        <a href="{{ $tabUrl('today') }}" class="{{ $tab === 'today' ? 'is-active' : '' }}">Hari ini</a>
        <a href="{{ $tabUrl('lead') }}" class="{{ $tab === 'lead' ? 'is-active' : '' }}">Lead tim</a>
        <a href="{{ $tabUrl('report') }}" class="{{ $tab === 'report' ? 'is-active' : '' }}">Laporan</a>
    </nav>
</div>
@endsection
