@extends('layouts.crm')

@section('title', 'Edit Dana Talangan - Oasis CRM')

@section('content')
    <x-crm.page-header
        variant="canonical"
        title="Edit Dana Talangan"
        eyebrow="Operasional"
        description="Perbarui data komitmen dana talangan. Perubahan memeriksa konflik agar riwayat tidak tertimpa."
    >
        <x-slot:actions>
            <x-crm.button href="{{ route('dana-talangan.index') }}" variant="secondary">Kembali</x-crm.button>
        </x-slot:actions>
    </x-crm.page-header>
    <x-crm.page-presence page-key="dana-talangan" :branch-id="$record->branch_id" record-type="dana_talangan" :record-id="$record->id" mode="editing" />

    <div class="crm-section bg-white">
        <div class="bg-black text-white px-4 py-2 font-[Helvetica] font-bold text-xs uppercase">
            Form Dana Talangan
        </div>
        <div class="p-4 sm:p-6">
            <form method="POST" action="{{ route('dana-talangan.update', ['dana_talangan' => $record->id]) }}" class="space-y-4" data-conflict-form x-data="{ submitting: false }" @submit="if (submitting) { $event.preventDefault() } else { submitting = true }">
                @csrf
                @method('PUT')
                <input type="hidden" name="expected_updated_at" value="{{ old('expected_updated_at', $record->updated_at?->copy()->utc()->format('Y-m-d H:i:s')) }}">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Tanggal</label>
                        <div class="date-wrapper" data-accent="#f1c40f" style="position:relative">
                            <div class="date-display w-full border-2 px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between border-black @error('tanggal') border-[#e91d2a] @enderror" tabindex="0">
                                <span class="date-text">— Pilih Tanggal —</span>
                                <span class="date-arrow">▼</span>
                            </div>
                            <div class="date-calendar" style="display:none;position:absolute;top:100%;left:0;z-index:9999;border:2px solid #000;background:#fff;width:280px">
                                <div class="cal-header" style="background:#000;color:#fff;display:flex;align-items:center;justify-content:space-between;padding:6px 10px;font-family:'Times New Roman';font-size:14px;font-weight:bold;user-select:none">
                                    <button class="cal-prev" type="button" style="background:none;border:none;color:#fff;cursor:pointer;font-size:14px;padding:2px 8px;font-family:'Times New Roman';font-weight:bold;line-height:1">◀</button>
                                    <span class="cal-title">Bulan Tahun</span>
                                    <button class="cal-next" type="button" style="background:none;border:none;color:#fff;cursor:pointer;font-size:14px;padding:2px 8px;font-family:'Times New Roman';font-weight:bold;line-height:1">▶</button>
                                </div>
                                <div class="cal-weekdays" style="display:grid;grid-template-columns:repeat(7,1fr);border-bottom:2px solid #000;font-family:'Times New Roman';font-size:11px;font-weight:bold;text-align:center;background:#f5f5f5;color:#000">
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Min</span>
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Sen</span>
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Sel</span>
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Rab</span>
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Kam</span>
                                    <span style="padding:5px 0;border-right:1px solid #ddd">Jum</span>
                                    <span style="padding:5px 0">Sab</span>
                                </div>
                                <div class="cal-grid" style="display:grid;grid-template-columns:repeat(7,1fr);font-family:'Times New Roman';font-size:13px"></div>
                            </div>
                            <input type="date" name="tanggal" value="{{ old('tanggal', $record->tanggal->format('Y-m-d')) }}" required
                                   style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                        </div>
                        @error('tanggal') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nama Konsumen</label>
                        <input type="text" name="nama_konsumen" value="{{ old('nama_konsumen', $record->nama_konsumen) }}" required
                               class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('nama_konsumen') border-[#e91d2a] @enderror">
                        @error('nama_konsumen') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if(isset($branches) && $branches->count() >= 1)
                <input type="hidden" name="branch_id" id="branch-hidden" value="{{ old('branch_id', $record->branch_id) }}">
                @endif

                <h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide border-t-2 border-black pt-3">Unit</h3>
                <div>
                    <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Proyek</label>
                    <div class="select-wrapper" data-accent="#f1c40f" style="position:relative">
                        <div class="select-display w-full border-2 px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between border-black" tabindex="0">
                            <span class="select-text">— Pilih Proyek —</span>
                            <span class="select-arrow">▼</span>
                        </div>
                        <div class="select-dropdown" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:9999;border:2px solid #000;background:#fff">
                            <input type="text" class="select-search" style="width:100%;border-bottom:2px solid #000;padding:6px 12px;font-size:13px;font-family:'Times New Roman';background:#f9fafb;outline:none;box-sizing:border-box" placeholder="Cari...">
                            <ul class="select-options" style="list-style:none;margin:0;padding:0;max-height:200px;overflow-y:auto">
                                @foreach($projects->groupBy('branch_id') as $branchId => $group)
                                    <li style="padding:6px 12px;font-size:11px;font-weight:bold;font-family:Helvetica;background:#f3f3f3;cursor:default">{{ $branches->firstWhere('id', $branchId)?->name ?? 'Cabang '.$branchId }}</li>
                                    @foreach($group as $p)
                                    <li data-value="{{ $p->project_name }}" data-branch="{{ $p->branch_id }}" style="padding:6px 12px;font-size:13px;font-family:'Times New Roman';cursor:pointer" class="select-li {{ old('project_name', $record->project_name) === $p->project_name ? 's-selected' : '' }}">{{ $p->project_name }}</li>
                                    @endforeach
                                @endforeach
                            </ul>
                        </div>
                        <select name="project_name" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                            <option value="">— Pilih Proyek —</option>
                            @foreach($projects->groupBy('branch_id') as $branchId => $group)
                                <optgroup label="{{ $branches->firstWhere('id', $branchId)?->name ?? 'Cabang '.$branchId }}">
                                @foreach($group as $p)
                                <option value="{{ $p->project_name }}" data-branch="{{ $p->branch_id }}" {{ old('project_name', $record->project_name) === $p->project_name ? 'selected' : '' }}>{{ $p->project_name }}</option>
                                @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                    @error('project_name') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    <p id="project-branch-text" class="mt-1 text-xs font-[Helvetica] font-bold text-[#66645f]" hidden></p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Kav</label>
                        <input type="text" name="kav" id="kav-input" list="kav-list" value="{{ old('kav', $record->kav) }}" maxlength="100" autocomplete="off" placeholder="Pilih proyek terlebih dahulu" disabled class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white disabled:bg-gray-100 @error('kav') border-[#e91d2a] @enderror">
                        <datalist id="kav-list"></datalist>
                        <p id="kav-warning" hidden class="mt-1 text-xs font-[Helvetica] font-bold text-[#b8860b]">Kavling baru untuk proyek ini — pastikan kodenya benar.</p>
                        @error('kav') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Pinjam Nama</label>
                        <select name="pinjam_nama" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none">
                            <option value="0" {{ old('pinjam_nama', $record->pinjam_nama) ? '' : 'selected' }}>TIDAK</option>
                            <option value="1" {{ old('pinjam_nama', $record->pinjam_nama) ? 'selected' : '' }}>YA</option>
                        </select>
                    </div>

                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Umur</label>
                        <input type="number" name="umur" value="{{ old('umur', $record->umur) }}" min="0" max="150"
                               class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('umur') border-[#e91d2a] @enderror">
                        @error('umur') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>
                </div>

                <h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide border-t-2 border-black pt-3">Konsumen</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Pekerjaan</label>
                        <input type="text" name="pekerjaan" value="{{ old('pekerjaan', $record->pekerjaan) }}"
                               class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('pekerjaan') border-[#e91d2a] @enderror">
                        @error('pekerjaan') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>

                    @php
                        $statusKawinValue = trim((string) old('status_perkawinan', $record->status_perkawinan));
                        $statusKawinPilihan = '';
                        $statusKawinKeterangan = (string) old('keterangan_status_kawin', '');
                        foreach (['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'] as $statusKawinOption) {
                            if ($statusKawinValue === $statusKawinOption) {
                                $statusKawinPilihan = $statusKawinOption;
                                $statusKawinKeterangan = $statusKawinKeterangan !== '' ? $statusKawinKeterangan : '';
                            } elseif (preg_match('/^'.preg_quote($statusKawinOption, '/').' \((.*)\)$/s', $statusKawinValue, $statusKawinMatches)) {
                                $statusKawinPilihan = $statusKawinOption;
                                $statusKawinKeterangan = $statusKawinKeterangan !== '' ? $statusKawinKeterangan : $statusKawinMatches[1];
                            }
                        }
                        if ($statusKawinPilihan === '' && $statusKawinKeterangan === '') {
                            $statusKawinKeterangan = $statusKawinValue;
                        }
                    @endphp
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Kawin</label>
                        <select name="status_perkawinan" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('status_perkawinan') border-[#e91d2a] @enderror">
                            <option value="">— Pilih —</option>
                            @foreach(['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'] as $statusKawinOption)
                                <option value="{{ $statusKawinOption }}" {{ $statusKawinPilihan === $statusKawinOption ? 'selected' : '' }}>{{ $statusKawinOption }}</option>
                            @endforeach
                        </select>
                        @error('status_perkawinan') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Keterangan Status Kawin</label>
                        <input type="text" name="keterangan_status_kawin" value="{{ $statusKawinKeterangan }}" maxlength="60" placeholder="Opsional"
                               class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('keterangan_status_kawin') border-[#e91d2a] @enderror">
                        @error('keterangan_status_kawin') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>
                </div>

                <h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide border-t-2 border-black pt-3">Komitmen</h3>
                <div>
                    <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nama Marketing</label>
                    <input type="text" name="nama_marketing" list="marketing-list" autocomplete="off" value="{{ old('nama_marketing', $record->nama_marketing) }}"
                           class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('nama_marketing') border-[#e91d2a] @enderror">
                    <datalist id="marketing-list"></datalist>
                    @error('nama_marketing') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">TGL Komitmen</label>
                    <div class="date-wrapper" data-accent="#f1c40f" style="position:relative">
                        <div class="date-display w-full border-2 px-3 py-2 text-sm font-['Times_New_Roman'] bg-white cursor-pointer select-none flex items-center justify-between border-black @error('tgl_komitmen') border-[#e91d2a] @enderror" tabindex="0">
                            <span class="date-text">— Pilih TGL Komitmen —</span>
                            <span class="date-arrow">▼</span>
                        </div>
                        <div class="date-calendar" style="display:none;position:absolute;top:100%;left:0;z-index:9999;border:2px solid #000;background:#fff;width:280px">
                            <div class="cal-header" style="background:#000;color:#fff;display:flex;align-items:center;justify-content:space-between;padding:6px 10px;font-family:'Times New Roman';font-size:14px;font-weight:bold;user-select:none">
                                <button class="cal-prev" type="button" style="background:none;border:none;color:#fff;cursor:pointer;font-size:14px;padding:2px 8px;font-family:'Times New Roman';font-weight:bold;line-height:1">◀</button>
                                <span class="cal-title">Bulan Tahun</span>
                                <button class="cal-next" type="button" style="background:none;border:none;color:#fff;cursor:pointer;font-size:14px;padding:2px 8px;font-family:'Times New Roman';font-weight:bold;line-height:1">▶</button>
                            </div>
                            <div class="cal-weekdays" style="display:grid;grid-template-columns:repeat(7,1fr);border-bottom:2px solid #000;font-family:'Times New Roman';font-size:11px;font-weight:bold;text-align:center;background:#f5f5f5;color:#000">
                                <span style="padding:5px 0;border-right:1px solid #ddd">Min</span>
                                <span style="padding:5px 0;border-right:1px solid #ddd">Sen</span>
                                <span style="padding:5px 0;border-right:1px solid #ddd">Sel</span>
                                <span style="padding:5px 0;border-right:1px solid #ddd">Rab</span>
                                <span style="padding:5px 0;border-right:1px solid #ddd">Kam</span>
                                <span style="padding:5px 0;border-right:1px solid #ddd">Jum</span>
                                <span style="padding:5px 0">Sab</span>
                            </div>
                            <div class="cal-grid" style="display:grid;grid-template-columns:repeat(7,1fr);font-family:'Times New Roman';font-size:13px"></div>
                        </div>
                        <input type="date" name="tgl_komitmen" value="{{ old('tgl_komitmen', $record->tgl_komitmen ? \Carbon\Carbon::parse($record->tgl_komitmen)->format('Y-m-d') : '') }}"
                               style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                    </div>
                    @error('tgl_komitmen') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nominal</label>
                    <div class="relative">
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 font-[Helvetica] font-bold text-sm">Rp</span>
                        <input type="text" id="nominal-display" inputmode="numeric" autocomplete="off" placeholder="0" value="{{ old('nominal', $record->nominal) }}"
                               class="w-full border-2 border-black pl-9 pr-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('nominal') border-[#e91d2a] @enderror">
                    </div>
                    <input type="hidden" name="nominal" id="nominal-hidden" value="{{ old('nominal', $record->nominal) }}">
                    @error('nominal') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                </div>

                <h3 class="font-[Helvetica] font-bold text-xs uppercase tracking-wide border-t-2 border-black pt-3">Progres penagihan</h3>
                <div>
                    <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Catatan penyelesaian</label>
                    <textarea name="penyelesaian" rows="3" placeholder="Contoh: Follow-up WA 08 Jul, konsumen janji bayar 12 Jul, menunggu bukti transfer."
                              class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none @error('penyelesaian') border-[#e91d2a] @enderror">{{ old('penyelesaian', $record->penyelesaian) }}</textarea>
                    @error('penyelesaian') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                </div>

                <div class="border-t-2 border-black pt-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Sudah dikonfirmasi keuangan</label>
                        <select name="konfirmasi_keuangan" class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none">
                            <option value="0" {{ old('konfirmasi_keuangan', $record->konfirmasi_keuangan) ? '' : 'selected' }}>Belum Dikonfirmasi</option>
                            <option value="1" {{ old('konfirmasi_keuangan', $record->konfirmasi_keuangan) ? 'selected' : '' }}>Sudah Dikonfirmasi</option>
                        </select>
                    </div>

                    <div>
                        <label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Status Cicilan</label>
                        <select name="status" required class="w-full border-2 border-black px-3 py-2 text-sm font-['Times_New_Roman'] bg-white rounded-none">
                             <option value="belum_ditentukan" {{ old('status', $record->status) === 'belum_ditentukan' ? 'selected' : '' }}>Belum Ditentukan</option>
                             <option value="sanggup" {{ old('status', $record->status) === 'sanggup' ? 'selected' : '' }}>Sanggup</option>
                            <option value="tidak_sanggup" {{ old('status', $record->status) === 'tidak_sanggup' ? 'selected' : '' }}>Tidak Sanggup</option>
                            <option value="lunas" {{ old('status', $record->status) === 'lunas' ? 'selected' : '' }}>Lunas</option>
                        </select>
                        @error('status') <p class="text-[#e91d2a] text-xs mt-1 font-[Helvetica] font-bold">{{ $message }}</p> @enderror
                    </div>
                </div>

                <p class="text-xs font-[Helvetica] font-bold text-[#66645f]">ID transaksi: {{ $record->id_transaksi ?: '—' }}</p>

                <div class="flex items-center justify-between pt-2">
                    <div class="flex items-center gap-3">
                        <button type="submit" :disabled="submitting" class="bg-black text-white px-6 py-2 text-sm font-[Helvetica] font-bold border-2 border-black rounded-none hover:bg-gray-800 disabled:opacity-50">
                            Update
                        </button>
                        <a href="{{ route('dana-talangan.index') }}" class="bg-white text-black px-6 py-2 text-sm font-[Helvetica] font-bold border-2 border-black rounded-none hover:bg-gray-100">
                            Batal
                        </a>
                    </div>
                </div>
            </form>

            <form method="POST" action="{{ route('dana-talangan.destroy', ['dana_talangan' => $record->id]) }}"
                  onsubmit="return confirm('Hapus data ini?')" class="pt-4">
                @csrf
                @method('DELETE')
                <button type="submit" class="bg-white text-[#e91d2a] px-4 py-2 text-sm font-[Helvetica] font-bold border-2 border-[#e91d2a] rounded-none hover:bg-red-50">
                    Hapus
                </button>
            </form>
        </div>
    </div>

<script>
var projectData = [
    @foreach($projects as $p)
    { id: @json($p->id), name: @json($p->project_name), branch: @json($p->branch_id) },
    @endforeach
];

document.addEventListener('DOMContentLoaded', function() {
    var branchSelect = document.querySelector('[name="branch_id"]');
    if (branchSelect) {
        branchSelect.addEventListener('change', function() {
            var branchId = this.value;
            var proyekSelect = document.querySelector('[name="project_name"]');
            if (!proyekSelect) return;

            var wrapper = proyekSelect.closest('.select-wrapper');
            var proyekList = wrapper.querySelector('.select-options');
            var proyekText = wrapper.querySelector('.select-text');
            var currentVal = proyekSelect.value;

            while (proyekSelect.options.length > 1) proyekSelect.remove(1);
            proyekList.innerHTML = '';

            var ph = document.createElement('li');
            ph.setAttribute('data-value', '');
            ph.textContent = '\u2014 Pilih Proyek \u2014';
            ph.style.cssText = 'padding:6px 12px;font-size:13px;font-family:\'Times New Roman\';cursor:pointer';
            ph.className = 'select-li';
            proyekList.appendChild(ph);

            var hasMatch = false;
            for (var i = 0; i < projectData.length; i++) {
                if (!branchId || !projectData[i].branch || projectData[i].branch == branchId) {
                    var opt = document.createElement('option');
                    opt.value = projectData[i].name;
                    opt.textContent = projectData[i].name;
                    if (projectData[i].name === currentVal) { opt.selected = true; hasMatch = true; }
                    proyekSelect.add(opt);

                    var li = document.createElement('li');
                    li.setAttribute('data-value', projectData[i].name);
                    li.textContent = projectData[i].name;
                    li.style.cssText = 'padding:6px 12px;font-size:13px;font-family:\'Times New Roman\';cursor:pointer';
                    li.className = 'select-li';
                    if (projectData[i].name === currentVal) li.classList.add('s-selected');
                    proyekList.appendChild(li);
                }
            }

            proyekText.textContent = hasMatch ? currentVal : '\u2014 Pilih Proyek \u2014';
            if (!hasMatch) proyekSelect.value = '';
        });

        if (branchSelect.value) {
            var evt = new Event('change', { bubbles: true });
            branchSelect.dispatchEvent(evt);
        }
    }

    var proyekSelect = document.querySelector('[name="project_name"]');
    var kavInput = document.getElementById('kav-input');
    var kavListEl = document.getElementById('kav-list');
    var kavWarning = document.getElementById('kav-warning');
    var kavEndpoint = @json(route('dana-talangan.kavling-options'));
    var branchNamesById = @json($branches->pluck('name', 'id'));
    var branchCodes = @json($branchCodes);
    var idTransaksiCounts = @json($idTransaksiCounts);
    var marketingByProject = @json($marketingSuggestionsByProject);
    var kavSuggestions = [];
    var kavLoadedFor = '';

    function normalizeKavValue(value) {
        return String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '');
    }

    function refreshKavWarning() {
        if (!kavInput || !kavWarning) return;
        var value = kavInput.value.trim();
        var show = value !== '' && kavLoadedFor !== '' && !kavSuggestions.some(function (code) {
            return normalizeKavValue(code) === normalizeKavValue(value);
        });
        kavWarning.hidden = !show;
    }

    function selectedProjectData() {
        var projectEl = document.querySelector('[name="project_name"]');
        var name = projectEl ? projectEl.value : '';
        return (projectData || []).find(function (item) { return item.name === name; }) || null;
    }

    function updateIdPreview() {
        var el = document.getElementById('id-preview');
        if (!el) return;
        var selected = selectedProjectData();
        if (!selected) {
            el.textContent = 'ID transaksi dibuat otomatis setelah proyek dipilih.';
            return;
        }
        var tanggalEl = document.querySelector('[name="tanggal"]');
        var tanggal = tanggalEl ? tanggalEl.value : '';
        var yymm = /^\d{4}-\d{2}/.test(tanggal) ? tanggal.slice(2, 4) + tanggal.slice(5, 7) : new Date().toISOString().slice(2, 7).replace('-', '');
        var code = branchCodes[selected.branch] || ('CAB' + selected.branch);
        var next = (idTransaksiCounts[selected.branch + '|' + yymm] || 0) + 1;
        el.textContent = 'ID transaksi dibuat otomatis: DT-' + code + '-' + yymm + '-' + String(next).padStart(4, '0') + ' (perkiraan).';
    }

    function syncProjectDerived() {
        var selected = selectedProjectData();
        var hidden = document.getElementById('branch-hidden');
        if (hidden && selected) hidden.value = selected.branch;
        var branchText = document.getElementById('project-branch-text');
        if (branchText) {
            branchText.hidden = !selected;
            branchText.textContent = selected ? 'Cabang: ' + (branchNamesById[selected.branch] || selected.branch) + ' (terisi dari proyek)' : '';
        }
        var marketingList = document.getElementById('marketing-list');
        if (marketingList) {
            marketingList.innerHTML = '';
            ((selected && marketingByProject[selected.id]) || []).forEach(function (name) {
                var option = document.createElement('option');
                option.value = name;
                marketingList.appendChild(option);
            });
        }
        updateIdPreview();
    }

    async function loadKavSuggestions(clearValue) {
        var branchEl = document.querySelector('[name="branch_id"]');
        var projectName = proyekSelect ? proyekSelect.value : '';
        syncProjectDerived();
        if (clearValue && kavInput) kavInput.value = '';
        kavSuggestions = [];
        kavLoadedFor = '';
        if (kavListEl) kavListEl.innerHTML = '';
        if (!kavInput) return;
        if (!projectName) {
            kavInput.disabled = true;
            kavInput.placeholder = 'Pilih proyek terlebih dahulu';
            refreshKavWarning();
            return;
        }
        kavInput.disabled = false;
        kavInput.placeholder = 'Ketik kode kavling, mis. A12';
        try {
            var selectedProject = projectData.find(function (item) { return item.name === projectName; });
            var params = new URLSearchParams({ branch_id: branchEl && branchEl.value ? branchEl.value : String(selectedProject ? selectedProject.branch : ''), project_name: projectName });
            var response = await fetch(kavEndpoint + '?' + params.toString(), { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            var data = await response.json();
            kavSuggestions = data.options || [];
            kavLoadedFor = projectName;
            kavSuggestions.forEach(function (code) {
                var option = document.createElement('option');
                option.value = code;
                kavListEl.appendChild(option);
            });
        } catch (e) { /* saran gagal dimuat; isian tetap bisa diketik */ }
        refreshKavWarning();
    }

    if (kavInput) kavInput.addEventListener('input', refreshKavWarning);
    var tanggalInput = document.querySelector('[name="tanggal"]');
    if (tanggalInput) tanggalInput.addEventListener('change', updateIdPreview);
    var nominalDisplay = document.getElementById('nominal-display');
    var nominalHidden = document.getElementById('nominal-hidden');
    if (nominalDisplay) {
        var formatNominalValue = function (value) {
            var raw = String(value || '').trim().replace(/\s/g, '');
            if (raw === '') return '';
            var decimal = raw.match(/^(\d+)\.(\d{2})$/);
            if (decimal) {
                var grouped = Number(decimal[1].replace(/^0+(?=\d)/, '')).toLocaleString('id-ID');
                return decimal[2] === '00' ? grouped : grouped + ',' + decimal[2];
            }
            var digits = raw.replace(/[^\d]/g, '').replace(/^0+(?=\d)/, '');
            return digits === '' ? '' : Number(digits).toLocaleString('id-ID');
        };
        var originalNominal = nominalDisplay.value;
        nominalDisplay.value = formatNominalValue(originalNominal);
        if (nominalHidden) nominalHidden.value = /^\d+\.\d{2}$/.test(String(originalNominal || '').trim()) ? String(originalNominal).trim() : nominalDisplay.value.replace(/[^\d]/g, '');
        nominalDisplay.addEventListener('input', function () {
            var digits = nominalDisplay.value.replace(/[^\d]/g, '');
            nominalDisplay.value = formatNominalValue(digits);
            if (nominalHidden) nominalHidden.value = digits;
        });
    }
    if (proyekSelect) proyekSelect.addEventListener('change', function () { loadKavSuggestions(true); });
    if (branchSelect) branchSelect.addEventListener('change', function () { loadKavSuggestions(true); });
    if (proyekSelect && !proyekSelect.value) {
        var availableProjects = Array.from(proyekSelect.options).filter(function (option) { return option.value !== ''; });
        if (availableProjects.length === 1) {
            proyekSelect.value = availableProjects[0].value;
            var projectWrapper = proyekSelect.closest('.select-wrapper');
            var projectText = projectWrapper ? projectWrapper.querySelector('.select-text') : null;
            if (projectText) projectText.textContent = availableProjects[0].value;
        }
    }
    loadKavSuggestions(false);
});
</script>
@endsection
