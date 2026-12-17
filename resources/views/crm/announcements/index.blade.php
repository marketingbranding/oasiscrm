@extends('layouts.crm')

@section('title', 'Pengumuman')

@section('content')
@php
    $editing = $selected !== null;
    $initialRoles = old('target_roles', $selected?->target_roles ?? []);
    $editorConfig = [
        'title' => old('title', $selected?->title ?? ''),
        'body' => old('body', $selected?->body ?? ''),
        'roles' => $roles,
        'roleCounts' => $roleCounts,
        'selectedRoles' => array_values($initialRoles),
    ];
    $totalRecipients = $stats ? $stats['recipients']->count() : 0;
    $readCount = $stats ? $stats['read_count'] : 0;
@endphp

<div class="crm-page" x-data="announcementEditor(@js($editorConfig))">
    <x-crm.page-header
        variant="canonical"
        eyebrow="Administrasi"
        title="Pengumuman"
        description="Tulis pengumuman pop-up untuk peran tertentu dan pantau siapa yang sudah membacanya."
    />

    <div class="grid gap-4 lg:grid-cols-[280px_minmax(0,1fr)]">
        <aside class="crm-card crm-card--padding-md">
            <div class="mb-3 flex items-center justify-between gap-2">
                <h2 class="font-[Helvetica] text-xs font-bold uppercase tracking-wide">Daftar pengumuman</h2>
                <a class="crm-button crm-button--primary crm-button--sm" href="{{ route('admin.announcements.index') }}">+ Baru</a>
            </div>
            <div class="grid gap-2">
                @forelse($announcements as $announcement)
                    @php
                        $isActive = $selected?->id === $announcement->id;
                        $targetLabels = collect($announcement->target_roles ?? [])->map(fn ($slug) => $roles[$slug] ?? $slug)->join(', ');
                    @endphp
                    <a href="{{ route('admin.announcements.index', ['pilih' => $announcement->id]) }}"
                       class="block border-2 border-black p-3 {{ $isActive ? 'bg-[var(--oasis-yellow)]' : 'bg-white hover:bg-[#fff8dc]' }}">
                        <span class="block text-sm font-bold">{{ $announcement->title }}</span>
                        <span class="mt-1 block text-[11px] font-bold uppercase tracking-wide">
                            @if($announcement->isSent())
                                Terkirim / {{ $announcement->read_total }}/{{ $announcement->recipient_total }} sudah membaca
                            @else
                                Draf
                            @endif
                        </span>
                        <span class="mt-1 block text-[11px] text-gray-600">{{ $targetLabels ?: 'Belum ada penerima' }}</span>
                        <span class="block text-[11px] text-gray-600">
                            {{ ($announcement->sent_at ?? $announcement->updated_at)?->format('d/m/Y H:i') }}
                        </span>
                    </a>
                @empty
                    <p class="text-sm">Belum ada pengumuman.</p>
                @endforelse
            </div>
        </aside>

        <section class="min-w-0">
            <div class="mb-3 flex flex-wrap gap-0 border-2 border-black bg-white" role="tablist" aria-label="Bagian pengumuman">
                <button type="button" role="tab" :aria-selected="tab === 'isi'" @click="tab = 'isi'"
                        class="px-4 py-2 font-[Helvetica] text-xs font-bold uppercase tracking-wide"
                        :class="tab === 'isi' ? 'bg-black text-white' : 'bg-white text-black'">Isi pengumuman</button>
                <button type="button" role="tab" :aria-selected="tab === 'dibaca'" @click="tab = 'dibaca'"
                        class="px-4 py-2 font-[Helvetica] text-xs font-bold uppercase tracking-wide"
                        :class="tab === 'dibaca' ? 'bg-black text-white' : 'bg-white text-black'">
                    Sudah dibaca ({{ $readCount }}/{{ $totalRecipients }})
                </button>
            </div>

            <div x-show="tab === 'isi'" class="grid gap-4 xl:grid-cols-2">
                <x-crm.card padding="lg">
                    <form id="announcement-form" method="POST"
                          action="{{ $editing ? route('admin.announcements.update', $selected) : route('admin.announcements.store') }}">
                        @csrf
                        @if($editing)
                            @method('PUT')
                        @endif

                        <x-crm.field label="Judul" for="announcement-title" :error="$errors->first('title')" required>
                            <input id="announcement-title" name="title" type="text" maxlength="120" x-model="title"
                                   class="crm-control" required value="{{ old('title', $selected?->title) }}">
                        </x-crm.field>

                        <div class="mt-4">
                            <div class="mb-1 flex flex-wrap gap-1" aria-label="Format teks">
                                <button type="button" class="crm-button crm-button--secondary crm-button--sm" aria-label="Tebal" title="Tebal" @click="insert('bold')">Tebal</button>
                                <button type="button" class="crm-button crm-button--secondary crm-button--sm" aria-label="Daftar" title="Daftar" @click="insert('bullet')">Daftar</button>
                                <button type="button" class="crm-button crm-button--secondary crm-button--sm" aria-label="Nomor" title="Nomor" @click="insert('number')">Nomor</button>
                            </div>
                            <x-crm.field label="Isi pengumuman" for="announcement-body" :error="$errors->first('body')" required>
                                <textarea id="announcement-body" name="body" rows="10" x-ref="body" x-model="body"
                                          class="crm-control" required maxlength="5000">{{ old('body', $selected?->body) }}</textarea>
                            </x-crm.field>
                            <p class="crm-field-hint">Gunakan **tebal**, baris diawali "- " untuk daftar, atau "1. " untuk daftar bernomor.</p>
                        </div>

                        <fieldset class="mt-4">
                            <legend class="crm-field-label mb-2">Peran penerima</legend>
                            <div class="flex flex-wrap gap-2">
                                @foreach($roles as $slug => $label)
                                    <label class="flex cursor-pointer items-center gap-2 border-2 border-black bg-white px-2 py-1 text-xs"
                                           :class="selectedRoles.includes(@js($slug)) ? 'bg-[var(--oasis-yellow)]' : ''">
                                        <input type="checkbox" name="target_roles[]" value="{{ $slug }}" x-model="selectedRoles">
                                        <span>{{ $label }} ({{ $roleCounts[$slug] ?? 0 }})</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('target_roles')
                                <p class="crm-field-error mt-2">{{ $message }}</p>
                            @enderror
                            <p class="mt-2 text-xs">
                                Akan diterima <strong x-text="totalRecipients()"></strong> pengguna aktif:
                                <span x-text="recipientLabels() || 'belum ada peran dipilih'"></span>.
                            </p>
                        </fieldset>

                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            @if($editing)
                                <button type="button" class="crm-button crm-button--danger crm-button--md"
                                        @click="$dispatch('oasis:modal-open', { name: 'delete-announcement', trigger: $el })">Hapus</button>
                            @endif

                            @if(! $editing || ! $selected->isSent())
                                <x-crm.button type="submit" name="mode" value="draft" variant="secondary">Simpan draf</x-crm.button>
                                <button type="button" class="crm-button crm-button--primary crm-button--md"
                                        @click="$dispatch('oasis:modal-open', { name: 'send-announcement', trigger: $el })">Kirim pengumuman</button>
                            @else
                                <button type="button" class="crm-button crm-button--primary crm-button--md"
                                        @click="$dispatch('oasis:modal-open', { name: 'save-announcement', trigger: $el })">Simpan perubahan</button>
                            @endif
                        </div>
                    </form>
                </x-crm.card>

                <div>
                    <p class="mb-2 font-[Helvetica] text-xs font-bold uppercase tracking-wide">Pratinjau pop-up</p>
                    <div class="border-2 border-black bg-white shadow-lg">
                        <div class="flex items-center justify-between border-b-2 border-black bg-[var(--oasis-yellow)] px-4 py-2">
                            <span class="font-[Helvetica] text-xs font-bold uppercase tracking-[0.16em]">Pengumuman</span>
                        </div>
                        <div class="p-4">
                            <h2 class="font-[Helvetica] text-lg font-bold" x-text="title || 'Judul pengumuman'"></h2>
                            <p class="mt-1 text-xs text-gray-600">Dari {{ auth()->user()->name }} · {{ now()->format('d/m/Y H:i') }}</p>
                            <div class="announcement-body mt-4" x-html="render(body)"></div>
                            <div class="mt-6 flex justify-end">
                                <span class="crm-button crm-button--primary crm-button--md" aria-hidden="true">Saya mengerti</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div x-show="tab === 'dibaca'" x-cloak>
                @if($editing && $selected->isSent())
                    <x-crm.card padding="lg">
                        <div class="mb-4">
                            <div class="flex items-center justify-between">
                                <h2 class="font-[Helvetica] text-sm font-bold uppercase tracking-wide">Sudah dibaca ({{ $readCount }}/{{ $totalRecipients }})</h2>
                                <span class="text-xs font-bold">{{ $readCount }} dari {{ $totalRecipients }}</span>
                            </div>
                            <div class="mt-2 h-3 border-2 border-black bg-white" role="img" aria-label="Progres baca {{ $readCount }} dari {{ $totalRecipients }}">
                                <div class="h-full bg-[var(--oasis-yellow)]" style="width: {{ $totalRecipients > 0 ? round($readCount / $totalRecipients * 100) : 0 }}%"></div>
                            </div>
                        </div>

                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <h3 class="mb-2 font-[Helvetica] text-xs font-bold uppercase">Belum membaca ({{ $stats['unread']->count() }})</h3>
                                <div class="crm-table-scroll">
                                    <table class="crm-data-table">
                                        <thead><tr><th>Nama</th><th>Peran</th><th>Cabang</th></tr></thead>
                                        <tbody>
                                            @forelse($stats['unread'] as $user)
                                                <tr>
                                                    <td>{{ $user->name }}</td>
                                                    <td>{{ $user->role?->name ?? '-' }}</td>
                                                    <td>{{ $user->branch?->name ?? '-' }}</td>
                                                </tr>
                                            @empty
                                                <tr><td colspan="3">Semua penerima sudah membaca.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div>
                                <h3 class="mb-2 font-[Helvetica] text-xs font-bold uppercase">Sudah membaca ({{ $readCount }})</h3>
                                <div class="crm-table-scroll">
                                    <table class="crm-data-table">
                                        <thead><tr><th>Nama</th><th>Peran</th><th>Waktu</th></tr></thead>
                                        <tbody>
                                            @forelse($stats['read'] as $read)
                                                <tr>
                                                    <td>{{ $read->user?->name ?? '-' }}</td>
                                                    <td>{{ $read->user?->role?->name ?? '-' }}</td>
                                                    <td>{{ $read->read_at->format('d/m/Y H:i') }}</td>
                                                </tr>
                                            @empty
                                                <tr><td colspan="3">Belum ada yang membaca.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </x-crm.card>
                @else
                    <x-crm.card padding="lg">
                        <p class="text-sm">Statistik baca tersedia setelah pengumuman dikirim.</p>
                    </x-crm.card>
                @endif
            </div>
        </section>
    </div>

    <x-crm.modal name="send-announcement" title="Kirim pengumuman" size="sm">
        <p class="text-sm">Kirim ke <strong x-text="totalRecipients()"></strong> pengguna aktif (<span x-text="recipientLabels() || 'belum ada peran dipilih'"></span>)?</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'send-announcement' })">Batal</x-crm.button>
            <x-crm.button type="submit" form="announcement-form" name="mode" value="send">Kirim pengumuman</x-crm.button>
        </div>
    </x-crm.modal>

    <x-crm.modal name="save-announcement" title="Simpan perubahan pengumuman" description="Pilih apakah pengumuman yang sudah terkirim ditampilkan ulang." size="sm">
        <div class="grid gap-3">
            <div class="border-2 border-black p-3">
                <p class="text-sm font-bold">Simpan saja</p>
                <p class="text-xs">Perubahan disimpan tanpa menampilkan ulang pop-up.</p>
                <x-crm.button type="submit" form="announcement-form" name="mode" value="save" variant="secondary" class="mt-2">Simpan saja</x-crm.button>
            </div>
            <div class="border-2 border-black p-3">
                <p class="text-sm font-bold">Simpan dan tampilkan ulang</p>
                <p class="text-xs">Semua penerima akan melihat pop-up lagi, termasuk yang sudah membaca.</p>
                <x-crm.button type="submit" form="announcement-form" name="mode" value="reshow" class="mt-2">Simpan dan tampilkan ulang</x-crm.button>
            </div>
        </div>
    </x-crm.modal>

    @if($editing)
        <x-crm.modal name="delete-announcement" title="Hapus pengumuman" size="sm">
            <p class="text-sm">Pengumuman "{{ $selected->title }}" akan dihapus dan tidak tampil lagi. Lanjutkan?</p>
            <form method="POST" action="{{ route('admin.announcements.destroy', $selected) }}" class="mt-4 flex flex-wrap justify-end gap-2">
                @csrf
                @method('DELETE')
                <x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'delete-announcement' })">Batal</x-crm.button>
                <x-crm.button type="submit" variant="danger">Hapus pengumuman</x-crm.button>
            </form>
        </x-crm.modal>
    @endif
</div>
@endsection
