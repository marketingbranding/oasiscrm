@extends('layouts.crm')

@section('title', 'Titik Lokasi Absen')

@section('content')
<div class="crm-page space-y-5">
    <x-crm.page-header
        variant="canonical"
        eyebrow="Administrasi"
        title="Titik Lokasi Absen"
        description="Kelola titik kantor dan proyek untuk kebutuhan absen OJT. Fitur absen, kamera, dan GPS Sales belum termasuk di halaman ini."
    />

    <x-crm.card variant="emphasis" padding="lg">
        <x-slot:header>
            <div>
                <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">Belum punya titik lokasi</h2>
                <p class="mt-1 text-xs text-[#66645f]">Daftar ini membantu menemukan cabang dan proyek aktif yang belum dikaitkan dengan titik mana pun.</p>
            </div>
        </x-slot:header>
        <div class="grid gap-4 md:grid-cols-2">
            <div>
                <h3 class="text-xs font-bold uppercase tracking-wide">Cabang belum punya titik</h3>
                <div class="mt-2 flex flex-wrap gap-2">
                    @forelse($branchesWithoutPoint as $branch)
                        <span class="border border-black bg-white px-2 py-1 text-xs">{{ $branch->name }}</span>
                    @empty
                        <span class="text-xs text-[#66645f]">Semua cabang aktif sudah memiliki titik.</span>
                    @endforelse
                </div>
            </div>
            <div>
                <h3 class="text-xs font-bold uppercase tracking-wide">Proyek belum punya titik</h3>
                <div class="mt-2 flex flex-wrap gap-2">
                    @forelse($projectsWithoutPoint as $project)
                        <span class="border border-black bg-white px-2 py-1 text-xs">{{ $project->project_name }}</span>
                    @empty
                        <span class="text-xs text-[#66645f]">Semua proyek aktif sudah memiliki titik.</span>
                    @endforelse
                </div>
            </div>
        </div>
    </x-crm.card>

    @php
        $isEditing = $editing !== null;
        $formAction = $isEditing ? route('admin.location-points.update', $editing) : route('admin.location-points.store');
        $locationInput = old('location_input', $formData['location_input'] ?? ($editing?->maps_url ?? ($editing ? $editing->latitude.', '.$editing->longitude : '')));
    @endphp

    <x-crm.card variant="emphasis" padding="lg">
        <x-slot:header>
            <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">{{ $isEditing ? 'Ubah titik lokasi' : 'Tambah titik lokasi' }}</h2>
        </x-slot:header>
        <form method="POST" action="{{ $formAction }}" class="space-y-5">
            @csrf
            @if($isEditing)
                @method('PUT')
                <input type="hidden" name="location_point_id" value="{{ $editing->id }}">
            @endif
            <div class="grid gap-5 md:grid-cols-2">
                <x-crm.field label="Nama titik" for="location-point-name" :error="$errors->first('name')">
                    <input id="location-point-name" name="name" type="text" value="{{ old('name', $formData['name'] ?? $editing?->name) }}" class="crm-control" required maxlength="160" placeholder="Contoh: Kantor KC Malang">
                </x-crm.field>
                <x-crm.field label="Radius absen (meter)" for="location-point-radius" hint="Bawaan 150 meter. Rentang 30–1.000 meter." :error="$errors->first('radius_meter')">
                    <input id="location-point-radius" name="radius_meter" type="number" min="30" max="1000" value="{{ old('radius_meter', $formData['radius_meter'] ?? $editing?->radius_meter ?? 150) }}" class="crm-control" required>
                </x-crm.field>
            </div>

            <x-crm.field label="Isian lokasi" for="location-point-input" hint="Masukkan lat, lng atau tautan Google Maps panjang, maps.app.goo.gl, atau goo.gl/maps. URL pendek akan diikuti redirect secara aman." :error="$errors->first('location_input') ?: $previewError">
                <textarea id="location-point-input" name="location_input" rows="3" class="crm-control" required maxlength="2048" placeholder="-7.983908, 112.621391 atau https://maps.app.goo.gl/...">{{ $locationInput }}</textarea>
            </x-crm.field>

            <div class="flex flex-wrap gap-2">
                <button type="submit" formaction="{{ route('admin.location-points.preview') }}" formmethod="POST" class="crm-button crm-button--secondary">
                    Baca lokasi
                </button>
                @if($preview)
                    <a href="https://www.google.com/maps/search/{{ $preview['latitude'] }},{{ $preview['longitude'] }}" target="_blank" rel="noopener noreferrer" class="crm-button crm-button--secondary">Cek di peta</a>
                @endif
            </div>

            @if($preview)
                <div class="border-2 border-black bg-white p-3" role="status">
                    <p class="text-xs font-bold uppercase tracking-wide">Koordinat hasil baca</p>
                    <p class="mt-1 font-[Helvetica] text-lg font-bold">{{ number_format($preview['latitude'], 7, '.', '') }}, {{ number_format($preview['longitude'], 7, '.', '') }}</p>
                    <p class="mt-1 text-xs text-[#66645f]">Sumber: {{ $preview['source'] === 'map_center' ? 'pusat layar Maps' : $preview['source'] }}</p>
                    @if($preview['warning'])
                        <p class="mt-2 border-l-4 border-[#c58a00] bg-[#fff7d6] px-2 py-1 text-sm">{{ $preview['message'] }}</p>
                    @else
                        <p class="mt-2 text-sm text-[#245b35]">Koordinat berada di wilayah Indonesia. Periksa kembali titik sebelum menyimpan.</p>
                    @endif
                </div>
            @endif

            <div class="grid gap-5 md:grid-cols-2">
                <fieldset>
                    <legend class="mb-2 text-sm font-bold">Kantor cabang</legend>
                    <p class="mb-2 text-xs text-[#66645f]">Relasi kantor terpisah dari relasi proyek. Pilih satu atau beberapa cabang.</p>
                    <div class="max-h-56 space-y-2 overflow-y-auto border-2 border-black bg-white p-3">
                        @forelse($branches as $branch)
                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox" name="branch_ids[]" value="{{ $branch->id }}" @checked(in_array($branch->id, $selectedBranchIds, true)) class="mt-1 size-4">
                                <span>{{ $branch->name }}</span>
                            </label>
                        @empty
                            <span class="text-xs text-[#66645f]">Belum ada cabang aktif.</span>
                        @endforelse
                    </div>
                </fieldset>
                <fieldset>
                    <legend class="mb-2 text-sm font-bold">Proyek</legend>
                    <p class="mb-2 text-xs text-[#66645f]">Relasi proyek terpisah dari kantor cabang. Satu proyek dapat berbagi titik dengan proyek lain.</p>
                    <div class="max-h-56 space-y-2 overflow-y-auto border-2 border-black bg-white p-3">
                        @forelse($projects as $project)
                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox" name="project_ids[]" value="{{ $project->id }}" @checked(in_array($project->id, $selectedProjectIds, true)) class="mt-1 size-4">
                                <span>{{ $project->project_name }}</span>
                            </label>
                        @empty
                            <span class="text-xs text-[#66645f]">Belum ada proyek aktif.</span>
                        @endforelse
                    </div>
                </fieldset>
            </div>

            <div class="flex flex-wrap justify-end gap-2">
                @if($isEditing)
                    <a href="{{ route('admin.location-points.index') }}" class="crm-button crm-button--secondary">Batal</a>
                @endif
                <x-crm.button type="submit" variant="primary" accent="administration">{{ $isEditing ? 'Simpan perubahan' : 'Simpan titik lokasi' }}</x-crm.button>
            </div>
        </form>
    </x-crm.card>

    <x-crm.card padding="lg">
        <x-slot:header>
            <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">Daftar titik lokasi</h2>
        </x-slot:header>
        <div class="crm-table-scroll">
            <table class="crm-data-table">
                <thead>
                    <tr><th>Nama</th><th>Cabang (kantor)</th><th>Proyek</th><th>Koordinat</th><th>Radius</th><th>Status</th><th>Tautan peta</th><th>Aksi</th></tr>
                </thead>
                <tbody>
                    @forelse($points as $point)
                        <tr>
                            <td class="font-bold">{{ $point->name }}</td>
                            <td>{{ $point->branches->pluck('name')->join(', ') ?: '—' }}</td>
                            <td>{{ $point->projects->pluck('project_name')->join(', ') ?: '—' }}</td>
                            <td class="whitespace-nowrap">{{ $point->latitude }}, {{ $point->longitude }}</td>
                            <td class="whitespace-nowrap">{{ number_format($point->radius_meter) }} m</td>
                            <td><span class="border border-black px-2 py-1 text-xs font-bold">{{ $point->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                            <td>
                                @if($point->maps_url)
                                    <a href="{{ $point->maps_url }}" target="_blank" rel="noopener noreferrer" class="font-bold underline">Buka Maps</a>
                                @else
                                    <a href="https://www.google.com/maps/search/{{ $point->latitude }},{{ $point->longitude }}" target="_blank" rel="noopener noreferrer" class="font-bold underline">Cek di peta</a>
                                @endif
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-2">
                                    <a href="{{ route('admin.location-points.index', ['edit' => $point->id]) }}" class="font-bold underline">Ubah</a>
                                    <form method="POST" action="{{ route('admin.location-points.toggle', $point) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="font-bold text-[#c0392b] underline">{{ $point->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8">Belum ada titik lokasi. Tambahkan titik pertama melalui formulir di atas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-crm.card>
</div>
@endsection
