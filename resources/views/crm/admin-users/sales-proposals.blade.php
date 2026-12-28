@extends('layouts.crm')
@section('title', 'Proposal Onboarding Sales - Oasis CRM')
@section('content')
@php
    $passwordReset = session('temporary_password_reset');
    $blockedResubmissionEmails ??= [];
    $whatsappMessage = $passwordReset ? implode("\n", [
        'Akun Sales OASIS',
        'URL: '.($passwordReset['app_url'] ?? config('app.url')),
        'Email: '.($passwordReset['email'] ?? '—'),
        'Password awal: '.($passwordReset['password'] ?? '—'),
        'Berlaku sampai: '.\Illuminate\Support\Carbon::parse($passwordReset['expires_at'])->format('d/m/Y H:i'),
        'Wajib mengganti password saat login pertama. Masuk melalui '.route('login').'.',
    ]) : null;
@endphp
<div x-data="{ copied: false, approval: null, cancellation: null, categoryUpgradeApproval: null, copyPassword(password) { navigator.clipboard?.writeText(password).then(() => this.copied = true) } }">
<x-crm.page-header color="#fcc20f" title="Proposal Onboarding Sales" />
<div class="mb-4 flex flex-wrap gap-2">
    <a href="{{ route('admin-users.index') }}" class="border-2 border-black bg-white px-4 py-2 text-xs font-bold">KEMBALI</a>
    @if($isSubmitter)<a href="{{ route('admin-users.create') }}" class="border-2 border-black bg-[#fff3b0] px-4 py-2 text-xs font-bold">+ AJUKAN SALES</a>@endif
</div>
<div class="mb-4 flex flex-wrap gap-2 border-b-2 border-black" role="tablist" aria-label="Tab pengajuan onboarding">
    @if($isSubmitter)<a role="tab" aria-label="Pengajuan Saya" aria-selected="{{ $tab === 'mine' ? 'true' : 'false' }}" href="{{ route('admin-users.sales-proposals.index', ['tab' => 'mine']) }}" class="border-2 border-black px-4 py-2 text-xs font-bold {{ $tab === 'mine' ? 'bg-[#fcc20f]' : 'bg-white' }}">PENGAJUAN SAYA</a>@endif
    @if($isApprover)<a role="tab" aria-selected="{{ $tab === 'pending' ? 'true' : 'false' }}" href="{{ route('admin-users.sales-proposals.index', ['tab' => 'pending']) }}" class="border-2 border-black px-4 py-2 text-xs font-bold {{ $tab === 'pending' ? 'bg-[#fcc20f]' : 'bg-white' }}">Menunggu @if($pendingCount > 0)<span class="ml-1 border border-black bg-[#c0392b] px-1 text-white">{{ $pendingCount }}</span>@endif</a><a role="tab" aria-selected="{{ $tab === 'history' ? 'true' : 'false' }}" href="{{ route('admin-users.sales-proposals.index', ['tab' => 'history']) }}" class="border-2 border-black px-4 py-2 text-xs font-bold {{ $tab === 'history' ? 'bg-[#fcc20f]' : 'bg-white' }}">Riwayat</a>@endif
</div>
@if($isSubmitter)
<section class="mb-4 border-2 border-black bg-white p-4">
    <h2 class="mb-3 text-sm font-bold uppercase">Ajukan OJT ke Inhouse</h2>
    <form method="POST" action="{{ route('admin-users.sales-proposals.category-upgrade.store') }}" class="grid gap-3 md:grid-cols-3">
        @csrf
        <label class="text-xs font-bold">NAMA SALES
            <select name="sales_user_id" required class="mt-1 block w-full border-2 border-black bg-white px-2 py-2">
                <option value="">Pilih Sales OJT</option>
                @foreach($upgradeSales as $sales)
                    <option value="{{ $sales->id }}" @selected((string) old('sales_user_id') === (string) $sales->id)>{{ $sales->name }} — {{ $sales->branch?->name }}</option>
                @endforeach
            </select>
            @error('sales_user_id')<span class="mt-1 block text-xs font-bold text-[#c0392b]">{{ $message }}</span>@enderror
        </label>
        <label class="text-xs font-bold">TANGGAL MULAI INHOUSE
            <input type="date" name="effective_date" required max="{{ now('Asia/Jakarta')->toDateString() }}" value="{{ old('effective_date', now('Asia/Jakarta')->toDateString()) }}" class="mt-1 block w-full border-2 border-black px-2 py-2">
            @error('effective_date')<span class="mt-1 block text-xs font-bold text-[#c0392b]">{{ $message }}</span>@enderror
        </label>
        <label class="text-xs font-bold">CATATAN (OPSIONAL)
            <textarea name="notes" rows="2" maxlength="2000" class="mt-1 block w-full border-2 border-black px-2 py-2">{{ old('notes') }}</textarea>
            @error('notes')<span class="mt-1 block text-xs font-bold text-[#c0392b]">{{ $message }}</span>@enderror
        </label>
        <div class="md:col-span-3"><button class="border-2 border-black bg-[#fcc20f] px-4 py-2 text-xs font-bold">KIRIM PENGAJUAN</button></div>
    </form>
</section>
@endif
@if($isApprover)
<form method="GET" class="mb-4 flex flex-wrap items-end gap-2 border-2 border-black bg-white p-3">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <label class="text-xs font-bold">CABANG<select name="branch_id" class="mt-1 block border-2 border-black bg-white px-2 py-1"><option value="">Semua cabang</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch_id') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
    <button class="border-2 border-black bg-[#fcc20f] px-3 py-2 text-xs font-bold">TERAPKAN</button>
</form>
@endif
@if($passwordReset && $tab === 'pending')
<x-crm.alert variant="warning" title="Password awal — simpan sekarang" class="mb-4">
    <p>Password hanya ditampilkan sekali. Sampaikan melalui kanal pribadi tepercaya.</p>
    <div class="mt-2 flex flex-wrap items-center gap-2"><strong class="text-lg tracking-wide">{{ $passwordReset['password'] }}</strong><button type="button" @click="copyPassword(@js($passwordReset['password']))" class="border-2 border-black bg-white px-3 py-1 text-xs font-bold">Salin password</button>@if(filled($passwordReset['phone']))<a target="_blank" rel="noopener" href="https://wa.me/{{ $passwordReset['phone'] }}?text={{ rawurlencode($whatsappMessage) }}" class="border-2 border-black bg-[#25d366] px-3 py-1 text-xs font-bold">WhatsApp</a>@endif</div>
    <p class="mt-1 text-xs">Email: {{ $passwordReset['email'] ?? '—' }}. URL: {{ $passwordReset['app_url'] ?? config('app.url') }}. Berlaku sampai {{ \Illuminate\Support\Carbon::parse($passwordReset['expires_at'])->format('d/m/Y H:i') }}. Wajib mengganti password saat login pertama. Masuk melalui <a class="font-bold underline" href="{{ route('login') }}">halaman login</a>. <span x-show="copied">Password tersalin.</span></p>
</x-crm.alert>
@elseif($isApprover && $tab === 'pending')
<div class="mb-4 border-2 border-black bg-[#fff3b0] px-4 py-3 text-sm">
    Setelah proposal disetujui, password awal tampil satu kali. Gunakan tombol <strong>Salin password</strong> atau sampaikan lewat <strong>WhatsApp (wa.me)</strong>.
</div>
@endif
<div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Nama</th><th>Email</th><th>KC/KCP</th><th>Status Sales</th><th>Proyek</th><th>Koordinator</th>@if($isApprover)<th>Pengaju</th><th>Diajukan</th>@if($tab === 'history')<th>Diputuskan oleh</th><th>Tanggal keputusan</th><th>Alasan</th>@endif @endif<th>Status</th><th>Aksi</th></tr></thead><tbody>
@forelse($proposals as $proposal)
<tr><td>{{ $proposal->name }}</td><td>{{ $proposal->email }}</td><td>{{ $proposal->branch?->name }}</td><td>{{ $proposal->sales_category?->label() ?? 'Belum ditentukan' }}</td><td>{{ ($proposal->proposalProjects ?? collect())->map(fn ($item) => $item->project_name.((int) $item->id === (int) $proposal->project_id ? ' (utama)' : ''))->join(', ') ?: ($proposal->project?->project_name ?? '—') }}</td><td>{{ $proposal->coordinator?->name }}</td>@if($isApprover)<td>{{ $proposal->submitter?->name }}</td><td>{{ $proposal->submitted_at?->format('d/m/Y H:i') }}</td>@if($tab === 'history')<td>{{ $proposal->decider?->name ?? '—' }}</td><td>{{ $proposal->decided_at?->format('d/m/Y H:i') ?? '—' }}</td><td>{{ $proposal->decision_reason ?? '—' }}</td>@endif @endif<td>{{ match($proposal->status) { 'pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', default => strtoupper($proposal->status) } }}</td><td>
@if($proposal->status === \App\Models\SalesOnboardingProposal::STATUS_PENDING && $isApprover)
<form method="POST" action="{{ route('admin-users.sales-proposals.approve', $proposal) }}" class="inline" @submit.prevent="approval = @js(['action' => route('admin-users.sales-proposals.approve', $proposal), 'token' => $proposal->decision_token, 'name' => $proposal->name, 'email' => $proposal->email, 'branch' => $proposal->branch?->name, 'project' => $proposal->project?->project_name, 'projects' => ($proposal->proposalProjects ?? collect())->map(fn ($item) => $item->project_name)->join(', ') ?: $proposal->project?->project_name, 'sales_category' => $proposal->sales_category?->label() ?? 'Belum ditentukan', 'coordinator' => $proposal->coordinator?->name]); $dispatch('oasis:modal-open', { name: 'proposal-approval-confirm', trigger: $el })">@csrf<input type="hidden" name="decision_token" value="{{ $proposal->decision_token }}"><button class="font-bold text-[#0000ee] underline">SETUJUI</button></form>
<form method="POST" action="{{ route('admin-users.sales-proposals.reject', $proposal) }}" class="mt-2 space-y-1">@csrf<input type="hidden" name="decision_token" value="{{ $proposal->decision_token }}"><label class="sr-only" for="reason-{{ $proposal->id }}">Alasan penolakan</label><input id="reason-{{ $proposal->id }}" name="reason" required minlength="10" oninvalid="this.setCustomValidity(this.value.length < 10 ? 'Alasan penolakan minimal 10 karakter.' : '')" oninput="this.setCustomValidity('')" placeholder="Alasan penolakan (min. 10 karakter)" class="border-2 border-black px-2 py-1 text-xs"><button class="font-bold text-[#c0392b] underline">TOLAK</button></form>
@elseif($proposal->status === \App\Models\SalesOnboardingProposal::STATUS_PENDING && $isSubmitter && (int) $proposal->submitted_by === (int) auth()->id())
<form method="POST" action="{{ route('admin-users.sales-proposals.cancel', $proposal) }}" @submit.prevent="cancellation = @js(['action' => route('admin-users.sales-proposals.cancel', $proposal)]); $dispatch('oasis:modal-open', { name: 'proposal-cancellation-confirm', trigger: $el })">@csrf @method('PATCH')<button class="font-bold text-[#c0392b] underline">Batalkan Pengajuan</button></form>
@elseif($proposal->status === \App\Models\SalesOnboardingProposal::STATUS_REJECTED && $isSubmitter && (int) $proposal->submitted_by === (int) auth()->id())
<div class="text-xs">Alasan: {{ $proposal->decision_reason }}</div>@if(in_array(mb_strtolower($proposal->email), $blockedResubmissionEmails, true))<span class="text-xs font-bold">Sudah diajukan ulang</span>@else<a href="{{ route('admin-users.create', ['proposal' => $proposal->id]) }}" class="font-bold text-[#0000ee] underline">Perbaiki &amp; Ajukan Ulang</a>@endif
@else —
@endif
</td></tr>
@empty<tr><td colspan="{{ $isApprover ? 10 : 8 }}" class="text-center">Belum ada proposal.</td></tr>@endforelse
</tbody></table></div>
<div class="mt-4">{{ $proposals->links() }}</div>
<section class="mt-8">
    <h2 class="mb-3 text-sm font-bold uppercase">Pengajuan OJT ke Inhouse @if($canApproveCategoryUpgrade && $pendingUpgradeCount > 0)<span class="border border-black bg-[#c0392b] px-1 text-white">{{ $pendingUpgradeCount }}</span>@endif</h2>
    <div class="crm-table-scroll"><table class="crm-data-table"><thead><tr><th>Nama Sales</th><th>Cabang</th><th>Tanggal Mulai</th><th>Catatan</th><th>Pengaju</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
    @forelse($upgradeProposals as $upgrade)
        <tr>
            <td>{{ $upgrade->sales?->name ?? '—' }}</td>
            <td>{{ $upgrade->branch?->name ?? '—' }}</td>
            <td>{{ $upgrade->effective_date?->format('d/m/Y') ?? '—' }}</td>
            <td>{{ $upgrade->notes ?: '—' }}</td>
            <td>{{ $upgrade->submitter?->name ?? '—' }}</td>
            <td>{{ match($upgrade->status) { 'pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', default => strtoupper($upgrade->status) } }}@if($upgrade->status === \App\Models\SalesCategoryUpgradeProposal::STATUS_REJECTED && $upgrade->decision_reason)<div class="text-xs">Alasan: {{ $upgrade->decision_reason }}</div>@endif</td>
            <td>
                @if($upgrade->status === \App\Models\SalesCategoryUpgradeProposal::STATUS_PENDING && $canApproveCategoryUpgrade)
                    <form method="POST" action="{{ route('admin-users.sales-proposals.category-upgrade.approve', $upgrade) }}" class="mb-1" @submit.prevent="categoryUpgradeApproval = @js(['action' => route('admin-users.sales-proposals.category-upgrade.approve', $upgrade), 'token' => $upgrade->decision_token, 'name' => $upgrade->sales?->name, 'branch' => $upgrade->branch?->name, 'effective_date' => $upgrade->effective_date?->format('d/m/Y'), 'submitter' => $upgrade->submitter?->name]); $dispatch('oasis:modal-open', { name: 'category-upgrade-approval-confirm', trigger: $el })">@csrf<input type="hidden" name="decision_token" value="{{ $upgrade->decision_token }}"><button class="font-bold text-[#0000ee] underline">SETUJUI</button></form>
                    <form method="POST" action="{{ route('admin-users.sales-proposals.category-upgrade.reject', $upgrade) }}" class="space-y-1">@csrf<input type="hidden" name="decision_token" value="{{ $upgrade->decision_token }}"><label class="sr-only" for="upgrade-reason-{{ $upgrade->id }}">Alasan penolakan</label><input id="upgrade-reason-{{ $upgrade->id }}" name="reason" required minlength="10" placeholder="Alasan penolakan" class="w-full border-2 border-black px-2 py-1 text-xs"><button class="block font-bold text-[#c0392b] underline">TOLAK</button></form>
                @elseif($upgrade->status === \App\Models\SalesCategoryUpgradeProposal::STATUS_PENDING && $isSubmitter && (int) $upgrade->submitted_by === (int) auth()->id())
                    <form method="POST" action="{{ route('admin-users.sales-proposals.category-upgrade.cancel', $upgrade) }}">@csrf @method('PATCH')<button class="font-bold text-[#c0392b] underline">Batalkan Pengajuan</button></form>
                @else
                    —
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="7" class="text-center">Belum ada pengajuan perubahan status.</td></tr>
    @endforelse
    </tbody></table></div>
</section>
<x-crm.modal name="category-upgrade-approval-confirm" title="Konfirmasi persetujuan perubahan status" description="Status Sales akan berubah menjadi Inhouse setelah persetujuan." size="sm">
    <form method="POST" :action="categoryUpgradeApproval?.action ?? ''">@csrf<input type="hidden" name="decision_token" :value="categoryUpgradeApproval?.token ?? ''"><dl class="grid gap-1 text-sm"><div><dt class="inline font-bold">Nama Sales:</dt> <dd class="inline" x-text="categoryUpgradeApproval?.name"></dd></div><div><dt class="inline font-bold">Cabang:</dt> <dd class="inline" x-text="categoryUpgradeApproval?.branch"></dd></div><div><dt class="inline font-bold">Tanggal mulai:</dt> <dd class="inline" x-text="categoryUpgradeApproval?.effective_date"></dd></div><div><dt class="inline font-bold">Pengaju:</dt> <dd class="inline" x-text="categoryUpgradeApproval?.submitter"></dd></div></dl><p class="mt-3 text-sm">Setujui pengajuan ini? Status Sales akan menjadi Inhouse.</p><div class="mt-4 flex justify-end gap-2"><x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'category-upgrade-approval-confirm' })">Batal</x-crm.button><x-crm.button type="submit" variant="primary">Ya, Setujui</x-crm.button></div></form>
</x-crm.modal>
<x-crm.modal name="proposal-approval-confirm" title="Konfirmasi persetujuan" description="Akun Sales akan dibuat aktif dan password awal ditampilkan sekali." size="sm">
    <form method="POST" :action="approval?.action ?? ''">@csrf<input type="hidden" name="decision_token" :value="approval?.token ?? ''"><dl class="grid gap-1 text-sm"><div><dt class="inline font-bold">Nama:</dt> <dd class="inline" x-text="approval?.name"></dd></div><div><dt class="inline font-bold">Email:</dt> <dd class="inline" x-text="approval?.email"></dd></div><div><dt class="inline font-bold">KC/KCP:</dt> <dd class="inline" x-text="approval?.branch"></dd></div><div><dt class="inline font-bold">Status Sales:</dt> <dd class="inline" x-text="approval?.sales_category"></dd></div><div><dt class="inline font-bold">Proyek utama:</dt> <dd class="inline" x-text="approval?.project"></dd></div><div><dt class="inline font-bold">Semua proyek:</dt> <dd class="inline" x-text="approval?.projects"></dd></div><div><dt class="inline font-bold">Koordinator:</dt> <dd class="inline" x-text="approval?.coordinator"></dd></div></dl><p class="mt-3 text-sm">Setujui proposal onboarding ini?</p><div class="mt-4 flex justify-end gap-2"><x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'proposal-approval-confirm' })">Batal</x-crm.button><x-crm.button type="submit" variant="primary">Ya, Setujui</x-crm.button></div></form>
</x-crm.modal>
<x-crm.modal name="proposal-cancellation-confirm" title="Konfirmasi pembatalan" size="sm">
    <form method="POST" :action="cancellation?.action ?? ''">@csrf @method('PATCH')<p class="text-sm">Batalkan pengajuan ini?</p><div class="mt-4 flex justify-end gap-2"><x-crm.button type="button" variant="secondary" @click="$dispatch('oasis:modal-close', { name: 'proposal-cancellation-confirm' })">Batal</x-crm.button><x-crm.button type="submit" variant="danger">Ya, Batalkan</x-crm.button></div></form>
</x-crm.modal>
</div>
@endsection