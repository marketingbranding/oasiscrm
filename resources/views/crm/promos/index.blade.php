@extends('layouts.crm')
@section('title', 'Master Promo - Oasis CRM')
@section('content')
<x-crm.page-header variant="canonical" eyebrow="Administrasi Sales" title="Master Promo" description="Promo proyek dibaca dari spreadsheet proyek; promo cabang dikelola di OASIS." />

<nav class="crm-tab-strip" aria-label="Jenis daftar promo">
    <a href="{{ route('promos.index', ['tab' => 'project']) }}" @if($tab === 'project') aria-current="page" @endif><span class="sm:hidden">Per proyek</span><span class="hidden sm:inline">Per proyek (dari spreadsheet)</span></a>
    <a href="{{ route('promos.index', ['tab' => 'branch']) }}" @if($tab === 'branch') aria-current="page" @endif><span class="sm:hidden">Per cabang</span><span class="hidden sm:inline">Per cabang (OASIS)</span></a>
</nav>

<section aria-labelledby="promo-project-title" @if($tab !== 'project') hidden @endif>
    <h2 id="promo-project-title" class="mb-2 text-base font-bold">Promo per proyek (hanya lihat)</h2>
    @if($projects->isEmpty())
        <x-crm.empty-state title="Belum ada proyek dengan spreadsheet aktif dalam akses Anda." description="Proyek yang belum punya spreadsheet aktif masih memakai promo per cabang pada tab Per cabang (OASIS)." />
    @else
        <form method="GET" action="{{ route('promos.index') }}"><input type="hidden" name="tab" value="project"><x-crm.toolbar>
            <x-crm.field label="Proyek" for="project-promo-project"><select id="project-promo-project" name="project_id" class="crm-control">@foreach($projects as $project)<option value="{{ $project->id }}" @selected($selectedProject?->id === $project->id)>{{ $project->project_name }} — {{ $project->branch?->name }}</option>@endforeach</select></x-crm.field>
            <label class="promo-show-all"><input type="checkbox" name="semua" value="1" @checked($showAllProjectPromos)> Tampilkan juga yang akan datang dan sudah berakhir</label>
            <x-crm.button type="submit" variant="secondary">Terapkan</x-crm.button>
        </x-crm.toolbar></form>

        <div class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
            <span class="font-bold">Terakhir diperbarui:</span>
            <span>{{ $projectSpreadsheet?->promo_synced_at?->format('d/m/Y H:i') ?? 'Belum pernah diperbarui' }}</span>
            @if(filled($projectSpreadsheet?->spreadsheet_id))
                <a href="https://docs.google.com/spreadsheets/d/{{ $projectSpreadsheet->spreadsheet_id }}/edit" target="_blank" rel="noopener noreferrer" class="font-bold text-[#0000ee] underline">Ubah di spreadsheet</a>
            @endif
        </div>

        @if(filled($projectSpreadsheet?->promo_sync_error))
            <x-crm.alert variant="warning" title="Sinkron promo perlu diperiksa" class="mb-3">{{ $projectSpreadsheet->promo_sync_error }}</x-crm.alert>
        @endif

        @if($projectPromos->isEmpty())
            <x-crm.empty-state title="Belum ada promo yang ditampilkan." description="Daftar dibaca dari tab Promo file spreadsheet proyek. Centang pilihan di atas untuk melihat promo yang belum atau sudah berakhir." />
        @else
            <div class="crm-table-scroll hidden md:block"><table class="crm-data-table"><thead><tr><th>Nama promo</th><th>Periode</th><th>Keterangan</th><th>Status</th></tr></thead><tbody>
            @foreach($projectPromos as $promo)
                <tr>
                    <td class="crm-cell-wrap"><span class="block font-bold">{{ $promo->name }}</span>@if(filled($promo->code))<span class="block font-mono text-xs">{{ $promo->code }}</span>@endif</td>
                    <td>{{ $promo->start_date?->format('d/m/Y') ?? 'Tanpa batas' }} – {{ $promo->end_date?->format('d/m/Y') ?? 'Tanpa batas' }}</td>
                    <td class="crm-cell-wrap">{{ $promo->description ?? '—' }}</td>
                    <td><x-crm.status-badge :variant="match($promo->statusOn()) { 'upcoming' => 'warning', 'expired' => 'inactive', default => 'success' }">{{ $promo->statusLabel() }}</x-crm.status-badge></td>
                </tr>
            @endforeach
            </tbody></table></div>

            <div class="space-y-2 md:hidden">
                @foreach($projectPromos as $promo)
                    <article class="border-2 border-black bg-white p-3">
                        <p class="break-words text-sm font-bold">{{ $promo->name }}</p>
                        @if(filled($promo->code))<p class="mt-1 break-words font-mono text-xs">{{ $promo->code }}</p>@endif
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs">
                            <span>{{ $promo->start_date?->format('d/m/Y') ?? 'Tanpa batas' }} – {{ $promo->end_date?->format('d/m/Y') ?? 'Tanpa batas' }}</span>
                            <x-crm.status-badge :variant="match($promo->statusOn()) { 'upcoming' => 'warning', 'expired' => 'inactive', default => 'success' }">{{ $promo->statusLabel() }}</x-crm.status-badge>
                        </div>
                        <p class="mt-2 whitespace-pre-line break-words text-sm">{{ $promo->description ?? '—' }}</p>
                    </article>
                @endforeach
            </div>
        @endif
        <p class="mt-2 text-xs">Daftar ini hanya dibaca dari spreadsheet proyek. Perubahan dilakukan pada tab Promo file proyek.</p>
    @endif
</section>

<section aria-labelledby="promo-branch-title" @if($tab !== 'branch') hidden @endif>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 id="promo-branch-title" class="text-base font-bold">Promo per cabang (OASIS)</h2>
        <div class="flex flex-wrap gap-2"><x-crm.button href="{{ route('promos.import.create') }}" variant="secondary">Impor TSV</x-crm.button><x-crm.button href="{{ route('promos.create') }}" variant="primary" accent="sales">Tambah Promo</x-crm.button></div>
    </div>
    <form method="GET" action="{{ route('promos.index') }}"><input type="hidden" name="tab" value="branch"><x-crm.toolbar>
        <x-crm.field label="Cari" for="promo-search"><input name="search" value="{{ request('search') }}" class="crm-control" placeholder="Nama atau kode"></x-crm.field>
        <x-crm.field label="Cabang" for="promo-branch"><select name="branch_id" class="crm-control"><option value="">Semua cabang</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch_id') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></x-crm.field>
        <x-crm.field label="Status" for="promo-status"><select name="status" class="crm-control"><option value="">Semua status</option><option value="active" @selected(request('status') === 'active')>Aktif</option><option value="inactive" @selected(request('status') === 'inactive')>Nonaktif</option></select></x-crm.field>
        <x-crm.field label="Masa berlaku" for="promo-validity"><select name="validity" class="crm-control"><option value="">Semua periode</option><option value="current" @selected(request('validity') === 'current')>Berlaku</option><option value="upcoming" @selected(request('validity') === 'upcoming')>Akan datang</option><option value="expired" @selected(request('validity') === 'expired')>Berakhir</option></select></x-crm.field>
        <x-crm.button type="submit" variant="secondary">Terapkan</x-crm.button><x-crm.button href="{{ route('promos.index', ['tab' => 'branch']) }}" variant="text">Hapus semua filter</x-crm.button>
    </x-crm.toolbar></form>
    <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Cabang</th><th>Kode</th><th>Nama</th><th>Periode</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
    @forelse($promos as $promo)<tr><td>{{ $promo->branch?->name ?? 'Global legacy' }}</td><td class="font-mono">{{ $promo->code }}</td><td class="crm-cell-wrap" title="{{ $promo->description }}">{{ $promo->name }}</td><td>{{ $promo->start_date?->format('d/m/Y') ?? 'Tanpa batas' }} – {{ $promo->end_date?->format('d/m/Y') ?? 'Tanpa batas' }}</td><td><x-crm.status-badge :variant="$promo->is_active ? 'success' : 'inactive'">{{ $promo->is_active ? 'AKTIF' : 'NONAKTIF' }}</x-crm.status-badge></td><td><a href="{{ route('promos.edit', $promo) }}" class="font-bold text-[#0000ee] underline">Edit</a> <form method="POST" action="{{ route('promos.toggle', $promo) }}" class="inline">@csrf @method('PATCH')<button class="font-bold text-[#0000ee] underline">{{ $promo->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form></td></tr>
    @empty<tr><td colspan="6"><x-crm.empty-state title="Promo tidak ditemukan." description="Ubah filter atau tambahkan promo cabang." /></td></tr>@endforelse
    </tbody></table></div><div class="mt-3">{{ $promos->links() }}</div>
</section>
@endsection
