@php
    $teamUser = $node['user'];
@endphp

<span class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1">
    @if($depth > 0)
        <span aria-hidden="true" class="font-bold">└</span>
    @endif
    @can('update', $teamUser)
        <a href="{{ route('admin-users.edit', $teamUser) }}" class="break-words font-bold text-[#0000ee] underline">{{ $teamUser->name }}</a>
    @else
        <span class="break-words font-bold">{{ $teamUser->name }}</span>
    @endcan
    <span class="text-sm text-gray-700">{{ $teamUser->role?->name ?? 'Tanpa peran' }}</span>
    @if($node['sales_category_label'] !== null)
        <x-crm.status-badge variant="info">{{ $node['sales_category_label'] }}</x-crm.status-badge>
    @endif
    @if($node['without_coordinator'])
        <x-crm.status-badge variant="warning">Tanpa koordinator</x-crm.status-badge>
    @endif
    @if($node['without_supervisor'])
        <x-crm.status-badge variant="warning">Tanpa atasan</x-crm.status-badge>
    @endif
    @if($node['cross_branch'])
        <x-crm.status-badge variant="warning">Cabang berbeda</x-crm.status-badge>
    @endif
    @if($node['is_coordinator'] && $node['member_count'] === 0)
        <x-crm.status-badge variant="warning">Belum ada tim</x-crm.status-badge>
    @endif
    @if($node['can_move'] ?? false)
        <button type="button" data-team-move-sales="{{ $teamUser->id }}" class="border-2 border-black bg-[var(--oasis-yellow)] px-2 py-1 text-xs font-bold" @click.stop="openTeamMove(@js($teamSalesPayload))">Pindah</button>
    @endif
</span>
<span class="mt-1 block w-full text-xs text-gray-600">
    @if($node['is_coordinator'])
        <span>Proyek utama: {{ $node['primary_project_name'] ?? 'belum ditentukan' }} · {{ $node['member_count'] }} anggota</span>
    @endif
    @if($node['coordinator_name'] !== null)
        <span>Koordinator: {{ $node['coordinator_name'] }}</span>
    @endif
    @if($node['supervisor_name'] !== null && (! $teamUser->isSales() || $node['coordinator_name'] === null || $node['cross_branch']))
        <span>Atasan: {{ $node['supervisor_name'] }}</span>
    @endif
    @if($node['can_replace_team'] ?? false)
        <span class="mt-1 block">
            <button type="button" data-team-replace-coordinator="{{ $teamUser->id }}" class="border-2 border-black bg-white px-2 py-1 text-xs font-bold" @click.stop="openTeamReplace({ id: {{ (int) $teamUser->id }}, name: @js($teamUser->name), memberCount: {{ $node['member_count'] }}, memberIds: @js($node['team_member_ids'] ?? []), destinations: @js($node['replacement_destinations'] ?? []) })">Ganti koordinator</button>
        </span>
    @endif
</span>
