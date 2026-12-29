@php
    $teamUser = $node['user'];
    $teamChildren = $node['children'] ?? [];
@endphp

<li data-team-chart-item data-team-name="{{ $teamUser->name }}" data-team-role="{{ $teamUser->role?->name ?? '' }}" class="org-team-node min-w-0">
    @if($teamChildren !== [])
        <details open class="min-w-0">
            <summary class="flex min-h-11 cursor-pointer flex-wrap items-center border-2 border-black bg-white px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--oasis-focus)]">
                @include('crm.organization._team-node-row', ['node' => $node, 'depth' => $depth])
            </summary>
            <ul class="mt-2 ml-3 space-y-2 border-l-2 border-black pl-3 sm:ml-4 sm:pl-4">
                @foreach($teamChildren as $teamChild)
                    @include('crm.organization._team-node', ['node' => $teamChild, 'depth' => $depth + 1])
                @endforeach
            </ul>
        </details>
    @else
        <div class="flex min-h-11 flex-wrap items-center border-2 border-black bg-white px-3 py-2">
            @include('crm.organization._team-node-row', ['node' => $node, 'depth' => $depth])
        </div>
    @endif
</li>
