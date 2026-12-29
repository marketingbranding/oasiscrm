@forelse($teamChart as $branchGroup)
    <x-crm.card variant="emphasis" padding="lg" class="min-w-0">
        <x-slot:header>
            <div class="min-w-0">
                <h2 class="font-[Helvetica] text-base font-bold uppercase tracking-wide">{{ $branchGroup['branch_name'] }}</h2>
                <p class="mt-1 text-xs text-gray-600">{{ $branchGroup['user_count'] }} pengguna aktif pada cabang utama ini.</p>
                <ul class="mt-3 flex flex-wrap gap-2" aria-label="Ringkasan masalah {{ $branchGroup['branch_name'] }}">
                    <li><x-crm.status-badge variant="warning">Sales tanpa koordinator: {{ $branchGroup['summary']['sales_tanpa_koordinator'] }}</x-crm.status-badge></li>
                    <li><x-crm.status-badge variant="warning">Koordinator tanpa anggota: {{ $branchGroup['summary']['koordinator_tanpa_anggota'] }}</x-crm.status-badge></li>
                    <li><x-crm.status-badge variant="warning">Koordinator/SPV tanpa atasan: {{ $branchGroup['summary']['pimpinan_tanpa_atasan'] }}</x-crm.status-badge></li>
                    <li><x-crm.status-badge variant="warning">Cabang berbeda: {{ $branchGroup['summary']['cabang_berbeda'] }}</x-crm.status-badge></li>
                </ul>
            </div>
        </x-slot:header>
        @if($branchGroup['roots'] === [])
            <x-crm.empty-state title="Tidak ada pengguna aktif" description="Tidak ada pengguna aktif pada cabang utama ini dalam cakupan Anda." />
        @else
            <ul class="space-y-2">
                @foreach($branchGroup['roots'] as $teamNode)
                    @include('crm.organization._team-node', ['node' => $teamNode, 'depth' => 0])
                @endforeach
            </ul>
        @endif
    </x-crm.card>
@empty
    <x-crm.empty-state title="Tidak ada pengguna pada cakupan ini" description="Pilih cabang lain atau hapus filter cabang." />
@endforelse
