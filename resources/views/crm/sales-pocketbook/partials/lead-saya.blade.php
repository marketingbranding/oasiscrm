<section id="lead-saya" class="sales-pocketbook-screen-section sales-lead-workspace" aria-labelledby="lead-saya-title">
    <header class="sales-lead-heading">
        <span>Ruang kerja lead</span>
        <h2 id="lead-saya-title">Lead Saya</h2>
        <p>Pantau lead yang perlu ditindaklanjuti dan yang sudah selesai.</p>
    </header>
    @if($submissionAttention['requires_submission'])
        <x-crm.alert variant="warning" title="Rencana hari ini belum dikirim ke koordinator."><a href="{{ route('sales-agendas.index', ['tab' => 'agenda']) }}">Buka Rencana Harian</a></x-crm.alert>
    @endif
    @php
        $leadQuery = fn (array $extra = []) => route('sales-agendas.index', array_filter(array_merge([
            'tab' => 'leads',
            'lead_status' => $leadStatus,
            'q' => request('q'),
            'lead_period' => $leadPeriod === 'all' ? null : $leadPeriod,
            'lead_date_from' => $leadPeriod === 'custom' ? $leadDateFrom : null,
            'lead_date_to' => $leadPeriod === 'custom' ? $leadDateTo : null,
            'lead_stage' => $leadStageFilter ?? null,
            'needs_attention' => ($needsAttentionFilter ?? false) ? 1 : null,
        ], $extra), fn ($value) => filled($value)));
        $activeLeadCount = $leadStatus === 'completed' ? $completedLeadCount : $openLeadCount;
        $leadDateFilterErrorMessages = collect(session('lead_filter_errors', []))
            ->flatten()
            ->merge(array_merge(
                $errors->get('lead_date_from'),
                $errors->get('lead_date_to'),
            ))
            ->unique()
            ->values();
        $leadPeriodLabel = $leadPeriodLabel === 'Semua' ? 'Semua lead' : $leadPeriodLabel;
        $calendarPeriodLabel = $leadPeriod === 'custom'
            ? \Carbon\CarbonImmutable::parse($leadDateFrom)->format('d/m/Y').' – '.\Carbon\CarbonImmutable::parse($leadDateTo)->format('d/m/Y')
            : ($leadPeriod === 'all' ? 'Semua' : $leadPeriodLabel);
    @endphp
    <div x-data="salesLeadDateFilter(@js($leadPeriod), @js($leadDateFrom), @js($leadDateTo), @js(auth()->id()))" class="sales-lead-date-filter">
        @if($leadDateFilterErrorMessages->isNotEmpty())
            <x-crm.alert variant="error" title="Filter tanggal belum diterapkan.">
                <ul class="list-disc space-y-1 pl-5">
                    @foreach($leadDateFilterErrorMessages as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            </x-crm.alert>
        @endif

        <div class="sales-lead-attention-summary" role="status">
            <strong>{{ $needsAttentionLeadCount }} lead perlu tindak lanjut</strong>
        </div>

        <div class="sales-lead-filter-row" x-data="{ sheetOpen: false, periodChoice: @js($leadPeriod) }">
            <a href="{{ $leadQuery(['needs_attention' => ($needsAttentionFilter ?? false) ? null : 1]) }}" class="sales-lead-filter-chip {{ ($needsAttentionFilter ?? false) ? 'is-active' : '' }}" aria-pressed="{{ ($needsAttentionFilter ?? false) ? 'true' : 'false' }}">Perlu tindak lanjut ({{ $needsAttentionLeadCount }})</a>

            <form method="GET" action="{{ route('sales-agendas.index') }}" class="sales-lead-stage-filter-form">
                <input type="hidden" name="tab" value="leads">
                <input type="hidden" name="lead_status" value="{{ $leadStatus }}">
                @if(filled(request('q')))<input type="hidden" name="q" value="{{ request('q') }}">@endif
                @if($leadPeriod !== 'all')<input type="hidden" name="lead_period" value="{{ $leadPeriod }}">@endif
                @if($leadPeriod === 'custom')<input type="hidden" name="lead_date_from" value="{{ $leadDateFrom }}"><input type="hidden" name="lead_date_to" value="{{ $leadDateTo }}">@endif
                @if($needsAttentionFilter ?? false)<input type="hidden" name="needs_attention" value="1">@endif
                <label class="sr-only" for="sales-lead-stage-filter">Tahap lead</label>
                <select id="sales-lead-stage-filter" name="lead_stage" aria-label="Tahap lead" onchange="this.form.submit()">
                    <option value="">Tahap ▾</option>
                    @foreach(['lead_baru' => 'Lead Baru', 'dihubungi' => 'Dihubungi', 'tatap_muka' => 'Tatap Muka', 'survey' => 'Survey', 'utj' => 'UTJ'] as $stageValue => $stageLabel)
                        <option value="{{ $stageValue }}" @selected(($leadStageFilter ?? null) === $stageValue)>{{ $stageLabel }}</option>
                    @endforeach
                </select>
            </form>

            <button type="button" class="sales-lead-period-button" @click="sheetOpen = true" aria-haspopup="dialog" aria-controls="sales-lead-period-sheet">
                <span aria-hidden="true">📅</span> {{ $calendarPeriodLabel }}
            </button>

            <div id="sales-lead-period-sheet" class="sales-lead-period-sheet-backdrop" x-show="sheetOpen" x-cloak @click.self="sheetOpen = false" @keydown.escape.window="sheetOpen = false" role="dialog" aria-modal="true" aria-label="Pilihan periode lead">
                <form method="GET" action="{{ route('sales-agendas.index') }}" class="sales-lead-period-sheet" @submit="remember(periodChoice)">
                    <input type="hidden" name="tab" value="leads">
                    <input type="hidden" name="lead_status" value="{{ $leadStatus }}">
                    @if(filled(request('q')))<input type="hidden" name="q" value="{{ request('q') }}">@endif
                    @if($leadStageFilter ?? null)<input type="hidden" name="lead_stage" value="{{ $leadStageFilter }}">@endif
                    @if($needsAttentionFilter ?? false)<input type="hidden" name="needs_attention" value="1">@endif
                    <div class="sales-lead-period-sheet-heading">
                        <strong>Periode lead</strong>
                        <button type="button" @click="sheetOpen = false" aria-label="Tutup pilihan periode">✕</button>
                    </div>
                    <div class="sales-lead-period-options" role="radiogroup" aria-label="Periode tanggal lead">
                        @foreach(['all' => 'Semua', 'today' => 'Hari ini', 'this_week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'this_month' => 'Bulan ini'] as $period => $label)
                            <label class="sales-lead-period-option">
                                <input type="radio" name="lead_period_choice" value="{{ $period }}" x-model="periodChoice">
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    <input type="hidden" name="lead_period" x-bind:value="periodChoice === 'all' ? '' : periodChoice">
                    <fieldset class="sales-lead-period-custom">
                        <legend>Dari – Sampai</legend>
                        <label class="sales-lead-period-option">
                            <input type="radio" name="lead_period_choice" value="custom" x-model="periodChoice">
                            <span>Rentang sendiri</span>
                        </label>
                        <div class="sales-lead-period-custom-dates" x-show="periodChoice === 'custom'">
                            <label><span>Dari</span><input type="date" name="lead_date_from" value="{{ $leadDateFrom }}" x-model="dateFrom" :required="periodChoice === 'custom'"></label>
                            <label><span>Sampai</span><input type="date" name="lead_date_to" value="{{ $leadDateTo }}" x-model="dateTo" :required="periodChoice === 'custom'"></label>
                        </div>
                    </fieldset>
                    <button type="submit" class="crm-button crm-button--primary crm-button--md sales-lead-period-submit">Tampilkan lead</button>
                </form>
            </div>
        </div>

        <form method="GET" action="{{ route('sales-agendas.index') }}" class="sales-lead-search-form">
            <input type="hidden" name="tab" value="leads">
            <input type="hidden" name="lead_status" value="{{ $leadStatus }}">
            @if($leadPeriod !== 'all')<input type="hidden" name="lead_period" value="{{ $leadPeriod }}">@endif
            @if($leadPeriod === 'custom')<input type="hidden" name="lead_date_from" value="{{ $leadDateFrom }}"><input type="hidden" name="lead_date_to" value="{{ $leadDateTo }}">@endif
            @if($leadStageFilter ?? null)<input type="hidden" name="lead_stage" value="{{ $leadStageFilter }}">@endif
            @if($needsAttentionFilter ?? false)<input type="hidden" name="needs_attention" value="1">@endif
            <label><span class="sales-lead-label">Cari nama atau nomor HP</span><input name="q" value="{{ request('q') }}" type="search" maxlength="100" placeholder="Nama atau minimal 4 digit nomor"></label>
            <button class="crm-button crm-button--secondary crm-button--md" type="submit">Cari</button>
            @if(filled(request('q')))<a class="crm-button crm-button--text crm-button--md" href="{{ $leadQuery(['q' => null]) }}">Hapus pencarian</a>@endif
        </form>
    <nav class="sales-lead-status-tabs" aria-label="Status Lead Saya">
        <a href="{{ $leadQuery(['lead_status' => 'open']) }}" class="{{ $leadStatus === 'open' ? 'is-active' : '' }}">Belum selesai ({{ $openLeadCount }})</a>
        <a href="{{ $leadQuery(['lead_status' => 'completed']) }}" class="{{ $leadStatus === 'completed' ? 'is-active' : '' }}">Selesai ({{ $completedLeadCount }})</a>
    </nav>

    @if($leads->isEmpty() && filled(request('q')))
        <x-crm.empty-state title="Tidak ada lead dengan nama atau nomor itu." description="Periksa kembali kata kunci atau nomor HP.">
            <x-slot:actions><x-crm.button variant="secondary" :href="$leadQuery(['q' => null])">Hapus pencarian</x-crm.button></x-slot:actions>
        </x-crm.empty-state>
    @endif
    @if($leads->isEmpty() && blank(request('q')) && $leadPeriod !== 'all')
        <x-crm.empty-state :title="'Tidak ada lead pada '.$leadPeriodLabel" description="Tidak ada lead yang sesuai dengan filter tanggal ini.">
            <x-slot:actions><x-crm.button variant="secondary" :href="$leadQuery(['lead_period' => 'all', 'lead_date_from' => null, 'lead_date_to' => null])" @click="remember('all')">Tampilkan semua lead</x-crm.button></x-slot:actions>
        </x-crm.empty-state>
    @endif
    </div>

    @include('crm.sales-pocketbook.partials.lead-quick-input')

    <div class="crm-table-scroll hidden md:block"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Konsumen</th><th>Cabang</th><th>Proyek</th><th>Status</th><th>Aksi</th></tr></thead><tbody>@forelse($leads as $lead)@php($leadStageV3 = \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id)) @php($leadDataIncomplete = blank($lead->effective_source) || blank($lead->platform) || blank($lead->campaign_name))<tr><td>{{ $lead->lead_date->format('d/m/Y') }}</td><td>{{ $lead->customer_name }}</td><td>{{ $lead->branch?->name ?: '-' }}</td><td>{{ $lead->project?->project_name ?: '-' }}</td><td><x-crm.status-badge :variant="$lead->completed_at ? 'success' : ($lead->needs_attention ? 'warning' : 'neutral')">{{ $leadStageV3 ? $lead->stageV3Label() : ($lead->completed_at ? 'Selesai' : $lead->current_status->label()) }}</x-crm.status-badge>@if($lead->needs_attention)<span class="ml-1 text-xs font-bold text-red-700">Perlu perhatian</span>@endif @if($leadDataIncomplete)<span class="sales-lead-attention-badge">Data belum lengkap</span>@endif</td><td><x-crm.button variant="text" size="sm" :href="route('sales-leads.show', $lead)">Detail</x-crm.button>@can('update', $lead)<x-crm.button variant="text" size="sm" :href="route('sales-leads.edit', $lead)">Edit</x-crm.button>@endcan</td></tr>@empty @if($leadPeriod === 'all' && blank(request('q')))<tr><td colspan="6"><x-crm.empty-state title="Belum ada lead" description="Lead Anda akan tampil di sini." /></td></tr>@endif @endforelse</tbody></table></div>

    <div x-data="salesLeadStageSheet()">
    <div id="sales-lead-mobile-list" class="sales-lead-mobile-list md:hidden" x-data="{ cardHelpOpen: false }">
        <div class="sales-lead-mobile-list-heading">
            <h3>Daftar lead</h3>
            <button type="button" class="sales-lead-card-help-button" aria-label="Cara membaca kartu" aria-expanded="false" x-bind:aria-expanded="cardHelpOpen" @click="cardHelpOpen = !cardHelpOpen">?</button>
        </div>
        <div class="sales-lead-card-help" x-show="cardHelpOpen" x-cloak>
            Kotak hitam menunjukkan tahap yang sudah dilewati. Nama tahap di kanan atas adalah tahap lead sekarang. Teks merah berarti sudah lama tidak ada aktivitas, teks hijau berarti sudah dihubungi hari ini.
        </div>
        @forelse($leads as $lead)
            @php($leadStageV3 = \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id))
            @php($leadDataIncomplete = blank($lead->effective_source) || blank($lead->platform) || blank($lead->campaign_name))
            @php($leadPhone = preg_replace('/\D+/', '', (string) $lead->phone) ?: '')
            @php($leadWaPhone = str_starts_with($leadPhone, '0') ? '62'.substr($leadPhone, 1) : $leadPhone)
            @php($leadStageKey = $leadStageV3 ? $lead->resolveStageV3() : \App\Models\SalesLead::stageV3FromLegacy($lead->current_status))
            @php($leadStageIndex = array_search($leadStageKey, ['lead_baru', 'dihubungi', 'tatap_muka', 'survey', 'utj'], true))
            @php($leadLastActivity = $lead->lastActivityAt())
            @php($leadTodayJakarta = \Carbon\CarbonImmutable::today(config('app.timezone')))
            @php($leadContactedToday = ! $lead->completed_at && $leadLastActivity !== null && $leadLastActivity->toDateString() === $leadTodayJakarta->toDateString())
            @php($leadIdleDays = $leadLastActivity !== null ? max(0, (int) $leadLastActivity->toDateString() === $leadTodayJakarta->toDateString() ? 0 : \Carbon\CarbonImmutable::parse($leadLastActivity->toDateString(), config('app.timezone'))->diffInDays($leadTodayJakarta, false)) : null)
            <article class="sales-pocketbook-record sales-lead-mobile-card {{ $lead->completed_at ? 'is-completed' : '' }}" data-lead-id="{{ $lead->id }}">
                <div class="sales-lead-mobile-card-top"><h3><a href="{{ route('sales-leads.show', $lead) }}">{{ $lead->customer_name }} <span aria-hidden="true">›</span></a></h3><x-crm.status-badge :variant="$lead->completed_at ? 'success' : ($lead->needs_attention ? 'warning' : ($lead->current_status->isManual() ? 'pending' : 'neutral'))">{{ $leadStageV3 ? $lead->stageV3Label() : ($lead->completed_at ? 'Selesai' : $lead->current_status->label()) }}</x-crm.status-badge></div>
                <p class="sales-lead-mobile-card-meta">{{ $lead->project?->project_name ?: '-' }} · {{ $lead->lead_date->format('d/m/Y') }}</p>
                @if($leadStageV3 && $leadStageIndex !== false)
                    <ol class="sales-lead-stage-trail" data-stage-trail role="img" aria-label="Tahap {{ $leadStageIndex + 1 }} dari 5: {{ \App\Models\SalesLead::STAGE_V3_LABELS[$leadStageKey] }}">
                        @foreach(['lead_baru', 'dihubungi', 'tatap_muka', 'survey', 'utj'] as $trailIndex => $trailStage)
                            <li class="{{ $trailIndex <= $leadStageIndex ? 'is-filled' : '' }}" aria-hidden="true"></li>
                        @endforeach
                    </ol>
                @endif
                @if(! $lead->completed_at && $lead->needs_attention && in_array($leadStageKey, ['tatap_muka', 'survey'], true))
                    <p class="sales-lead-mobile-card-note is-attention" data-lead-card-note>Belum ada tindak lanjut {{ $leadIdleDays ?? 0 }} hari</p>
                @elseif($leadContactedToday)
                    <p class="sales-lead-mobile-card-note is-contacted" data-lead-card-note>✓ Sudah dihubungi hari ini</p>
                @endif
                @if($leadDataIncomplete)<p class="sales-lead-mobile-card-attention">Data belum lengkap</p>@endif
                <div class="sales-lead-mobile-card-actions">
                    @if($leadPhone)<a class="sales-lead-card-wa {{ $leadContactedToday ? 'is-outline' : '' }}" href="https://wa.me/{{ $leadWaPhone }}">{{ $leadContactedToday ? 'Chat lagi' : 'WhatsApp' }}</a>@endif
                    @if($leadStageV3 && ! $lead->completed_at && ! in_array($leadStageKey, ['utj', 'gugur'], true))
                        <button type="button" class="sales-lead-card-stage" @click="openSheet($event)" data-stage-lead-id="{{ $lead->id }}" data-stage-lead-name="{{ $lead->customer_name }}" data-stage-current-key="{{ $leadStageKey }}" data-stage-current-label="{{ \App\Models\SalesLead::STAGE_V3_LABELS[$leadStageKey] ?? $leadStageKey }}" data-stage-current-order="{{ $leadStageIndex === false ? 0 : $leadStageIndex }}" data-stage-token="{{ app(\App\Services\OptimisticLockService::class)->token($lead) }}" data-stage-url="{{ route('sales-leads.stage.update', $lead) }}" data-utj-url="{{ route('sales-leads.utj.store', $lead) }}" data-can-utj="{{ Auth::user()->can('markUtjDirect', $lead) ? '1' : '0' }}">Catat tahap</button>
                    @endif
                </div>
            </article>
        @empty
            @if($leadPeriod === 'all' && blank(request('q')))
                <x-crm.empty-state title="Belum ada lead" description="Lead Anda akan tampil di sini." />
            @endif
        @endforelse
    </div>

    <div class="sales-lead-stage-sheet-backdrop" x-show="open" x-cloak @click.self="close()" @keydown.escape.window="close()">
        <div class="sales-lead-stage-sheet" role="dialog" aria-modal="true" :aria-label="'Catat tahap ' + lead.name" x-ref="stageSheet">
            <div class="sales-lead-stage-sheet-heading">
                <h3>Catat tahap <span x-text="lead.name"></span></h3>
                <button type="button" x-ref="stageSheetClose" @click="close()" aria-label="Tutup lembar catat tahap">✕</button>
            </div>
            <p class="sales-lead-stage-sheet-now">Sekarang: <span x-text="lead.currentLabel"></span>. Pilih tahap yang sudah terjadi.</p>
            <div class="sales-lead-stage-sheet-error" x-show="error" x-cloak x-text="error" role="alert"></div>
            <form @submit.prevent="save()">
                <div class="sales-lead-stage-options" role="radiogroup" aria-label="Tahap lead">
                    <template x-for="option in options" :key="option.key">
                        <label class="sales-lead-stage-option" :class="{ 'is-disabled': option.disabled }">
                            <input type="radio" name="lead_stage" :value="option.key" x-model="selectedStage" :disabled="option.disabled">
                            <span><strong x-text="option.label"></strong><small x-text="option.desc"></small></span>
                        </label>
                    </template>
                </div>
                <button type="submit" class="crm-button crm-button--primary crm-button--md sales-lead-stage-submit" :disabled="saving || !selectedStage">Simpan: <span x-text="selectedLabel()"></span></button>
            </form>
            <p class="sales-lead-stage-sheet-note">Salah catat? Minta koordinator mengoreksi dari detail lead.</p>
        </div>
    </div>
    <div class="sales-lead-stage-toast" x-show="toast" x-cloak x-text="toast" role="status"></div>
    </div>
    @if($leads->total() > 0)
        <x-crm.pagination :collection="$leads" :show-per-page="false" />
    @endif
</section>
