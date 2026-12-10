@extends('layouts.crm')

@section('title', 'Monitoring Tim - Buku Saku Sales')

@section('content')
@php
    $query = fn (array $changes = []) => array_filter(array_merge(request()->only(['period', 'date_from', 'date_to', 'branch_id', 'coordinator_id', 'sales_id']), $changes), fn ($value) => filled($value));
    $syncLabels = ['pending_create' => 'Belum Sync', 'synced' => 'Tersinkron', 'pending_update' => 'Perlu Sync Ulang', 'sync_failed' => 'Sync Gagal'];
@endphp
<div class="space-y-5">
    <x-crm.page-header variant="canonical" eyebrow="BUKU SAKU SALES" title="Monitoring Tim" description="Pantau Koordinator dan Sales dalam tim Anda.">
        <x-slot:meta><x-crm.status-badge variant="inactive">MONITORING TIM · READ ONLY</x-crm.status-badge></x-slot:meta>
        <x-slot:actions>
            @if($canExport)
                <x-crm.button variant="secondary" :href="route('sales-pocketbook.supervisor-monitoring.agenda-export', $query())">Export Aktivitas Sales</x-crm.button>
                <x-crm.button variant="secondary" :href="route('sales-pocketbook.supervisor-monitoring.lead-export', $query())">Export Lead Tim</x-crm.button>
            @endif
        </x-slot:actions>
    </x-crm.page-header>

    @if($teamMonitoring)<div class="tema-tinta-monitoring-wrapper">@include('crm.sales-pocketbook.partials.tema-tinta-monitoring-tim', ['teamMonitoring' => $teamMonitoring])</div>@endif

    <div class="sales-pocketbook-scope" aria-label="Konteks monitoring tim">
        <div><span>Pemantau</span><strong>{{ Auth::user()->name }}</strong></div>
        <div><span>Periode</span><strong>{{ $period['from']->format('d/m/Y') }} - {{ $period['to']->format('d/m/Y') }}</strong></div>
    </div>

    <x-crm.toolbar aria-label="Filter monitoring tim">
        <div class="flex flex-wrap gap-2">
            @foreach (['today' => 'Hari Ini', 'week' => 'Minggu Ini', 'month' => 'Bulan Ini'] as $value => $label)
                <x-crm.button size="sm" :variant="$filters['period'] === $value ? 'primary' : 'secondary'" :href="route('sales-pocketbook.index', $query(['period' => $value, 'date_from' => null, 'date_to' => null]))">{{ $label }}</x-crm.button>
            @endforeach
        </div>
        <form method="GET" class="grid flex-1 gap-2 md:grid-cols-4">
            <input type="hidden" name="period" value="custom">
            <x-crm.field label="Dari" for="spv-date-from"><x-crm.date-field id="spv-date-from" name="date_from" :value="$filters['date_from']" required /></x-crm.field>
            <x-crm.field label="Sampai" for="spv-date-to"><x-crm.date-field id="spv-date-to" name="date_to" :value="$filters['date_to']" required /></x-crm.field>
            <x-crm.field label="Koordinator" for="spv-coordinator"><select id="spv-coordinator" name="coordinator_id" class="sales-input"><option value="">Semua Koordinator</option>@if($directCoordinatorLabel && collect($salesRows)->contains(fn ($row) => in_array($directCoordinatorLabel, $row->coordinator_names, true)))<option value="direct" @selected($filters['coordinator_id'] === 'direct')>{{ $directCoordinatorLabel }}</option>@endif @foreach ($coordinators as $coordinator)<option value="{{ $coordinator->id }}" @selected((string) $filters['coordinator_id'] === (string) $coordinator->id)>{{ $coordinator->name }}</option>@endforeach</select></x-crm.field>
            <x-crm.field label="Sales" for="spv-sales"><select id="spv-sales" name="sales_id" class="sales-input"><option value="">Semua Sales</option>@foreach ($salesUsers as $sales)<option value="{{ $sales->id }}" @selected($filters['sales_id'] === $sales->id)>{{ $sales->name }}</option>@endforeach</select></x-crm.field>
            <div class="md:col-span-4"><x-crm.button type="submit" variant="primary" accent="sales">Terapkan Filter</x-crm.button></div>
        </form>
    </x-crm.toolbar>

    <section aria-label="Ringkasan monitoring" class="grid grid-cols-2 gap-3 md:grid-cols-4">
        @foreach (['coordinator_count' => 'Koordinator', 'sales_count' => 'Sales Aktif', 'lead_count' => 'Lead Masuk', 'agenda_count' => 'Kegiatan'] as $key => $label)
            <x-crm.card padding="sm"><div class="text-[10px] font-bold uppercase">{{ $label }}</div><div class="mt-1 text-2xl font-black">{{ $kpi[$key] }}</div></x-crm.card>
        @endforeach
    </section>

    @if($coordinators->isEmpty() && $salesRows->isEmpty())
        <x-crm.empty-state title="Belum ada Koordinator yang ditugaskan ke Anda." />
    @else
        <x-crm.section id="supervisor-attention" title="Perlu Perhatian" description="Orang dan data yang perlu ditindaklanjuti pada periode terpilih.">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <x-crm.card padding="sm"><x-crm.status-badge variant="warning">Sales Tanpa Kegiatan</x-crm.status-badge><p class="mt-2 text-sm font-bold">{{ $attention['without_agenda']->count() }} Sales</p>@foreach($attention['without_agenda'] as $row)<a class="mt-2 block font-bold text-[#0000ee] underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" href="{{ route('sales-pocketbook.index', $query(['sales_id' => $row->id])) }}">{{ $row->name }}</a>@endforeach</x-crm.card>
                @foreach (['pending_create' => 'Belum Sync', 'pending_update' => 'Perlu Sync Ulang', 'sync_failed' => 'Sync Gagal'] as $key => $label)
                    <x-crm.card padding="sm"><x-crm.status-badge variant="warning">{{ $label }}</x-crm.status-badge><p class="mt-2 text-sm font-bold">{{ $kpi[$key] }} Lead</p>@foreach($attention['pending']->where($key, '>', 0) as $row)<a class="mt-2 block text-[#0000ee] underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" href="{{ route('sales-pocketbook.index', $query(['sales_id' => $row->id])) }}">{{ $row->name }}: {{ $row->{$key} }}</a>@endforeach</x-crm.card>
                @endforeach
                <x-crm.card padding="sm"><x-crm.status-badge variant="warning">Kegiatan Belum Hasil</x-crm.status-badge><p class="mt-2 text-sm font-bold">{{ $attention['missing_result']->sum('missing_result') }} Agenda</p>@foreach($attention['missing_result'] as $row)<a class="mt-2 block text-[#0000ee] underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" href="{{ route('sales-pocketbook.index', $query(['sales_id' => $row->id])) }}">{{ $row->name }}: {{ $row->missing_result }}</a>@endforeach</x-crm.card>
            </div>
        </x-crm.section>

        <x-crm.section id="coordinator-performance" title="Koordinator Saya">
            <div class="grid gap-3 lg:grid-cols-2">
                @foreach($coordinatorRows as $row)
                    <x-crm.card padding="sm"><a href="{{ route('sales-pocketbook.index', $query(['coordinator_id' => $row->id, 'sales_id' => null])) }}" class="block focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--oasis-focus)]">
                        <strong class="block">{{ $row->name }}</strong><span class="mt-1 block text-sm">{{ $row->sales_count }} Sales · {{ $row->lead_count }} Lead</span><span class="mt-2 flex flex-wrap gap-1"><x-crm.status-badge variant="inactive">{{ $row->pending_create }} Belum Sync</x-crm.status-badge><x-crm.status-badge variant="warning">{{ $row->pending_update }} Perlu Ulang</x-crm.status-badge><x-crm.status-badge variant="danger">{{ $row->sync_failed }} Gagal</x-crm.status-badge></span><span class="mt-2 block text-xs text-gray-600">Terakhir input: {{ $row->latest_lead ? \Carbon\Carbon::parse($row->latest_lead)->format('d/m/Y H:i') : '-' }}</span>
                    </a></x-crm.card>
                @endforeach
            </div>
            @if($coordinatorRows->contains(fn ($row) => $row->sales_count === 0))<p class="mt-3 text-sm">Koordinator belum memiliki Sales aktif.</p>@endif
        </x-crm.section>

        <x-crm.section id="sales-activity" title="Sales Tim">
            @if($salesRows->isEmpty())
                <x-crm.empty-state title="Koordinator belum memiliki Sales aktif." />
            @else
                <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach($salesRows as $row)
                        <x-crm.card padding="sm"><a href="{{ route('sales-pocketbook.index', $query(['sales_id' => $row->id])) }}" class="block focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--oasis-focus)]">
                            <strong>{{ $row->name }}</strong><span class="block text-xs">{{ implode('; ', $row->coordinator_names) ?: '-' }} · {{ $row->branch_name ?: '-' }} · {{ $row->project_name ?: '-' }}</span><span class="mt-2 block text-sm">{{ $row->agenda_count }} Kegiatan · {{ $row->agenda_done }} Selesai · {{ $row->lead_count }} Lead</span>@if($row->agenda_count === 0)<x-crm.status-badge variant="warning">Belum Ada Kegiatan</x-crm.status-badge>@endif
                        </a></x-crm.card>
                    @endforeach
                </div>
            @endif
        </x-crm.section>
    @endif

    @if($filters['sales_id'])
        @php($selectedSales = $salesRows->first())
        <x-crm.section id="sales-detail" :title="$selectedSales?->name ?? 'Detail Sales'" :description="'Koordinator: '.implode('; ', $selectedSales?->coordinator_names ?? []).' · Cabang: '.($selectedSales?->branch_name ?? '-').' · Proyek: '.($selectedSales?->project_name ?? '-')">
            <h3 class="mb-2 text-xs font-bold uppercase">Kegiatan</h3>
            <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Kategori Aktivitas</th><th>Kegiatan</th><th>Lokasi</th><th>Hasil</th><th>Bukti</th><th>Status</th></tr></thead><tbody>
                @forelse($agendas as $agenda)
                    @php($isSummary = is_array($agenda))
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($isSummary ? data_get($agenda, 'date') : data_get($agenda, 'scheduled_date'))->format('d/m/Y') }}</td>
                        <td>{{ $isSummary ? 'Ringkasan kegiatan' : (data_get($agenda, 'sales_activity_category') ?: '-') }}</td>
                        <td>{{ $isSummary ? ((data_get($agenda, 'total_minutes', 0)).' / '.(data_get($agenda, 'target_minutes', 0)).' menit') : data_get($agenda, 'title') }}</td>
                        <td>{{ $isSummary ? '-' : (data_get($agenda, 'location') ?: '-') }}</td>
                        <td>{{ $isSummary ? ((data_get($agenda, 'activity_count', 0)).' kegiatan · '.(data_get($agenda, 'late_activity_count', 0)).' terlambat') : (data_get($agenda, 'activity_result') ?: '-') }}</td>
                        <td>
                            @if(! $isSummary)
                                @forelse(data_get($agenda, 'evidence', []) as $evidence)
                                    @if($evidence->purged_at)<span>Bukti foto telah dipindahkan ke arsip.</span>@else<a class="text-[#0000ee] underline" href="{{ route('sales-agendas.evidence.show', [$agenda, $evidence]) }}">{{ $evidence->original_name }}</a>@endif<br>
                                @empty
                                    -
                                @endforelse
                            @else
                                -
                            @endif
                        </td>
                        <td>{{ $isSummary ? (data_get($agenda, 'submitted') ? 'Terkirim' : 'Belum Terkirim') : (data_get($agenda, 'status') === 'done' ? 'Selesai' : 'Belum Selesai') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">Belum ada agenda pada periode ini.</td></tr>
                @endforelse
            </tbody></table></div><x-crm.pagination :collection="$agendas" :show-per-page="false" />
            <h3 class="mb-2 mt-5 text-xs font-bold uppercase">Lead</h3>
            <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Tanggal</th><th>Konsumen</th><th>Sumber</th><th>Kanal</th><th>Aktivitas</th><th>Status Lead</th><th>Aktivitas Terbaru</th><th>Status Sync</th><th>Aksi</th></tr></thead><tbody>@forelse($leads as $lead)<tr><td>{{ is_array($lead) ? \Illuminate\Support\Carbon::parse($lead['lead_date'])->format('d/m/Y') : $lead->lead_date->format('d/m/Y') }}</td><td>{{ is_array($lead) ? $lead['name'] : $lead->customer_name }}</td><td>{{ is_array($lead) ? '-' : $lead->effective_source }}</td><td>{{ is_array($lead) ? $lead['project_name'] : $lead->platform }}</td><td>{{ is_array($lead) ? '-' : $lead->campaign_name }}</td><td>{{ is_array($lead) ? $lead['stage'] : (\App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id) ? $lead->stageV3Label() : $lead->current_status?->label()) }}</td><td>{{ is_array($lead) ? $lead['last_active_at'] : ($lead->latest_activity_at?->format('d/m/Y H:i') ?? '-') }}</td><td>{{ is_array($lead) ? '-' : ($syncLabels[$lead->sync_status] ?? 'Belum Sync') }}</td><td>@if(! is_array($lead))<x-crm.button variant="text" size="sm" :href="route('sales-leads.show', $lead)">Detail</x-crm.button>@endif</td></tr>@empty<tr><td colspan="9">Belum ada lead pada periode ini.</td></tr>@endforelse</tbody></table></div><x-crm.pagination :collection="$leads" :show-per-page="false" />
        </x-crm.section>
    @endif
</div>
@endsection
