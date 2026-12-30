@extends('layouts.crm')

@section('title', 'Pengaturan Aturan')

@section('content')
<div class="crm-page">
    <x-crm.page-header
        variant="canonical"
        eyebrow="Administrasi sistem"
        title="Pengaturan Aturan"
        description="Aturan runtime dan feature flag PRD v3. Perubahan berlaku tanpa deploy dan tercatat di log aktivitas."
    />

    <form method="POST" action="{{ route('admin.app-settings.update') }}" class="space-y-5">
        @csrf
        @method('PUT')

        @foreach(collect($definitions)->reject(fn (array $definition): bool => ($definition['group'] ?? null) === 'target_lead')->groupBy('group') as $group => $items)
            <x-crm.card variant="emphasis" padding="lg">
                <x-slot:header>
                    <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">{{ str_replace('_', ' ', $group) }}</h2>
                </x-slot:header>
                <div class="grid gap-5 md:grid-cols-2">
                    @foreach($items as $key => $definition)
                        @php
                            $settingKey = $definition['key'];
                            $inputId = 'setting-'.str_replace('.', '-', $settingKey);
                            $inputKey = str_replace('.', '__', $settingKey);
                            $oldKey = 'settings.'.$inputKey;
                        @endphp
                        <x-crm.field
                            :label="$definition['label']"
                            :for="$inputId"
                            :hint="$definition['description'].' Bawaan: '.(is_bool($definition['default']) ? ($definition['default'] ? 'Aktif' : 'Mati') : ($definition['type'] === 'scoped_feature_flag' ? 'Mati' : (is_array($definition['default']) ? implode(', ', $definition['default']) : $definition['default'])))"
                            :error="$errors->first($oldKey)"
                        >
                            @if(($definition['readonly'] ?? false) === true)
                                <input
                                    id="{{ $inputId }}"
                                    type="text"
                                    value="{{ old($oldKey, $definition['value']) }}"
                                    readonly
                                    class="crm-control"
                                >
                            @elseif($definition['type'] === 'scoped_feature_flag')
                                <select id="{{ $inputId }}-mode" name="settings[{{ $inputKey }}__mode]" class="crm-control">
                                    @foreach(['off' => 'Mati', 'branches' => 'Cabang tertentu', 'all' => 'Semua cabang'] as $mode => $label)
                                        <option value="{{ $mode }}" @selected(($definition['value']['mode'] ?? 'off') === $mode)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <label class="mt-2 block text-xs font-bold" for="{{ $inputId }}-branches">Cabang rollout</label>
                                <select id="{{ $inputId }}-branches" name="settings[{{ $inputKey }}__branch_ids][]" class="crm-control" multiple>
                                    @foreach(\App\Models\Branch::query()->where('is_active', true)->orderBy('name')->get() as $branch)
                                        <option value="{{ $branch->id }}" @selected(in_array($branch->id, $definition['value']['branch_ids'] ?? [], true))>{{ $branch->name }}</option>
                                    @endforeach
                                </select>
                            @elseif($definition['type'] === 'boolean')
                                <select id="{{ $inputId }}" name="settings[{{ $inputKey }}]" class="crm-control">
                                    <option value="0" @selected(old($oldKey, $definition['value']) === false || old($oldKey, $definition['value']) === '0')>Mati</option>
                                    <option value="1" @selected(old($oldKey, $definition['value']) === true || old($oldKey, $definition['value']) === '1')>Aktif</option>
                                </select>
                            @elseif($definition['type'] === 'list')
                                <textarea id="{{ $inputId }}" name="settings[{{ $inputKey }}]" rows="5" class="crm-control">{{ old($oldKey, implode("\n", $definition['value'])) }}</textarea>
                            @else
                                <input
                                    id="{{ $inputId }}"
                                    name="settings[{{ $inputKey }}]"
                                    type="{{ $definition['type'] === 'integer' ? 'number' : 'text' }}"
                                    value="{{ old($oldKey, $definition['value']) }}"
                                    @if($definition['type'] === 'integer') min="{{ $definition['min'] ?? 1 }}" @endif
                                    class="crm-control"
                                >
                            @endif
                        </x-crm.field>
                    @endforeach
                </div>
            </x-crm.card>
        @endforeach

        <div class="flex justify-end">
            <x-crm.button type="submit" variant="primary" accent="administration">Simpan pengaturan</x-crm.button>
        </div>
    </form>

    @php
        $defaultInhouse = $definitions['sales_target.default_inhouse']['value'] ?? null;
        $defaultOjt = $definitions['sales_target.default_ojt']['value'] ?? null;
        $currentMonth = now(config('app.timezone'))->startOfMonth();
        $isCurrentMonth = $targetMonth->isSameMonth($currentMonth);
        $targetMonthLabel = $targetMonth->locale('id')->translatedFormat('F Y');
    @endphp

    <section id="target-lead" class="scroll-mt-24">
        <x-crm.card variant="emphasis" padding="lg">
            <x-slot:header>
                <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">Target lead bulanan</h2>
            </x-slot:header>

            <div class="space-y-6">
                {{-- 1. Target bawaan --}}
                <form method="POST" action="{{ route('admin.app-settings.targets.defaults') }}" class="space-y-3">
                    @csrf
                    <h3 class="text-xs font-bold uppercase tracking-wide">1. Target bawaan per kategori</h3>
                    <div class="grid gap-4 md:grid-cols-2">
                        <label class="grid gap-1 text-xs font-bold uppercase" for="target-default-inhouse">Inhouse
                            <input id="target-default-inhouse" type="number" min="1" name="default_inhouse" value="{{ old('default_inhouse', $defaultInhouse) }}" placeholder="Belum diatur" class="crm-control">
                            @error('default_inhouse')<span class="text-xs font-bold normal-case text-red-700">{{ $message }}</span>@enderror
                        </label>
                        <label class="grid gap-1 text-xs font-bold uppercase" for="target-default-ojt">OJT
                            <input id="target-default-ojt" type="number" min="1" name="default_ojt" value="{{ old('default_ojt', $defaultOjt) }}" placeholder="Belum diatur" class="crm-control">
                            @error('default_ojt')<span class="text-xs font-bold normal-case text-red-700">{{ $message }}</span>@enderror
                        </label>
                    </div>
                    <p class="text-sm text-gray-700">Sales &lsquo;Belum ditentukan&rsquo; tidak diberi target. Lengkapi kategorinya di <a class="font-bold underline" href="{{ route('admin-users.index', ['sales_category' => 'unclassified']) }}">Manajemen Pengguna</a>.</p>
                    <x-crm.button type="submit" variant="secondary" accent="administration">Simpan bawaan</x-crm.button>
                </form>

                {{-- 2. Terapkan ke bulan --}}
                <div class="space-y-3 border-t-2 border-black/10 pt-5">
                    <h3 class="text-xs font-bold uppercase tracking-wide">2. Terapkan ke bulan</h3>
                    <div class="flex flex-wrap items-end gap-2">
                        <a class="border-2 border-black bg-white px-3 py-2 text-sm font-bold" href="{{ route('admin.app-settings.index', ['month' => $currentMonth->format('Y-m')]) }}#target-lead">Bulan ini</a>
                        <a class="border-2 border-black bg-white px-3 py-2 text-sm font-bold" href="{{ route('admin.app-settings.index', ['month' => $currentMonth->addMonthNoOverflow()->format('Y-m')]) }}#target-lead">Bulan depan</a>
                        <form method="GET" action="{{ route('admin.app-settings.index') }}" class="flex items-end gap-2">
                            <div>
                                <label class="mb-1 block text-xs font-bold uppercase" for="target-month-input">Bulan lain</label>
                                <div class="month-wrapper" data-accent="#fcc20f" style="position:relative">
                                    <div class="month-display flex w-48 cursor-pointer select-none items-center justify-between border-2 border-black bg-white px-3 py-2 text-sm" tabindex="0" role="button" aria-haspopup="dialog" aria-expanded="false" aria-label="Pilih bulan"><span class="month-text">— Pilih Bulan —</span><span class="month-arrow">▼</span></div>
                                    <input id="target-month-input" type="month" name="month" value="{{ $targetMonth->format('Y-m') }}" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                                </div>
                            </div>
                            <x-crm.button type="submit" variant="secondary">Tampilkan</x-crm.button>
                        </form>
                    </div>

                    @if($targetPreview['existing_targets'] > 0)
                        <p class="text-sm font-bold">{{ $targetPreview['existing_targets'] }} sales sudah punya target {{ $isCurrentMonth ? 'bulan ini' : 'untuk '.$targetMonthLabel }}; akan diperbarui.</p>
                    @else
                        <p class="text-sm font-bold">Belum ada target untuk {{ $isCurrentMonth ? 'bulan ini' : $targetMonthLabel }}.</p>
                    @endif

                    <div class="grid gap-3 md:grid-cols-3">
                        <div class="border-2 border-black bg-white p-3 text-sm">
                            <strong class="block">Inhouse</strong>
                            <span>{{ $targetPreview['inhouse'] }} sales &times; {{ $defaultInhouse ?? '—' }}</span>
                            <span class="block text-xs text-gray-700">{{ $targetPreview['inhouse_overrides'] }} pengecualian tidak ditimpa</span>
                        </div>
                        <div class="border-2 border-black bg-white p-3 text-sm">
                            <strong class="block">OJT</strong>
                            <span>{{ $targetPreview['ojt'] }} sales &times; {{ $defaultOjt ?? '—' }}</span>
                            <span class="block text-xs text-gray-700">{{ $targetPreview['ojt_overrides'] }} pengecualian tidak ditimpa</span>
                        </div>
                        <div class="border-2 border-black p-3 text-sm" style="background:#fbe4e1">
                            <strong class="block">Belum ditentukan</strong>
                            <span>{{ $targetPreview['skipped_unclassified'] }} sales &middot; tidak diberi target</span>
                        </div>
                    </div>

                    <form id="target-apply-form" method="POST" action="{{ route('admin.app-settings.targets.apply') }}">
                        @csrf
                        <input type="hidden" name="month" value="{{ $targetMonth->format('Y-m') }}">
                        <x-crm.button type="button" variant="primary" accent="sales" @click="$dispatch('oasis:modal-open', { name: 'target-apply-confirm', trigger: $el })">Terapkan ke {{ $targetMonthLabel }}</x-crm.button>
                        @error('month')<span class="ml-2 text-xs font-bold text-red-700">{{ $message }}</span>@enderror
                    </form>
                    <x-crm.modal name="target-apply-confirm" title="Terapkan target ke {{ $targetMonthLabel }}" description="Konfirmasi penerapan target bawaan per kategori.">
                        <p class="text-sm">Target bawaan diterapkan ke <strong>{{ $targetPreview['written'] }} sales</strong> untuk <strong>{{ $targetMonthLabel }}</strong>. Pengecualian per sales tidak ditimpa.</p>
                        <x-slot:footer>
                            <x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'target-apply-confirm' })">Batal</x-crm.button>
                            <x-crm.button type="submit" form="target-apply-form" variant="primary" accent="sales">Terapkan ke {{ $targetMonthLabel }}</x-crm.button>
                        </x-slot:footer>
                    </x-crm.modal>
                </div>

                {{-- 3. Pengecualian --}}
                <div class="space-y-3 border-t-2 border-black/10 pt-5">
                    <h3 class="text-xs font-bold uppercase tracking-wide">3. Pengecualian untuk {{ $targetMonthLabel }}</h3>
                    <div class="crm-table-scroll">
                        <table class="crm-data-table min-w-[720px]">
                            <thead><tr><th>Sales</th><th>Cabang &middot; Kategori</th><th>Bawaan</th><th>Target</th><th>Aksi</th></tr></thead>
                            <tbody>
                                @forelse($targetOverrides as $override)
                                    <tr>
                                        <td class="font-bold">{{ $override->sales?->name ?? '-' }}</td>
                                        <td>{{ $override->sales?->branch?->name ?? '-' }} &middot; {{ $override->sales?->sales_category?->label() ?? 'Belum Ditentukan' }}</td>
                                        <td class="text-gray-500">{{ $override->sales ? ($targetCategoryDefault($override->sales) ?? 'Belum diatur') : 'Belum diatur' }}</td>
                                        <td>
                                            <form method="POST" action="{{ route('admin.app-settings.targets.override-store') }}" class="flex items-end gap-2">
                                                @csrf
                                                <input type="hidden" name="sales_user_id" value="{{ $override->sales_user_id }}">
                                                <input type="hidden" name="month" value="{{ $targetMonth->format('Y-m') }}">
                                                <label class="sr-only" for="override-target-{{ $override->sales_user_id }}">Target {{ $override->sales?->name }}</label>
                                                <input id="override-target-{{ $override->sales_user_id }}" type="number" min="1" name="target_leads" value="{{ $override->lead_target ?? $override->target_leads }}" class="w-24 border-2 border-black bg-white px-2 py-2" required>
                                                <x-crm.button type="submit" variant="secondary" size="sm">Simpan</x-crm.button>
                                            </form>
                                        </td>
                                        <td>
                                            <form method="POST" action="{{ route('admin.app-settings.targets.override-clear') }}">
                                                @csrf
                                                <input type="hidden" name="sales_user_id" value="{{ $override->sales_user_id }}">
                                                <input type="hidden" name="month" value="{{ $targetMonth->format('Y-m') }}">
                                                <x-crm.button type="submit" variant="secondary" size="sm">Kembalikan ke bawaan</x-crm.button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5">Belum ada pengecualian untuk bulan ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <form method="POST" action="{{ route('admin.app-settings.targets.override-store') }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <input type="hidden" name="month" value="{{ $targetMonth->format('Y-m') }}">
                        <label class="grid gap-1 text-xs font-bold uppercase">Sales
                            <select name="sales_user_id" class="border-2 border-black bg-white px-2 py-2 text-sm" required>
                                <option value="">Pilih sales</option>
                                @foreach($targetSalesUsers as $salesUser)
                                    <option value="{{ $salesUser->id }}">{{ $salesUser->name }} &middot; {{ $salesUser->branch?->name ?? '-' }} &middot; {{ $salesUser->sales_category?->label() ?? 'Belum Ditentukan' }}</option>
                                @endforeach
                            </select>
                            @error('sales_user_id')<span class="text-xs font-bold normal-case text-red-700">{{ $message }}</span>@enderror
                        </label>
                        <label class="grid gap-1 text-xs font-bold uppercase">Target
                            <input type="number" min="1" name="target_leads" value="{{ old('target_leads') }}" class="w-28 border-2 border-black bg-white px-2 py-2" required>
                            @error('target_leads')<span class="text-xs font-bold normal-case text-red-700">{{ $message }}</span>@enderror
                        </label>
                        <x-crm.button type="submit" variant="primary" accent="sales" size="sm">+ Tambah pengecualian</x-crm.button>
                    </form>
                </div>
            </div>
        </x-crm.card>
    </section>
</div>
@endsection
