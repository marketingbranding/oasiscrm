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
