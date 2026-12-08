<section id="lead-saya" class="sales-pocketbook-screen-section sales-lead-workspace" aria-labelledby="lead-saya-title">
    <header class="sales-lead-heading">
        <span>Ruang kerja lead</span>
        <h2 id="lead-saya-title">Lead Saya</h2>
        <p>Pantau lead yang perlu ditindaklanjuti dan yang sudah selesai.</p>
    </header>
    @if($submissionAttention['requires_submission'])
        <x-crm.alert variant="warning" title="Rencana Harian belum dikirim.">Kirim Struk Agenda Harian untuk {{ $submissionAttention['cutoff_time'] }} agar tercatat sebagai aktivitas hari ini.</x-crm.alert>
    @endif
    @php
        $leadQuery = fn (array $extra = []) => route('sales-agendas.index', array_filter(array_merge([
            'tab' => 'leads',
            'lead_status' => $leadStatus,
            'q' => request('q'),
            'lead_period' => $leadPeriod === 'all' ? null : $leadPeriod,
            'lead_date_from' => $leadPeriod === 'custom' ? $leadDateFrom : null,
            'lead_date_to' => $leadPeriod === 'custom' ? $leadDateTo : null,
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
    @endphp
    <div x-data="salesLeadDateFilter(@js($leadPeriod), @js($leadDateFrom), @js($leadDateTo), @js(auth()->id()))" class="sales-lead-date-filter">
        @if($leadDateFilterErrorMessages->isNotEmpty())
            <x-crm.alert variant="error" title="Filter tanggal belum diterapkan.">
                <ul class="list-disc space-y-1 pl-5">
                    @foreach($leadDateFilterErrorMessages as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            </x-crm.alert>
        @endif
        <div class="sales-lead-date-filter-heading">
            <strong>Filter tanggal lead</strong>
            <span>{{ $activeLeadCount }} lead tampil — {{ $leadPeriodLabel }}</span>
        </div>
        <nav class="sales-lead-date-chips" aria-label="Periode tanggal Lead Saya">
            @foreach(['all' => 'Semua', 'this_week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'this_month' => 'Bulan ini'] as $period => $label)
                <a href="{{ $leadQuery(['lead_period' => $period === 'all' ? null : $period, 'lead_date_from' => null, 'lead_date_to' => null]) }}" @click="remember('{{ $period }}')" class="{{ $leadPeriod === $period ? 'is-active' : '' }}">{{ $label }}</a>
            @endforeach
            <button type="button" @click="customOpen = true" class="{{ $leadPeriod === 'custom' ? 'is-active' : '' }}">Pilih tanggal</button>
        </nav>
        <form method="GET" action="{{ route('sales-agendas.index') }}" x-show="customOpen" x-cloak @submit="remember('custom')" class="sales-lead-date-custom">
            <input type="hidden" name="tab" value="leads">
            <input type="hidden" name="lead_status" value="{{ $leadStatus }}">
            @if(filled(request('q')))<input type="hidden" name="q" value="{{ request('q') }}">@endif
            <input type="hidden" name="lead_period" value="custom">
            <label><span>Dari</span><input type="date" name="lead_date_from" value="{{ $leadDateFrom }}" x-model="dateFrom" required></label>
            <label><span>Sampai</span><input type="date" name="lead_date_to" value="{{ $leadDateTo }}" x-model="dateTo" required></label>
            <button type="submit" class="crm-button crm-button--primary crm-button--md">Terapkan</button>
        </form>
        <form method="GET" action="{{ route('sales-agendas.index') }}" class="sales-lead-search-form">
            <input type="hidden" name="tab" value="leads">
            <input type="hidden" name="lead_status" value="{{ $leadStatus }}">
            @if($leadPeriod !== 'all')<input type="hidden" name="lead_period" value="{{ $leadPeriod }}">@endif
            @if($leadPeriod === 'custom')<input type="hidden" name="lead_date_from" value="{{ $leadDateFrom }}"><input type="hidden" name="lead_date_to" value="{{ $leadDateTo }}">@endif
            <label><span class="sales-lead-label">Cari nama atau nomor HP</span><input name="q" value="{{ request('q') }}" type="search" maxlength="100" placeholder="Nama atau minimal 4 digit nomor"></label>
            <button class="crm-button crm-button--secondary crm-button--md" type="submit">Cari</button>
            @if(filled(request('q')))<a class="crm-button crm-button--text crm-button--md" href="{{ $leadQuery(['q' => null]) }}">Hapus pencarian</a>@endif
        </form>
    </div>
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

    @if(request('tab') === 'leads' && auth()->user()->can('create', \App\Models\SalesLead::class))
        <details class="sales-lead-entry-panel" @if($errors->any() && request('tab') === 'leads') open @endif>
            <summary><span>+ Tambah lead</span><small>Input cepat lead baru</small></summary>
            <div class="sales-lead-entry-heading">
                <div class="sales-lead-entry-heading-copy">
                    <strong>Tambah lead</strong>
                    <span>Wajib diisi</span>
                </div>
                <button type="button" class="sales-lead-entry-close" aria-label="Tutup form tambah lead" @click="$el.closest('details').open = false; $el.closest('details').querySelector('summary').focus()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
                </button>
            </div>
            <form method="POST" action="{{ route('sales-leads.store') }}" class="sales-pocketbook-composer sales-lead-entry-form" data-conflict-form x-data="salesLeadSubmit()" @submit="beginSubmit($event)" :aria-busy="submitting">
                @csrf
                <input type="hidden" name="operation_uuid" value="{{ old('operation_uuid', (string) \Illuminate\Support\Str::uuid()) }}">
                <input type="hidden" name="sales_user_id" value="{{ auth()->id() }}">
                <input type="hidden" name="branch_id" value="{{ auth()->user()->branch_id }}">
                <div class="sales-lead-entry-scroll">
                    @if($errors->any())<x-crm.alert variant="error" title="Data belum tersimpan.">{{ $errors->first() }}</x-crm.alert>@endif
                    @if(session('success'))<x-crm.alert variant="success" title="Berhasil">{{ session('success') }}</x-crm.alert>@endif
                    <fieldset class="sales-lead-form-group">
                        <legend>Data lead</legend>
                        @if(auth()->user()->isSales())
                            <input type="hidden" name="project_id" value="{{ old('project_id', $defaultProjectId) }}">
                            <div class="sales-lead-form-grid">
                                <label><span class="sales-lead-label">Tanggal Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><input type="date" name="lead_date" value="{{ $leadDate }}" required></label>
                                <div class="sales-lead-server-context" aria-label="Konteks lead"><span><b>Proyek</b>{{ $projects->firstWhere('id', (int) old('project_id', $defaultProjectId))?->project_name ?? 'Proyek utama' }}</span></div>
                            </div>
                        @else
                            <div class="sales-lead-form-grid">
                                <label><span class="sales-lead-label">Tanggal Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><input type="date" name="lead_date" value="{{ $leadDate }}" required></label>
                                <label><span class="sales-lead-label">Proyek <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="project_id" required>@foreach($projects as $item)<option value="{{ $item->id }}" @selected((string) old('project_id', $defaultProjectId) === (string) $item->id)>{{ $item->project_name }}</option>@endforeach</select></label>
                            </div>
                        @endif
                    </fieldset>
                    <fieldset class="sales-lead-form-group">
                        <legend>Data konsumen</legend>
                        <div class="sales-lead-form-grid">
                            <label><span class="sales-lead-label">Nama Calon Konsumen <span class="sales-required-mark" aria-hidden="true">*</span></span><input name="customer_name" value="{{ old('customer_name') }}" autocomplete="name" required></label>
                            <label x-data="salesDuplicatePhone(@js(route('sales-leads.duplicate-phone')))" x-init="$nextTick(() => checkPhone($refs.phone.value))"><span class="sales-lead-label">No. WhatsApp / Telepon <span class="sales-required-mark" aria-hidden="true">*</span></span><input x-ref="phone" name="phone" value="{{ old('phone') }}" type="tel" autocomplete="tel" required @blur="checkPhone($event.target.value)" x-bind:aria-busy="duplicatePending"><div id="lead-saya-duplicate-status" class="sales-pocketbook-duplicate-status" aria-live="polite" aria-atomic="true"><p x-show="duplicatePending" x-cloak>Memeriksa nomor duplikat...</p><div x-show="!duplicatePending && duplicates.length" x-cloak><strong>Peringatan duplikat, lead tetap dapat disimpan.</strong><template x-for="item in duplicates" :key="item.id"><div x-text="`${item.sales} / ${item.branch} / ${item.project} / ${item.date}`"></div></template></div></div></label>
                        </div>
                    </fieldset>
                    <details class="sales-lead-form-group sales-lead-optional-fields" @if($errors->hasAny(['source', 'platform', 'campaign_name', 'current_status', 'notes']) || old('source') !== null || old('platform') !== null || old('campaign_name') !== null || old('current_status') !== null || old('notes') !== null) open @endif>
                        <summary>Sumber dan proses</summary>
                        <div class="sales-lead-form-grid">
                            @foreach(['source' => ['Sumber Lead', \App\Support\SalesLeadMasterData::SOURCES], 'platform' => ['Kanal Masuk', \App\Support\SalesLeadMasterData::CHANNELS], 'campaign_name' => ['Aktivitas Lead', \App\Support\SalesLeadMasterData::ACTIVITIES]] as $name => [$label, $options])
                                <label><span class="sales-lead-label">{{ $label }} <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="{{ $name }}" required><option value="">Pilih {{ strtolower($label) }}</option>@foreach($options as $option)<option value="{{ $option }}" @selected(old($name) === $option)>{{ $option }}</option>@endforeach</select></label>
                            @endforeach
                            @if(\App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', auth()->user()->branch_id))
                                <input type="hidden" name="lead_stage" value="{{ old('lead_stage', 'lead_baru') }}">
                            @else
                                <label><span class="sales-lead-label">Status Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="current_status" required><option value="no_response">No Respon</option><option value="discussion" @selected(old('current_status') === 'discussion')>Diskusi</option><option value="face_to_face" @selected(old('current_status') === 'face_to_face')>Tatap Muka</option><option value="site_visit" @selected(old('current_status') === 'site_visit')>Cek Lokasi</option></select></label>
                            @endif
                            <label class="sales-lead-notes-field"><span class="sales-lead-label">Catatan</span><textarea name="notes">{{ old('notes') }}</textarea></label>
                        </div>
                    </details>
                </div>
                <div class="sales-lead-form-actions"><button name="submit_action" value="save" class="crm-button crm-button--primary crm-button--md" data-accent="sales" x-bind:disabled="submitting"><span x-show="!submitting">Simpan</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><button name="submit_action" value="add_another" class="crm-button crm-button--secondary crm-button--md" x-bind:disabled="submitting"><span x-show="!submitting">Simpan &amp; Tambah Lagi</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><span class="sr-only" aria-live="polite" x-text="submitting ? 'Lead sedang disimpan.' : ''"></span></div>
            </form>
        </details>
    @endif

    <div class="crm-table-scroll hidden md:block"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Konsumen</th><th>Cabang</th><th>Proyek</th><th>Status</th><th>Aksi</th></tr></thead><tbody>@forelse($leads as $lead)@php($leadStageV3 = \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id)) @php($leadDataIncomplete = blank($lead->effective_source) || blank($lead->platform) || blank($lead->campaign_name))<tr><td>{{ $lead->lead_date->format('d/m/Y') }}</td><td>{{ $lead->customer_name }}</td><td>{{ $lead->branch?->name ?: '-' }}</td><td>{{ $lead->project?->project_name ?: '-' }}</td><td><x-crm.status-badge :variant="$lead->completed_at ? 'success' : ($lead->needs_attention ? 'warning' : 'neutral')">{{ $leadStageV3 ? $lead->stageV3Label() : ($lead->completed_at ? 'Selesai' : $lead->current_status->label()) }}</x-crm.status-badge>@if($lead->needs_attention)<span class="ml-1 text-xs font-bold text-red-700">Perlu perhatian</span>@endif @if($leadDataIncomplete)<span class="sales-lead-attention-badge">Data belum lengkap</span>@endif</td><td><x-crm.button variant="text" size="sm" :href="route('sales-leads.show', $lead)">Detail</x-crm.button>@can('update', $lead)<x-crm.button variant="text" size="sm" :href="route('sales-leads.edit', $lead)">Edit</x-crm.button>@endcan</td></tr>@empty @if($leadPeriod === 'all' && blank(request('q')))<tr><td colspan="6"><x-crm.empty-state title="Belum ada lead" description="Lead Anda akan tampil di sini." /></td></tr>@endif @endforelse</tbody></table></div>
    <div id="sales-lead-mobile-list" class="sales-lead-mobile-list md:hidden">
        @forelse($leads as $lead)
            @php($leadStageV3 = \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id))
            @php($leadDataIncomplete = blank($lead->effective_source) || blank($lead->platform) || blank($lead->campaign_name))
            <article class="sales-pocketbook-record sales-lead-mobile-card {{ $lead->completed_at ? 'is-completed' : '' }}">
                <div class="sales-lead-mobile-card-header"><div><span>Tanggal lead</span><strong>{{ $lead->lead_date->format('d/m/Y') }}</strong></div><div class="sales-lead-mobile-card-badges"><x-crm.status-badge :variant="$lead->completed_at ? 'success' : ($lead->needs_attention ? 'warning' : ($lead->current_status->isManual() ? 'pending' : 'neutral'))">{{ $leadStageV3 ? $lead->stageV3Label() : ($lead->completed_at ? 'Selesai' : $lead->current_status->label()) }}</x-crm.status-badge>@if($lead->needs_attention)<span class="sales-lead-attention-badge">Perlu perhatian</span>@endif @if($leadDataIncomplete)<span class="sales-lead-attention-badge">Data belum lengkap</span>@endif</div></div>
                <h3>{{ $lead->customer_name }}</h3>
                <dl><div><dt>Proyek</dt><dd>{{ $lead->project?->project_name ?: '-' }}</dd></div><div><dt>Cabang</dt><dd>{{ $lead->branch?->name ?: '-' }}</dd></div></dl>
                <div class="sales-lead-mobile-card-actions flex flex-wrap gap-2"><x-crm.button variant="text" size="sm" :href="route('sales-leads.show', $lead)" class="sales-lead-mobile-detail-action">Lihat detail lead</x-crm.button>@can('update', $lead)<x-crm.button variant="text" size="sm" :href="route('sales-leads.edit', $lead)">Edit lead</x-crm.button>@endcan</div>
            </article>
        @empty
            @if($leadPeriod === 'all' && blank(request('q')))
                <x-crm.empty-state title="Belum ada lead" description="Lead Anda akan tampil di sini." />
            @endif
        @endforelse
    </div>
    @if($leads->total() > 0)
        <x-crm.pagination :collection="$leads" :show-per-page="false" />
    @endif
</section>
