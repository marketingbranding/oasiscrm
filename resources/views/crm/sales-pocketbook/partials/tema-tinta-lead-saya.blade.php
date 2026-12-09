@php
    $leadQueryUrl = fn (array $extra = []) => route('sales-agendas.index', array_filter(array_merge(request()->query(), ['tab' => 'leads'], $extra), fn ($value) => filled($value)));
    $stageLabel = static fn ($lead): string => \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id) ? $lead->stageV3Label() : ($lead->current_status?->label() ?? 'Belum ada tahap');
@endphp
<section class="tema-tinta-buku-saku tema-tinta-lead-saya" data-tinta-screen="leads" aria-labelledby="tema-tinta-lead-title">
    <header class="tema-tinta-intro"><p class="tema-tinta-kicker">Ruang kerja lead</p><h1 id="tema-tinta-lead-title">Lead Saya</h1><p>{{ $needsAttentionLeadCount }} lead perlu dihubungi dari {{ $openLeadCount + $completedLeadCount }} lead.</p></header>
    <form method="GET" action="{{ route('sales-agendas.index') }}" class="tema-tinta-lead-search" x-data="{ timer: null }" @input="clearTimeout(timer); timer = setTimeout(() => $el.submit(), 300)"><input type="hidden" name="tab" value="leads"><label for="tema-tinta-lead-q">Cari lead</label><input id="tema-tinta-lead-q" type="search" name="q" value="{{ request('q') }}" placeholder="Nama atau nomor HP" autocomplete="off"></form>
    <nav class="tema-tinta-filter-chips" aria-label="Saringan Lead Saya"><a class="{{ request('needs_attention') ? 'is-active' : '' }}" href="{{ $leadQueryUrl(['needs_attention' => 1, 'stage' => null, 'lead_period' => null]) }}">Perlu dihubungi</a><a class="{{ ! request('needs_attention') && ! request('stage') && ! request('lead_period') ? 'is-active' : '' }}" href="{{ $leadQueryUrl(['needs_attention' => null, 'stage' => null, 'lead_period' => null]) }}">Semua tahap</a><a class="{{ request('lead_period') === 'this_week' ? 'is-active' : '' }}" href="{{ $leadQueryUrl(['needs_attention' => null, 'lead_period' => 'this_week']) }}">Minggu ini</a></nav>
    <div class="tema-tinta-lead-list">
        @forelse($leads as $lead)
            @php
                $phone = preg_replace('/\D+/', '', (string) $lead->phone) ?: '';
                $waPhone = str_starts_with($phone, '0') ? '62'.substr($phone, 1) : $phone;
                $latestStageChange = $lead->stageHistories->sortByDesc('changed_at')->first();
                $days = max(0, (int) ($latestStageChange?->changed_at ?? $lead->lead_date)?->diffInDays(today()));
            @endphp
            <article class="tema-tinta-lead-card"><div><h2>{{ $lead->customer_name }}</h2><span class="tema-tinta-status is-planned">{{ $stageLabel($lead) }}</span><p>{{ $lead->project?->project_name ?: 'Proyek belum tersedia' }} · {{ $lead->platform ?: $lead->source ?: 'Kanal belum diisi' }}</p><small>{{ $lead->needs_attention ? ($latestStageChange ? $days.' hari di '.$stageLabel($lead) : 'Masuk '.$days.' hari lalu') : 'Terakhir diperbarui '.$lead->lead_date?->format('d/m/Y') }}</small></div><div class="tema-tinta-lead-actions">@if($phone)<a class="tema-tinta-button tema-tinta-button--ink" href="tel:{{ $phone }}">Telepon</a><a class="tema-tinta-button tema-tinta-button--highlight" href="https://wa.me/{{ $waPhone }}">WA</a>@endif</div></article>
        @empty
            <p class="tema-tinta-empty">Belum ada lead yang cocok.</p>
        @endforelse
    </div>
    <div id="quick-lead-input" class="tema-tinta-quick-lead">
        @include('crm.sales-pocketbook.partials.lead-quick-input')
    </div>
    <a class="tema-tinta-floating-lead tema-tinta-button tema-tinta-button--highlight" href="#quick-lead-input" @click.prevent="const panel = document.querySelector('#quick-lead-input details'); if (panel) { panel.open = true; panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); panel.querySelector('input:not([type=hidden])')?.focus(); }">+ Lead</a>
    @if($leads->hasPages())
        <nav class="tema-tinta-pagination" aria-label="Pagination Lead Saya">
            @if($leads->onFirstPage())<span class="is-disabled">Sebelumnya</span>@else<a href="{{ $leads->previousPageUrl() }}">Sebelumnya</a>@endif
            <span>Halaman {{ $leads->currentPage() }}</span>
            @if($leads->hasMorePages())<a href="{{ $leads->nextPageUrl() }}">Berikutnya</a>@else<span class="is-disabled">Berikutnya</span>@endif
        </nav>
    @endif
</section>
