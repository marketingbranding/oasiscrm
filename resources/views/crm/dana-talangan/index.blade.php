@extends('layouts.crm')

@section('title', 'Dana Talangan - Oasis CRM')

@section('content')
@php
    $oldPaymentRecord = old('form_mode') === 'payment' ? $records->firstWhere('id', (int) old('payment_record_id')) : null;
    $oldEditingRecord = old('form_mode') === 'edit' ? [
        'id' => old('record_id'),
        'tanggal' => old('tanggal'),
        'nama_konsumen' => old('nama_konsumen'),
        'kav' => old('kav'),
        'project_name' => old('project_name'),
        'pinjam_nama' => old('pinjam_nama', false),
        'pekerjaan' => old('pekerjaan'),
        'status_perkawinan' => old('status_perkawinan'),
        'umur' => old('umur'),
         'nama_marketing' => old('nama_marketing'),
         'tgl_komitmen' => old('tgl_komitmen'),
         'nominal' => old('nominal'),
        'penyelesaian' => old('penyelesaian'),
        'konfirmasi_keuangan' => old('konfirmasi_keuangan', false),
        'branch_id' => old('branch_id'),
         'status' => old('status', 'belum_ditentukan'),
        'updated_at' => old('expected_updated_at'),
    ] : null;
    $activeFilters = [];
    if ($selectedBranchId && isset($branches) && $branches->count() > 1) {
        $activeFilters[] = 'Cabang: '.($branches->firstWhere('id', $selectedBranchId)?->name ?? $selectedBranchId);
    }
     if ($selectedProject) $activeFilters[] = 'Proyek: '.$selectedProject;
     if ($selectedMarketing) $activeFilters[] = 'Marketing: '.$selectedMarketing;
     if ($selectedStatus) {
         $activeFilters[] = 'Status: '.(['belum_ditentukan' => 'Belum Ditentukan', 'sanggup' => 'Sanggup', 'tidak_sanggup' => 'Tidak Sanggup', 'lunas' => 'Lunas'][$selectedStatus] ?? $selectedStatus);
    }
    if ($filterMode === 'date' && ($dateFrom || $dateTo)) {
        $activeFilters[] = 'Tanggal: '.($dateFrom ?: 'awal').' - '.($dateTo ?: 'akhir');
    }
    if ($filterMode === 'month' && ($monthFrom || $monthTo)) {
        $activeFilters[] = 'Bulan: '.($monthFrom ?: 'awal').' - '.($monthTo ?: 'akhir');
    }
    $splitStatusKawin = function (?string $value): array {
        $value = trim((string) $value);
        foreach (['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'] as $option) {
            if ($value === $option) {
                return [$option, ''];
            }
            if (preg_match('/^'.preg_quote($option, '/').' \((.*)\)$/s', $value, $matches)) {
                return [$option, $matches[1]];
            }
        }

        return ['', $value];
    };
    $danaTalanganConfig = [
        'adding' => $errors->any() && ! in_array(old('form_mode'), ['edit', 'payment'], true),
        'editingRecord' => $oldEditingRecord,
        'paymentRecord' => $oldPaymentRecord ? [
            'id' => $oldPaymentRecord->id,
            'name' => $oldPaymentRecord->nama_konsumen,
            'kav' => $oldPaymentRecord->kav,
            'nominal' => $oldPaymentRecord->formattedNominal(),
            'paid' => \App\Support\DanaTalanganMoney::format(data_get($oldPaymentRecord->payment_summary ?? [], 'verified', '0.00')),
            'remaining' => \App\Support\DanaTalanganMoney::format(data_get($oldPaymentRecord->payment_summary ?? [], 'remaining', $oldPaymentRecord->nominal)),
            'action' => route('dana-talangan.payments.store', $oldPaymentRecord),
        ] : null,
        'filterMode' => $filterMode,
        'updateBaseUrl' => url('dana-talangan'),
        'kavlingOptionsUrl' => route('dana-talangan.kavling-options'),
        'consumerOptionsUrl' => route('dana-talangan.consumer-options'),
        'projectCatalog' => $formProjects->unique(fn ($project) => $project->branch_id.'|'.mb_strtolower(trim($project->project_name)))->map(function ($project) use ($branches, $branchCodes) {
            $branch = $branches->firstWhere('id', $project->branch_id);

            return [
                'id' => $project->id,
                'name' => $project->project_name,
                'branch_id' => $project->branch_id,
                'branch_name' => $branch?->name,
                'branch_code' => $branchCodes[$project->branch_id] ?? null,
            ];
        })->values(),
        'branchCodes' => $branchCodes,
        'idTransaksiCounts' => $idTransaksiCounts,
        'marketingSuggestionsByProject' => $marketingSuggestionsByProject,
        'addForm' => [
            'branch_id' => (string) old('branch_id', $selectedBranchId ?? ($branches->count() === 1 ? $branches->first()->id : '')),
            'project_name' => old('project_name', ''),
            'kav' => old('kav', ''),
            'consumer_application_id' => old('consumer_application_id', ''),
            'tanggal' => old('tanggal', now()->format('Y-m-d')),
            'status_perkawinan' => old('status_perkawinan', ''),
            'keterangan_status_kawin' => old('keterangan_status_kawin', ''),
            'pinjam_nama' => old('pinjam_nama') === '1',
            'konfirmasi_keuangan' => old('konfirmasi_keuangan') === '1',
            'nominal' => old('nominal', ''),
        ],
        'modalFocusSelector' => 'a[href], button:not([disabled]), input:not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    ];
@endphp
<div x-data="danaTalanganPage(crmDetailModal('/dana-talangan', '/dana-talangan', {sanggup:'#9ab6c8',tidak_sanggup:'#d77a7a',lunas:'#b3bd95'}))">
    <script type="application/json" data-dana-talangan-config>{!! \Illuminate\Support\Js::encode($danaTalanganConfig) !!}</script>
    <x-crm.page-header
        variant="canonical"
        title="Dana Talangan"
        eyebrow="Operasional"
        description="Pencatatan komitmen dana talangan per konsumen, unit, cabang, dan proyek. Status dan penyelesaian hanya dari data yang tersinkronisasi."
    >
        <x-slot:actions>
            @if($canManage)
            <x-crm.button type="button" x-ref="addTrigger" @click="adding = true; openModal('addModalPanel', $refs.addTrigger)" variant="primary" accent="bridge-fund">Tambah Dana Talangan</x-crm.button>
            @endif
        </x-slot:actions>
    </x-crm.page-header>
    <x-crm.page-presence page-key="dana-talangan" :branch-id="$selectedBranchId" />

    @if(config('oasis.spreadsheet_sync_enabled'))
    <x-crm.sync-status-panel module-key="dana-talangan" scope-name="Global" :status="$syncStatus">
        <div class="flex flex-wrap items-center gap-2">
            <x-crm.status-badge :variant="$bridgeSetting?->mode?->value === 'bidirectional' ? 'success' : ($bridgeSetting?->mode?->value === 'push_only' ? 'info' : 'neutral')">
                BRIDGE {{ strtoupper($bridgeSetting?->mode?->value ?? 'off') }}
            </x-crm.status-badge>
            @if($canReview)
            <a href="{{ route('dana-talangan.reconciliation') }}" class="border-2 border-black bg-white px-3 py-1.5 text-xs font-[Helvetica] font-bold hover:bg-gray-100">Rekonsiliasi ({{ $openReconciliationCount }})</a>
            @endif
            @if(config('oasis.spreadsheet_sync_enabled'))
                <x-crm.sync-control module-key="dana-talangan" module-name="Sinkronisasi Dana Talangan" scope-name="Global" :sync-url="route('dana-talangan.sync')" :status-url="route('dana-talangan.sync-status')" :status="$syncStatus" :can-sync="$canSync" button-class="border-2 border-black bg-[#5d8e8e] text-white px-3 py-1.5 text-xs font-[Helvetica] font-bold" />
            @endif
        </div>
    </x-crm.sync-status-panel>
    @endif

    <div class="mb-4 grid grid-cols-2 gap-3 xl:grid-cols-4">
         <x-crm.card padding="sm">        <div class="font-[Helvetica] text-[10px] font-bold uppercase">Total Record Filter</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['total']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Total Nominal</div><div class="mt-1 text-xl font-bold">{{ \App\Support\DanaTalanganMoney::format($summary['nominal']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Status Sanggup</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['sanggup']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Status Tidak Sanggup</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['tidak_sanggup']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Status Lunas</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['lunas']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Belum Ditentukan</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['belum_ditentukan']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Komitmen Mendatang</div><div class="mt-1 text-xl font-bold">{{ number_format($summary['upcoming_commitments']) }}</div></x-crm.card>
         <x-crm.card padding="sm"><div class="font-[Helvetica] text-[10px] font-bold uppercase">Komitmen Terlewat</div><div class="mt-1 text-xl font-bold text-[#c0392b]">{{ number_format($summary['overdue_commitments']) }}</div></x-crm.card>
    </div>

    <x-crm.toolbar label="Filter dan aksi dana talangan" class="mb-3">
        <form method="GET" action="{{ route('dana-talangan.index') }}" class="flex min-w-[240px] max-w-xl grow">
            @foreach(request()->only(['branch_id', 'project_name', 'marketing', 'status', 'filter_mode', 'date_from', 'date_to', 'month_from', 'month_to', 'sort', 'dir', 'per_page']) as $key => $value)
                @if($value !== null && $value !== '')<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
            @endforeach
            <input name="search" value="{{ $search }}" placeholder="Cari nama konsumen..." aria-label="Cari Nama Konsumen" class="min-w-0 grow border-2 border-r-0 border-black px-3 py-1.5 text-sm font-['Times_New_Roman'] bg-white rounded-none">
            <button class="border-2 border-black bg-black text-white px-4 py-1.5 text-sm font-[Helvetica] font-bold">Cari</button>
        </form>
        <button type="button" x-ref="filterTrigger" @click="filterOpen = true; openModal('filterModalPanel', $refs.filterTrigger)" class="relative inline-flex items-center gap-2 border-2 border-black bg-white px-4 py-1.5 text-sm font-[Helvetica] font-bold hover:bg-gray-100">
            <svg viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4" aria-hidden="true"><path d="M2.75 3.5a.75.75 0 0 1 .75-.75h13a.75.75 0 0 1 .53 1.28l-5.28 5.28v4.94a.75.75 0 0 1-.36.64l-3 1.8A.75.75 0 0 1 7.25 16V9.31L1.97 4.03a.75.75 0 0 1 .78-1.23v.7Zm2.56.75 3.22 3.22a.75.75 0 0 1 .22.53v6.68l1.5-.9V8a.75.75 0 0 1 .22-.53l3.22-3.22H5.31Z"/></svg>
            Filter
            @if(count($activeFilters) > 0)<span class="inline-flex min-w-5 h-5 items-center justify-center bg-[#c0392b] text-white px-1 text-[10px]">{{ count($activeFilters) }}</span>@endif
        </button>
        <x-slot:actions>
            @if($canExport || $canManage)
            <x-crm.export-import export-route="dana-talangan.export" import-route="dana-talangan.import" :params="request()->only(['branch_id', 'project_name', 'marketing', 'status', 'search', 'filter_mode', 'date_from', 'date_to', 'month_from', 'month_to'])" :can-export="$canExport" :can-import="$canManage" />
            @endif
        </x-slot:actions>
    </x-crm.toolbar>

    @if(count($activeFilters) > 0)
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <span class="font-[Helvetica] text-[10px] font-bold uppercase">Filter aktif:</span>
            @foreach($activeFilters as $activeFilter)
                <x-crm.filter-chip :label="$activeFilter" />
            @endforeach
            <a href="{{ route('dana-talangan.index', array_filter(['search' => $search])) }}" class="text-xs font-[Helvetica] font-bold underline text-[#c0392b]">Hapus semua filter</a>
        </div>
    @endif

    <div x-cloak x-show="filterOpen" x-ref="filterModalPanel" class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 px-4" @keydown.escape.window="closeFilterModal()" @keydown.tab="trapModalFocus($event, 'filterModalPanel')">
        <div @click.away="closeFilterModal()" class="w-full max-w-2xl border-2 border-black bg-white p-5 shadow-[8px_8px_0_0_#000] max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4"><h2 class="font-[Helvetica] font-bold text-sm uppercase">Filter Dana Talangan</h2><button type="button" @click="closeFilterModal()" class="text-lg font-bold">&times;</button></div>
            <form method="GET" action="{{ route('dana-talangan.index') }}" class="space-y-4">
                @if($search !== '')<input type="hidden" name="search" value="{{ $search }}">@endif
                @foreach(request()->only(['sort', 'dir', 'per_page']) as $key => $value)
                    @if($value !== null && $value !== '')<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                @endforeach
                 <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    @if(isset($branches) && $branches->count() > 1)
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Cabang</label><select name="branch_id" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="">— Semua Cabang —</option>@foreach($branches as $b)<option value="{{ $b->id }}" {{ (string)$selectedBranchId === (string)$b->id ? 'selected' : '' }} @if(str_contains(mb_strtolower($b->name), 'pusat')) style="color:#b8860b;font-weight:700;background:#fff3b0" @endif>{{ $b->name }}</option>@endforeach</select></div>
                    @endif
                     <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Proyek</label><select name="project_name" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="">— Semua Proyek —</option>@foreach($projectOptions as $projectName)<option value="{{ $projectName }}" {{ $selectedProject === $projectName ? 'selected' : '' }}>{{ $projectName }}</option>@endforeach</select></div>
                     <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Marketing</label><select name="marketing" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="">— Semua Marketing —</option>@foreach($marketingOptions as $marketingOption)<option value="{{ $marketingOption }}" {{ $selectedMarketing === $marketingOption ? 'selected' : '' }}>{{ $marketingOption }}</option>@endforeach</select></div>
                     <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Cicilan</label><select name="status" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="">— Semua Status —</option><option value="belum_ditentukan" {{ $selectedStatus === 'belum_ditentukan' ? 'selected' : '' }}>Belum Ditentukan</option><option value="sanggup" {{ $selectedStatus === 'sanggup' ? 'selected' : '' }}>Sanggup</option><option value="tidak_sanggup" {{ $selectedStatus === 'tidak_sanggup' ? 'selected' : '' }}>Tidak Sanggup</option><option value="lunas" {{ $selectedStatus === 'lunas' ? 'selected' : '' }}>Lunas</option></select></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Mode Rentang</label><select name="filter_mode" x-model="filterMode" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="date">Rentang Tanggal</option><option value="month">Rentang Bulan</option></select></div>
                </div>
                <template x-if="filterMode === 'date'"><div class="grid grid-cols-1 sm:grid-cols-2 gap-4"><div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Dari Tanggal</label><div class="date-wrapper" data-accent="#f1c40f" style="position:relative"><div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer flex justify-between" tabindex="0"><span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span></div><input type="date" name="date_from" value="{{ $dateFrom }}" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0"></div></div><div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Sampai Tanggal</label><div class="date-wrapper" data-accent="#f1c40f" style="position:relative"><div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer flex justify-between" tabindex="0"><span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span></div><input type="date" name="date_to" value="{{ $dateTo }}" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0"></div></div></div></template>
                <template x-if="filterMode === 'month'">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Dari Bulan</label>
                            <div class="month-wrapper" data-accent="#f1c40f">
                                <div class="month-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0">
                                    <span class="month-text">— Pilih Bulan —</span><span class="month-arrow">▼</span>
                                </div>
                                <input type="month" name="month_from" value="{{ $monthFrom }}" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                            </div>
                        </div>
                        <div>
                            <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Sampai Bulan</label>
                            <div class="month-wrapper" data-accent="#f1c40f">
                                <div class="month-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0">
                                    <span class="month-text">— Pilih Bulan —</span><span class="month-arrow">▼</span>
                                </div>
                                <input type="month" name="month_to" value="{{ $monthTo }}" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                            </div>
                        </div>
                    </div>
                </template>
                <div class="flex flex-wrap gap-2 pt-2"><button class="bg-black text-white border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Terapkan Filter</button><a href="{{ route('dana-talangan.index', array_filter(['search' => $search])) }}" class="bg-white border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Reset Filter</a></div>
            </form>
        </div>
    </div>

    @if($search !== '')
    <div class="border-2 border-black bg-[#fef3cd] p-4 mb-4">
        <div class="font-[Helvetica] font-bold text-xs uppercase mb-2">Riwayat Pengajuan Konsumen</div>
        @forelse($trackingSummary as $tracking)
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-black py-2 first:border-t-0">
            <strong class="font-['Times_New_Roman']">{{ $tracking['name'] }}</strong>
            <span class="font-['Times_New_Roman'] text-sm"><b>{{ $tracking['total'] }} kali</b> diajukan · {{ $tracking['within_range'] }} dalam rentang aktif</span>
        </div>
        @empty
        <p class="font-['Times_New_Roman'] text-sm italic">Nama konsumen tidak ditemukan.</p>
        @endforelse
    </div>
    @endif

    <div class="grid grid-cols-1 gap-3 md:hidden" data-dana-mobile-cards>
        @forelse($records as $r)
            <article class="dana-mobile-card border-2 border-black bg-white p-3">
                <div class="flex items-start justify-between gap-3 border-b-2 border-black pb-2">
                    <div class="min-w-0"><h2 class="truncate font-bold">{{ $r->nama_konsumen }}</h2><p class="text-sm">Kavling: {{ $r->kav ?? '—' }}</p></div>
                    <x-crm.status-badge :variant="$r->status === 'lunas' ? 'success' : ($r->status === 'tidak_sanggup' ? 'danger' : ($r->status === 'belum_ditentukan' ? 'neutral' : 'info'))">
                        {{ ['belum_ditentukan' => 'BELUM DITENTUKAN', 'sanggup' => 'SANGGUP', 'tidak_sanggup' => 'TIDAK SANGGUP', 'lunas' => 'LUNAS'][$r->status] ?? 'BELUM DITENTUKAN' }}
                    </x-crm.status-badge>
                </div>
                <dl class="mt-3 grid grid-cols-2 gap-2 text-sm"><div><dt class="crm-type-label">Nominal</dt><dd class="font-bold">{{ $r->formattedNominal() }}</dd></div><div><dt class="crm-type-label">Sisa</dt><dd>{{ \App\Support\DanaTalanganMoney::format(data_get($r->payment_summary ?? [], 'remaining', $r->nominal)) }}</dd></div></dl>
                <div class="dana-mobile-actions mt-3 grid grid-cols-2 gap-2">
                    @if($canManage)
                        <button type="button" class="crm-button crm-button--primary" @click="openPayment(@js(['id' => $r->id, 'name' => $r->nama_konsumen, 'kav' => $r->kav, 'nominal' => $r->formattedNominal(), 'paid' => \App\Support\DanaTalanganMoney::format(data_get($r->payment_summary ?? [], 'verified', '0.00')), 'remaining' => \App\Support\DanaTalanganMoney::format(data_get($r->payment_summary ?? [], 'remaining', $r->nominal)), 'action' => route('dana-talangan.payments.store', $r)]))">Bayar</button>
                        <button type="button" class="crm-button crm-button--secondary" @click="openEdit(@js(['id' => $r->id, 'tanggal' => $r->tanggal?->format('Y-m-d'), 'nama_konsumen' => $r->nama_konsumen, 'kav' => $r->kav, 'id_transaksi' => $r->id_transaksi, 'status_perkawinan_pilihan' => $splitStatusKawin($r->status_perkawinan ?? '')[0], 'keterangan_status_kawin' => $splitStatusKawin($r->status_perkawinan ?? '')[1], 'project_name' => $r->project_name, 'nominal' => $r->nominal, 'pinjam_nama' => $r->pinjam_nama, 'pekerjaan' => $r->pekerjaan, 'status_perkawinan' => $r->status_perkawinan, 'umur' => $r->umur, 'nama_marketing' => $r->nama_marketing, 'tgl_komitmen' => $r->tgl_komitmen?->format('Y-m-d'), 'penyelesaian' => $r->penyelesaian, 'konfirmasi_keuangan' => $r->konfirmasi_keuangan, 'branch_id' => $r->branch_id, 'status' => $r->status, 'updated_at' => $r->updated_at?->copy()->utc()->format('Y-m-d H:i:s')]), $event.currentTarget)">Edit</button>
                        @if(auth()->user()->hasPermission('comments.view'))<a href="{{ route('comments.thread', ['alias' => 'bridge-fund', 'id' => $r->id]) }}" class="crm-button crm-button--secondary text-center">Komentar ({{ $r->comments_count }})</a>@endif
                        <form method="POST" action="{{ route('dana-talangan.destroy', ['dana_talangan' => $r->id]) }}" class="contents" @submit.prevent="confirm('Hapus data ini?') && $el.submit()">@csrf @method('DELETE')<button type="submit" class="crm-button crm-button--danger w-full">Hapus</button></form>
                    @endif
                </div>
            </article>
        @empty
            <x-crm.empty-state title="Belum ada data dana talangan." description="Ubah filter atau tambahkan data dana talangan baru melalui tombol utama." />
        @endforelse
    </div>

    <div class="hidden md:block crm-table-scroll">
        <table class="crm-data-table dana-table {{ $canManage ? '' : 'no-select-col' }}" :class="{ frozen: tableFrozen }">
            <thead>
                <tr>
                    @if($canManage)<th class="crm-select-col"><input type="checkbox" id="select-all" class="cursor-pointer"></th>@endif
                    <th class="crm-row-num">No</th>
                    <th class="name-col" style="{{ $sortField === 'nama_konsumen' ? 'background:#5b7db9;' : '' }}">
                        <div class="flex items-center justify-between gap-2">
                            <a href="{{ route('dana-talangan.index', array_merge(request()->query(), ['sort' => 'nama_konsumen', 'dir' => $sortField === 'nama_konsumen' && $sortDir === 'asc' ? 'desc' : 'asc', 'page' => null])) }}">
                                Nama Konsumen{{ $sortField === 'nama_konsumen' ? ($sortDir === 'asc' ? ' ▼' : ' ▲') : '' }}
                            </a>
                            <button type="button" @click="tableFrozen = !tableFrozen" class="text-[10px] font-normal" :title="tableFrozen ? 'Lepas kolom frozen' : 'Bekukan kolom'" x-text="tableFrozen ? '🔒' : '🔓'"></button>
                        </div>
                    </th>
                    <x-crm.click-sort-th field="tanggal" route="dana-talangan.index" label="Tanggal" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="kav" route="dana-talangan.index" label="Kav" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="project_name" route="dana-talangan.index" label="Proyek" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="nominal" route="dana-talangan.index" label="Nominal" :currentSort="$sortField" :currentDir="$sortDir" align="right" />
                    <th>Pinjam Nama</th>
                    <x-crm.click-sort-th field="pekerjaan" route="dana-talangan.index" label="Pekerjaan" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="status_perkawinan" route="dana-talangan.index" label="Status Kawin" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="umur" route="dana-talangan.index" label="Umur" :currentSort="$sortField" :currentDir="$sortDir" align="center" />
                    <x-crm.click-sort-th field="nama_marketing" route="dana-talangan.index" label="Marketing" :currentSort="$sortField" :currentDir="$sortDir" />
                    <x-crm.click-sort-th field="tgl_komitmen" route="dana-talangan.index" label="TGL Komitmen" :currentSort="$sortField" :currentDir="$sortDir" />
                    <th>Progress Penagihan</th>
                    <th>Konfirmasi Keuangan</th>
                    <x-crm.click-sort-th field="status" route="dana-talangan.index" label="Status Cicilan" :currentSort="$sortField" :currentDir="$sortDir" align="center" />
                    <th>Bridge</th>
                    @if($canManage || auth()->user()->hasPermission('comments.view'))<th class="crm-actions">Aksi</th>@endif
                </tr>
            </thead>
            <tbody>
                @forelse($records as $i => $r)
                <tr>
                    @if($canManage)<td class="crm-select-col"><input type="checkbox" class="row-checkbox cursor-pointer" value="{{ $r->id }}"></td>@endif
                    <td class="crm-row-num">{{ method_exists($records, 'firstItem') ? $records->firstItem() + $i : $i + 1 }}</td>
                    <td class="name-col font-bold cursor-pointer hover:underline" title="{{ $r->nama_konsumen }}" @click.prevent="openDetail({{ $r->id }})">{{ $r->nama_konsumen }}</td>
                    <td title="{{ $r->tanggal->format('d M Y') }}">{{ $r->tanggal->format('d M Y') }}</td>
                    <td title="{{ $r->kav ?? '' }}">{{ $r->kav ?? '—' }}</td>
                    <td title="{{ $r->project_name ?? '' }}">{{ $r->project_name ?? '—' }}</td>
                    <td class="text-right font-bold" title="{{ $r->nominal ?? '' }}">{{ $r->formattedNominal() }}</td>
                    <td class="text-center"><span class="crm-boolean-box {{ $r->pinjam_nama ? 'is-checked' : '' }}">{{ $r->pinjam_nama ? '✓' : '' }}</span></td>
                    <td title="{{ $r->pekerjaan ?? '' }}">{{ $r->pekerjaan ?? '—' }}</td>
                    <td title="{{ $r->status_perkawinan ?? '' }}">{{ $r->status_perkawinan ?? '—' }}</td>
                    <td class="text-center">{{ $r->umur ?? '—' }}</td>
                    <td title="{{ $r->nama_marketing ?? '' }}">{{ $r->nama_marketing ?? '—' }}</td>
                    <td>{{ $r->tgl_komitmen ? \Carbon\Carbon::parse($r->tgl_komitmen)->format('d M Y') : '—' }}</td>
                    <td title="{{ $r->penyelesaian }}">{{ $r->penyelesaian ?? '—' }}</td>
                    <td class="text-center">
                        <span class="crm-boolean-box {{ $r->konfirmasi_keuangan ? 'is-checked' : '' }}">{{ $r->konfirmasi_keuangan ? '✓' : '' }}</span>
                    </td>
                    <td class="text-center">
                         <x-crm.status-badge :variant="$r->status === 'lunas' ? 'success' : ($r->status === 'tidak_sanggup' ? 'danger' : ($r->status === 'belum_ditentukan' ? 'neutral' : 'info'))">
                             {{ ['belum_ditentukan' => 'BELUM DITENTUKAN', 'sanggup' => 'SANGGUP', 'tidak_sanggup' => 'TIDAK SANGGUP', 'lunas' => 'LUNAS'][$r->status] ?? 'BELUM DITENTUKAN' }}
                        </x-crm.status-badge>
                    </td>
                    <td class="text-center">
                        @php
                            $bridgeLabel = match($r->sync_status) {
                                'synced' => 'TERSINKRON',
                                'conflict' => 'KONFLIK',
                                'sync_failed', 'failed' => 'GAGAL',
                                'pending_delete' => 'MENUNGGU HAPUS',
                                'pending_create', 'pending_update', 'pending' => 'MENUNGGU',
                                default => 'LOKAL',
                            };
                            $bridgeVariant = match($r->sync_status) {
                                'synced' => 'success',
                                'conflict', 'sync_failed', 'failed' => 'danger',
                                'pending_delete', 'pending_create', 'pending_update', 'pending' => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <x-crm.status-badge :variant="$bridgeVariant">{{ $bridgeLabel }}</x-crm.status-badge>
                    </td>
                    @can('update', $r)
                        @php($canUpdateRecord = true)
                    @else
                        @php($canUpdateRecord = false)
                    @endcan
                    @if($canUpdateRecord || auth()->user()->hasPermission('comments.view'))<td class="crm-actions">
                        @if(auth()->user()->hasPermission('comments.view'))
                        <a href="{{ route('comments.thread', ['alias' => 'bridge-fund', 'id' => $r->id]) }}" class="font-[Helvetica] font-bold underline" style="font-size:11px;color:#0000ee;">Komentar ({{ $r->comments_count }})</a>
                        @endif
                        @if($canUpdateRecord)
                        @if(config('oasis.spreadsheet_sync_enabled') && in_array($r->sync_status, ['pending_create', 'pending_update', 'pending_delete', 'sync_failed', 'failed']))
                        <form method="POST" action="{{ route('dana-talangan.retry', $r) }}" class="inline">
                            @csrf
                            <button class="font-[Helvetica] font-bold underline" style="font-size:11px;color:#0000ee;">Kirim Ulang</button>
                        </form>
                        @endif
                        <div class="flex items-center justify-center gap-1">
                            <button type="button" class="font-[Helvetica] font-bold underline text-[11px]" @click="openPayment(@js(['id' => $r->id, 'name' => $r->nama_konsumen, 'kav' => $r->kav, 'nominal' => $r->formattedNominal(), 'paid' => \App\Support\DanaTalanganMoney::format(data_get($r->payment_summary ?? [], 'verified', '0.00')), 'remaining' => \App\Support\DanaTalanganMoney::format(data_get($r->payment_summary ?? [], 'remaining', $r->nominal)), 'action' => route('dana-talangan.payments.store', $r)]))">Bayar</button>
                            <button type="button" @click="openEdit(@js([
                                "id" => $r->id,
                                "tanggal" => $r->tanggal?->format("Y-m-d"),
                                "nama_konsumen" => $r->nama_konsumen,
                                "kav" => $r->kav,
                                "id_transaksi" => $r->id_transaksi,
                                "status_perkawinan_pilihan" => $splitStatusKawin($r->status_perkawinan ?? '')[0],
                                "keterangan_status_kawin" => $splitStatusKawin($r->status_perkawinan ?? '')[1],
                                 "project_name" => $r->project_name,
                                 "nominal" => $r->nominal,
                                "pinjam_nama" => $r->pinjam_nama,
                                "pekerjaan" => $r->pekerjaan,
                                "status_perkawinan" => $r->status_perkawinan,
                                "umur" => $r->umur,
                                "nama_marketing" => $r->nama_marketing,
                                "tgl_komitmen" => $r->tgl_komitmen?->format("Y-m-d"),
                                "penyelesaian" => $r->penyelesaian,
                                "konfirmasi_keuangan" => $r->konfirmasi_keuangan,
                                "branch_id" => $r->branch_id,
                                "status" => $r->status,
                                "updated_at" => $r->updated_at?->copy()->utc()->format("Y-m-d H:i:s"),
                            ]), $event.currentTarget)" class="font-[Helvetica] font-bold underline" style="font-size:11px;color:#0000ee;margin-right:8px;">Edit</button>
                            <form method="POST" action="{{ route('dana-talangan.destroy', ['dana_talangan' => $r->id]) }}"
                                  class="inline" @submit.prevent="confirm('Hapus data ini?') && $el.submit()">
                                @csrf
                                 @method('DELETE')
                                 <input type="hidden" name="branch_id" value="{{ request('branch_id') }}">
                                 <input type="hidden" name="project_name" value="{{ request('project_name') }}">
                                 <input type="hidden" name="marketing" value="{{ request('marketing') }}">
                                 <input type="hidden" name="status" value="{{ request('status') }}">
                                <button type="submit" class="font-[Helvetica] font-bold underline" style="font-size:11px;color:#c0392b;">Hapus</button>
                            </form>
                        </div>
                        @else
                        —
                        @endif
                    </td>
                    @endif
                </tr>
                @empty
                <tr>
                    <td colspan="17"><x-crm.empty-state title="Belum ada data dana talangan." description="Ubah filter atau tambahkan data dana talangan baru melalui tombol utama." /></td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <x-crm.pagination :collection="$records" :per-page="$perPage" />

    <div x-cloak x-show="paymentRecord" class="fixed inset-0 z-[60] flex items-center justify-center bg-black/70 px-4" role="dialog" aria-modal="true" @keydown.escape.window="closePayment()">
        <div class="w-full max-w-lg max-h-[90vh] overflow-y-auto border-2 border-black bg-white p-5 shadow-[8px_8px_0_0_#000]" @click.away="closePayment()">
            <div class="flex items-center justify-between border-b-2 border-black pb-3"><h2 class="font-bold uppercase">Bayar Dana Talangan</h2><button type="button" class="text-xl font-bold" @click="closePayment()" aria-label="Tutup">&times;</button></div>
            <dl class="my-4 grid grid-cols-2 gap-2 text-sm"><div><dt class="font-bold">Konsumen</dt><dd x-text="paymentRecord?.name || '—'"></dd></div><div><dt class="font-bold">Kavling</dt><dd x-text="paymentRecord?.kav || '—'"></dd></div><div><dt class="font-bold">Nominal Talangan</dt><dd x-text="paymentRecord?.nominal || '—'"></dd></div><div><dt class="font-bold">Total Terbayar</dt><dd x-text="paymentRecord?.paid || '0.00'"></dd></div><div><dt class="font-bold">Sisa</dt><dd x-text="paymentRecord?.remaining || '0.00'"></dd></div></dl>
            <form method="POST" :action="paymentRecord?.action" enctype="multipart/form-data" class="space-y-3">
                @csrf
                <input type="hidden" name="form_mode" value="payment">
                <input type="hidden" name="payment_record_id" :value="paymentRecord?.id || ''">
                <label class="block text-sm font-bold">Tanggal<input type="date" name="paid_at" value="{{ now()->format('Y-m-d') }}" required class="crm-control mt-1"></label>
                <label class="block text-sm font-bold">Nominal<input x-ref="paymentAmount" type="number" name="amount" min="0.01" step="0.01" required class="crm-control mt-1"></label>
                <label class="block text-sm font-bold">Bukti<input type="file" name="evidence" accept=".jpg,.jpeg,.png,.pdf" class="mt-1 block w-full text-sm"></label>
                <label class="block text-sm"><input type="hidden" name="is_verified" value="0"><input type="checkbox" name="is_verified" value="1" checked class="w-4 h-4 shrink-0"> Langsung terverifikasi</label>
                @if($errors->any() && old('form_mode') !== 'edit')<div class="border-2 border-red-700 bg-red-50 p-2 text-sm text-red-800" role="alert">{{ $errors->first() }}</div>@endif
                <button class="crm-button crm-button--primary">Simpan Pembayaran</button>
            </form>
        </div>
    </div>

    {{-- Add Modal --}}
    <div x-cloak x-show="adding" x-ref="addModalPanel" class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 px-4"
         @keydown.escape.window="closeAddModal()" @keydown.tab="trapModalFocus($event, 'addModalPanel')">
        <div @click.away="closeAddModal()" class="w-full max-w-4xl border-2 border-black bg-white p-5 shadow-[8px_8px_0_0_#000] max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 class="font-[Helvetica] font-bold text-sm uppercase">Tambah Dana Talangan</h2>
                <button type="button" @click="closeAddModal()" class="text-lg font-bold">&times;</button>
            </div>
            <form method="POST" action="{{ route('dana-talangan.store') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="form_mode" value="add">
                                <input type="hidden" name="branch_id" :value="addForm.branch_id">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Unit</h3></div>
                    <div class="sm:col-span-2">
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Proyek</label>
                        <select name="project_name" x-model="addForm.project_name" @change="changeAddProject()" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white">
                            <option value="">— Pilih Proyek —</option>
                            <template x-for="group in groupedProjects()" :key="group.branch_id">
                                <optgroup :label="group.branch_name">
                                    <template x-for="project in group.projects" :key="project.id || project.name"><option :value="project.name" :selected="project.name === addForm.project_name" x-text="project.name"></option></template>
                                </optgroup>
                            </template>
                        </select>
                        <p x-show="addForm.project_name" x-text="'Cabang: ' + (branchNameForProject(addForm.project_name) || '-') + ' (terisi dari proyek)'" class="mt-1 text-xs font-[Helvetica] font-bold text-[#66645f]"></p>
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Kav</label>
                        <input type="text" name="kav" x-model="addForm.kav" :disabled="!addForm.project_name" :placeholder="!addForm.project_name ? 'Pilih proyek terlebih dahulu' : 'Ketik kode kavling, mis. A12'" list="add-kav-list" maxlength="100" autocomplete="off" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white disabled:bg-gray-100">
                        <datalist id="add-kav-list"><template x-for="code in addKavlings" :key="code"><option :value="code"></option></template></datalist>
                        <p x-show="!addKavLoading && addForm.kav && !addKavlings.some(code => normalizeKav(code) === normalizeKav(addForm.kav))" class="mt-1 text-xs font-[Helvetica] font-bold text-[#b8860b]">Kavling baru untuk proyek ini — pastikan kodenya benar.</p>
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Tanggal</label>
                        <div class="date-wrapper" data-accent="#f1c40f" style="position:relative">
                            <div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0">
                                <span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span>
                            </div>
                            <input type="date" name="tanggal" x-model="addForm.tanggal" value="{{ old('tanggal', now()->format('Y-m-d')) }}" required
                                   style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                        </div>
                    </div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Konsumen</h3></div>
                    <div class="sm:col-span-2">
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nama Konsumen</label>
                        <input name="nama_konsumen" value="{{ old('nama_konsumen') }}" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Pekerjaan</label>
                        <input name="pekerjaan" value="{{ old('pekerjaan') }}" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Umur</label>
                        <input type="number" name="umur" value="{{ old('umur') }}" min="0" max="150" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Kawin</label>
                        <select name="status_perkawinan" x-model="addForm.status_perkawinan" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white">
                            <option value="">— Pilih —</option>
                            <option value="Belum kawin" :selected="addForm.status_perkawinan === 'Belum kawin'">Belum kawin</option>
                            <option value="Kawin" :selected="addForm.status_perkawinan === 'Kawin'">Kawin</option>
                            <option value="Cerai hidup" :selected="addForm.status_perkawinan === 'Cerai hidup'">Cerai hidup</option>
                            <option value="Cerai mati" :selected="addForm.status_perkawinan === 'Cerai mati'">Cerai mati</option>
                        </select>
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Keterangan Status Kawin</label>
                        <input name="keterangan_status_kawin" x-model="addForm.keterangan_status_kawin" maxlength="60" placeholder="Opsional" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">
                    </div>
                    <div class="flex items-center gap-2 pt-5">
                        <label class="flex items-center gap-2 font-['Times_New_Roman'] text-sm"><input type="hidden" name="pinjam_nama" value="0"><input type="checkbox" name="pinjam_nama" value="1" x-model="addForm.pinjam_nama" class="w-5 h-5 accent-[#f1c40f]"> Pinjam Nama</label>
                    </div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Komitmen</h3></div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nominal</label>
                        <div class="relative">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 font-[Helvetica] font-bold text-sm">Rp</span>
                            <input type="text" inputmode="numeric" autocomplete="off" placeholder="0" :value="formatRupiah(addForm.nominal)" @input="onNominalInput($event, 'add')" class="w-full border-2 border-black pl-9 pr-3 py-2 text-sm font-['Times_New_Roman'] bg-white">
                        </div>
                        <input type="hidden" name="nominal" x-model="addForm.nominal">
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">TGL Komitmen</label>
                        <div class="date-wrapper" data-accent="#f1c40f" style="position:relative">
                            <div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0">
                                <span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span>
                            </div>
                            <input type="date" name="tgl_komitmen" value="{{ old('tgl_komitmen') }}"
                                   style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                        </div>
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Marketing</label>
                        <input type="text" name="nama_marketing" value="{{ old('nama_marketing') }}" list="add-marketing-list" autocomplete="off" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">
                        <datalist id="add-marketing-list"><template x-for="name in marketingSuggestionsFor('add')" :key="name"><option :value="name"></option></template></datalist>
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Cicilan</label>
                        <select name="status" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white">
                             <option value="belum_ditentukan" {{ old('status', 'belum_ditentukan') === 'belum_ditentukan' ? 'selected' : '' }}>Belum Ditentukan</option><option value="sanggup" {{ old('status') === 'sanggup' ? 'selected' : '' }}>Sanggup</option><option value="tidak_sanggup" {{ old('status') === 'tidak_sanggup' ? 'selected' : '' }}>Tidak Sanggup</option><option value="lunas" {{ old('status') === 'lunas' ? 'selected' : '' }}>Lunas</option>
                        </select>
                    </div>
                    <div class="flex items-center gap-2 pt-5">
                        <label class="flex items-center gap-2 font-['Times_New_Roman'] text-sm"><input type="hidden" name="konfirmasi_keuangan" value="0"><input type="checkbox" name="konfirmasi_keuangan" value="1" x-model="addForm.konfirmasi_keuangan" class="w-5 h-5 accent-[#f1c40f]"> Sudah dikonfirmasi keuangan</label>
                    </div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Progres penagihan</h3></div>
                    <div class="sm:col-span-2">
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Penyelesaian</label>
                        <textarea name="penyelesaian" rows="3" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']">{{ old('penyelesaian') }}</textarea>
                    </div>
                </div>
                <p class="text-xs font-[Helvetica] font-bold text-[#66645f]" x-text="idPreviewText()"></p>
                @if($errors->any())
                <div class="border-2 border-black bg-[#d77a7a] px-3 py-2 text-sm font-['Times_New_Roman']">{{ $errors->first() }}</div>
                @endif
                <div class="flex gap-2"><button class="bg-[#fcc20f] text-black border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Simpan</button><button type="button" @click="closeAddModal()" class="bg-white border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Batal</button></div>
            </form>
        </div>
    </div>

    {{-- Edit Modal --}}
    <div x-cloak x-show="editingRecord" x-ref="editModalPanel" class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 px-4" @keydown.escape.window="closeEditModal()" @keydown.tab="trapModalFocus($event, 'editModalPanel')">
        <template x-if="editingRecord">
        <div @click.away="closeEditModal()" class="w-full max-w-4xl border-2 border-black bg-white p-5 shadow-[8px_8px_0_0_#000] max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4"><h2 class="font-[Helvetica] font-bold text-sm uppercase">Edit Dana Talangan</h2><button type="button" @click="closeEditModal()" class="text-lg font-bold">&times;</button></div>
            <form method="POST" :action="updateBaseUrl + '/' + editingRecord.id" class="space-y-4" data-conflict-form
                  @submit.prevent="$dispatch('oasis-submit-conflict', { form: $el })">
                @csrf @method('PUT')
                <input type="hidden" name="form_mode" value="edit">
                <input type="hidden" name="record_id" :value="editingRecord.id">
                <input type="hidden" name="expected_updated_at" :value="editingRecord.updated_at">
                <div x-data="crmPresence(@js(['enabled' => config('presence.enabled', true), 'heartbeatUrl' => route('presence.heartbeat'), 'indexUrl' => route('presence.index'), 'destroyUrl' => route('presence.destroy'), 'heartbeatSeconds' => config('presence.heartbeat_seconds', 25), 'pageKey' => 'dana-talangan', 'branchId' => null, 'recordType' => 'dana_talangan', 'recordId' => null, 'mode' => 'editing']))" x-init="updateContext({ branchId: editingRecord.branch_id, recordType: 'dana_talangan', recordId: editingRecord.id, mode: 'editing' })" x-show="others.length" :title="fullNames" class="border-2 border-black bg-[#eef1ff] px-3 py-2 text-xs"><span class="font-bold" x-text="summary"></span><span class="block text-[#8a4b08]">Perubahan terakhir akan diperiksa saat menyimpan.</span></div>
                                <input type="hidden" name="branch_id" :value="editingRecord.branch_id">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Unit</h3></div>
                    <div class="sm:col-span-2">
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Proyek</label>
                        <select name="project_name" x-model="editingRecord.project_name" @change="changeEditProject()" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white">
                            <option value="">— Pilih Proyek —</option>
                            <template x-for="group in groupedProjects()" :key="group.branch_id">
                                <optgroup :label="group.branch_name">
                                    <template x-for="project in group.projects" :key="project.id || project.name"><option :value="project.name" :selected="project.name === editingRecord.project_name" x-text="project.name"></option></template>
                                </optgroup>
                            </template>
                        </select>
                        <p x-show="editingRecord.project_name" x-text="'Cabang: ' + (branchNameForProject(editingRecord.project_name) || '-') + ' (terisi dari proyek)'" class="mt-1 text-xs font-[Helvetica] font-bold text-[#66645f]"></p>
                    </div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Kav</label><input type="text" name="kav" x-model="editingRecord.kav" :disabled="!editingRecord.project_name" :placeholder="!editingRecord.project_name ? 'Pilih proyek terlebih dahulu' : 'Ketik kode kavling, mis. A12'" list="edit-kav-list" maxlength="100" autocomplete="off" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white disabled:bg-gray-100"><datalist id="edit-kav-list"><template x-for="code in editKavlings" :key="code"><option :value="code"></option></template></datalist><p x-show="!editKavLoading && editingRecord.kav && !editKavlings.some(code => normalizeKav(code) === normalizeKav(editingRecord.kav))" class="mt-1 text-xs font-[Helvetica] font-bold text-[#b8860b]">Kavling baru untuk proyek ini — pastikan kodenya benar.</p></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Tanggal</label><div class="date-wrapper" data-accent="#f1c40f" style="position:relative"><div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0"><span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span></div><input type="date" name="tanggal" x-model="editingRecord.tanggal" required style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0"></div></div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Konsumen</h3></div>
                    <div class="sm:col-span-2"><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nama Konsumen</label><input name="nama_konsumen" x-model="editingRecord.nama_konsumen" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Pekerjaan</label><input name="pekerjaan" x-model="editingRecord.pekerjaan" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Umur</label><input type="number" name="umur" x-model="editingRecord.umur" min="0" max="150" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Kawin</label><select name="status_perkawinan" x-model="editingRecord.status_perkawinan_pilihan" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="">— Pilih —</option><option value="Belum kawin" :selected="editingRecord.status_perkawinan_pilihan === 'Belum kawin'">Belum kawin</option><option value="Kawin" :selected="editingRecord.status_perkawinan_pilihan === 'Kawin'">Kawin</option><option value="Cerai hidup" :selected="editingRecord.status_perkawinan_pilihan === 'Cerai hidup'">Cerai hidup</option><option value="Cerai mati" :selected="editingRecord.status_perkawinan_pilihan === 'Cerai mati'">Cerai mati</option></select></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Keterangan Status Kawin</label><input name="keterangan_status_kawin" x-model="editingRecord.keterangan_status_kawin" maxlength="60" placeholder="Opsional" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"></div>
                    <div class="flex items-center gap-2 pt-5"><label class="flex items-center gap-2 text-sm font-['Times_New_Roman']"><input type="hidden" name="pinjam_nama" value="0"><input type="checkbox" name="pinjam_nama" value="1" x-model="editingRecord.pinjam_nama" class="w-5 h-5 accent-[#f1c40f]"> Pinjam Nama</label></div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Komitmen</h3></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nominal</label><div class="relative"><span class="absolute left-3 top-1/2 -translate-y-1/2 font-[Helvetica] font-bold text-sm">Rp</span><input type="text" inputmode="numeric" autocomplete="off" placeholder="0" :value="formatRupiah(editingRecord.nominal)" @input="onNominalInput($event, 'edit')" class="w-full border-2 border-black pl-9 pr-3 py-2 text-sm font-['Times_New_Roman'] bg-white"></div><input type="hidden" name="nominal" x-model="editingRecord.nominal"></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">TGL Komitmen</label><div class="date-wrapper" data-accent="#f1c40f" style="position:relative"><div class="date-display w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between" tabindex="0"><span class="date-text">— Pilih Tanggal —</span><span class="date-arrow">▼</span></div><input type="date" name="tgl_komitmen" x-model="editingRecord.tgl_komitmen" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0"></div></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Marketing</label><input type="text" name="nama_marketing" x-model="editingRecord.nama_marketing" list="edit-marketing-list" autocomplete="off" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"><datalist id="edit-marketing-list"><template x-for="name in marketingSuggestionsFor('edit')" :key="name"><option :value="name"></option></template></datalist></div>
                    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Cicilan</label><select name="status" x-model="editingRecord.status" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white"><option value="belum_ditentukan" :selected="editingRecord.status === 'belum_ditentukan'">Belum Ditentukan</option><option value="sanggup" :selected="editingRecord.status === 'sanggup'">Sanggup</option><option value="tidak_sanggup" :selected="editingRecord.status === 'tidak_sanggup'">Tidak Sanggup</option><option value="lunas" :selected="editingRecord.status === 'lunas'">Lunas</option></select></div>
                    <div class="flex items-center gap-2 pt-5"><label class="flex items-center gap-2 text-sm font-['Times_New_Roman']"><input type="hidden" name="konfirmasi_keuangan" value="0"><input type="checkbox" name="konfirmasi_keuangan" value="1" x-model="editingRecord.konfirmasi_keuangan" class="w-5 h-5 accent-[#f1c40f]"> Sudah dikonfirmasi keuangan</label></div>

                    <div class="sm:col-span-2 border-t-2 border-black pt-3"><h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide">Progres penagihan</h3></div>
                    <div class="sm:col-span-2"><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Penyelesaian</label><textarea name="penyelesaian" x-model="editingRecord.penyelesaian" rows="3" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman']"></textarea></div>
                </div>
                <p class="text-xs font-[Helvetica] font-bold text-[#66645f]" x-text="editingRecord.id_transaksi ? 'ID transaksi: ' + editingRecord.id_transaksi : 'ID transaksi: —'"></p>
                @if($errors->any() && old('form_mode') === 'edit')
                <div class="border-2 border-black bg-[#d77a7a] px-3 py-2 text-sm font-['Times_New_Roman']">{{ $errors->first() }}</div>
                @endif
                <div class="flex gap-2"><button class="bg-[#fcc20f] text-black border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Simpan</button><button type="button" @click="closeEditModal()" class="bg-white border-2 border-black px-6 py-2 text-sm font-[Helvetica] font-bold">Batal</button></div>
            </form>
        </div>
        </template>
    </div>

    @if($canManage)
    <x-crm.bulk-bar
        destroy-route="{{ route('dana-talangan.bulk-destroy') }}"
        update-route="{{ route('dana-talangan.bulk-update') }}"
         :status-options="['belum_ditentukan' => 'Belum Ditentukan', 'sanggup' => 'Sanggup', 'tidak_sanggup' => 'Tidak Sanggup', 'lunas' => 'Lunas']"
        status-label="Status Cicilan"
        accent-color="#f1c40f"
         :params="request()->only(['branch_id', 'project_name', 'marketing', 'status', 'search', 'filter_mode', 'date_from', 'date_to', 'month_from', 'month_to'])" />
    @endif

<x-crm.detail-modal
    commentable-type="bridge-fund"
    title-key="nama_konsumen"
    notes-key="penyelesaian"
    creator-key="creator.name"
    :fields="[
        ['key' => 'kav', 'label' => 'Kav'],
        ['key' => 'project_name', 'label' => 'Proyek'],
        ['key' => 'tanggal', 'label' => 'Tanggal', 'type' => 'date'],
        ['key' => 'pinjam_nama', 'label' => 'Pinjam Nama', 'type' => 'boolean'],
        ['key' => 'pekerjaan', 'label' => 'Pekerjaan'],
        ['key' => 'status_perkawinan', 'label' => 'Status Kawin'],
        ['key' => 'umur', 'label' => 'Umur'],
         ['key' => 'nama_marketing', 'label' => 'Marketing', 'colspan' => 2],
         ['key' => 'tgl_komitmen', 'label' => 'TGL Komitmen', 'type' => 'date'],
         ['key' => 'nominal', 'label' => 'Nominal'],
         ['key' => 'konfirmasi_keuangan', 'label' => 'Konfirmasi Keuangan', 'type' => 'boolean'],
        ['key' => 'status', 'label' => 'Status Cicilan', 'type' => 'badge'],
    ]"
    status-colors='{"sanggup":"#9ab6c8","tidak_sanggup":"#d77a7a","lunas":"#b3bd95"}'
/>
</div>
<style>
.dana-table th.name-col,
.dana-table td.name-col {
    min-width: 220px;
    max-width: 220px;
}
.dana-table.frozen th.crm-select-col,
.dana-table.frozen td.crm-select-col {
    position: sticky;
    left: 0;
    background-clip: padding-box;
}
.dana-table.frozen th.crm-row-num,
.dana-table.frozen td.crm-row-num {
    position: sticky;
    left: 44px;
    background-clip: padding-box;
}
.dana-table.frozen th.name-col,
.dana-table.frozen td.name-col {
    position: sticky;
    left: 88px;
    box-shadow: 3px 0 0 #000;
    background-clip: padding-box;
}
.dana-table.frozen.no-select-col th.crm-row-num,
.dana-table.frozen.no-select-col td.crm-row-num {
    left: 0;
}
.dana-table.frozen.no-select-col th.name-col,
.dana-table.frozen.no-select-col td.name-col {
    left: 44px;
}
.dana-table.frozen thead th.crm-select-col { z-index: 15; }
.dana-table.frozen thead th.crm-row-num { z-index: 14; }
.dana-table.frozen thead th.name-col { z-index: 13; }
.dana-table.frozen tbody td.crm-select-col { z-index: 12; background: #fff; }
.dana-table.frozen tbody td.crm-row-num { z-index: 11; background: #fff; }
.dana-table.frozen tbody td.name-col { z-index: 10; background: #fff; }
.dana-table.frozen tbody tr:nth-child(even) td.crm-select-col,
.dana-table.frozen tbody tr:nth-child(even) td.crm-row-num,
.dana-table.frozen tbody tr:nth-child(even) td.name-col { background: #f9fafb; }
.dana-table.frozen tbody tr:hover td.crm-select-col,
.dana-table.frozen tbody tr:hover td.crm-row-num,
.dana-table.frozen tbody tr:hover td.name-col { background: #fef3c7; }
</style>
@endsection
