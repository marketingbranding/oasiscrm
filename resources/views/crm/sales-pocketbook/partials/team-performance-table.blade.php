@php
    $perfRows = collect($perfRows ?? []);
    $groupByProject = $groupByProject ?? false;
    $subtextSource = $subtextSource ?? 'branch';
    $fmtHours = $fmtHours ?? static fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
    $totalsFor = static fn ($rows) => [
        'submitted_days' => $rows->sum('submitted_days'),
        'workdays' => $rows->sum('workdays'),
        'total_minutes' => $rows->sum('total_minutes'),
        'new_leads' => $rows->sum('new_leads'),
        'dihubungi' => $rows->sum(fn ($row) => $row['movement']['dihubungi'] ?? 0),
        'tatap_muka' => $rows->sum(fn ($row) => $row['movement']['tatap_muka'] ?? 0),
        'survey' => $rows->sum(fn ($row) => $row['movement']['survey'] ?? 0),
        'utj' => $rows->sum(fn ($row) => $row['movement']['utj'] ?? 0),
        'stale' => $rows->sum('stale_count'),
    ];
    $perfTotals = $perfTotals ?? $totalsFor($perfRows);
    $subFor = static function (array $row) use ($subtextSource): string {
        $branch = trim((string) ($row['branch_name'] ?? ''));
        $coordinators = implode('; ', $row['coordinator_names'] ?? []);

        return $subtextSource === 'coordinator'
            ? ($coordinators !== '' ? $coordinators : $branch)
            : ($branch !== '' ? $branch : $coordinators);
    };
    $perfGroups = $groupByProject
        ? $perfRows->groupBy(fn (array $row): string => trim((string) ($row['project_name'] ?? '')) ?: 'Proyek belum ditentukan')
        : collect($perfRows->isEmpty() ? [] : [$perfRows]);
    $rowLink = $rowLink ?? fn (array $row): string => route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id'], 'detail_tab' => 'lead', 'view' => 'kinerja']));
    $cellLink = $cellLink ?? fn (array $row, string $stage): ?string => route('sales-pocketbook.index', $query(['detail_sales_id' => $row['id'], 'detail_tab' => 'lead', 'lead_stage' => $stage, 'view' => 'kinerja']));
    $cell = function (array $row, string $stage, int|string $value) use ($cellLink): string {
        $url = $cellLink($row, $stage);

        return $url === null
            ? '<span>'.e($value).'</span>'
            : '<a href="'.e($url).'">'.e($value).'</a>';
    };
@endphp
<div class="spv-perf-table-wrap">
    <table class="spv-perf-table">
        <thead>
            <tr><th rowspan="2">Sales</th><th colspan="2" class="spv-perf-group-discipline">Disiplin rencana</th><th colspan="5" class="spv-perf-group-movement">Lead yang bergerak dalam periode</th><th class="spv-perf-group-check">Perlu dicek</th></tr>
            <tr><th class="spv-perf-group-discipline">Hari kirim</th><th class="spv-perf-group-discipline">Jam kegiatan total</th><th class="spv-perf-group-movement">Lead baru</th><th class="spv-perf-group-movement">Dihubungi</th><th class="spv-perf-group-movement">Tatap muka</th><th class="spv-perf-group-movement">Survey</th><th class="spv-perf-group-movement">UTJ</th><th class="spv-perf-group-check">Lead tanpa kabar</th></tr>
        </thead>
        <tbody>
            @forelse($perfGroups as $perfProject => $perfGroupRows)
                @if($groupByProject)
                    @php
                        $projectTotals = $totalsFor($perfGroupRows);
                        $projectCoordinators = collect($perfGroupRows)
                            ->flatMap(fn (array $row): array => $row['coordinator_names'] ?? [])
                            ->filter(fn (string $name): bool => $name !== '' && $name !== \App\Services\SupervisorSalesMonitoringService::DIRECT_COORDINATOR_LABEL)
                            ->unique();
                    @endphp
                    <tr class="bm-perf-subtotal">
                        <th scope="row">
                            <strong>{{ $perfProject }}</strong>
                            @if($projectCoordinators->isEmpty())
                                <small class="is-missing">koordinator belum ada</small>
                            @else
                                <small>{{ $projectCoordinators->count() }} koordinator</small>
                            @endif
                        </th>
                        <td>{{ $projectTotals['submitted_days'] }}/{{ $projectTotals['workdays'] }} hari</td>
                        <td>{{ $fmtHours((int) $projectTotals['total_minutes']) }} jam</td>
                        <td>{{ $projectTotals['new_leads'] }}</td>
                        <td>{{ $projectTotals['dihubungi'] }}</td>
                        <td>{{ $projectTotals['tatap_muka'] }}</td>
                        <td>{{ $projectTotals['survey'] }}</td>
                        <td>{{ $projectTotals['utj'] }}</td>
                        <td>{{ $projectTotals['stale'] }}</td>
                    </tr>
                @endif
                @foreach($perfGroupRows as $perfRow)
                    @php
                        $perfSub = $subFor($perfRow);
                    @endphp
                    <tr class="{{ $groupByProject ? 'is-indented' : '' }} {{ (int) ($detailSalesId ?? 0) === (int) $perfRow['id'] ? 'is-selected' : '' }}" data-spv-sales-id="{{ $perfRow['id'] }}" data-spv-sales-name="{{ $perfRow['name'] }}">
                        <td><a href="{{ $rowLink($perfRow) }}">{{ $perfRow['name'] }}</a>@if($perfSub !== '')<small>{{ $perfSub }}</small>@endif</td>
                        <td><span class="spv-perf-days">@foreach($perfRow['days'] as $perfDay)<span class="spv-perf-day is-{{ $perfDay['state'] }}" title="{{ $perfDay['date'] }}{{ $perfDay['submitted'] ? ': '.$fmtHours((int) $perfDay['minutes']).' jam' : '' }}"></span>@endforeach</span><small>{{ $perfRow['submitted_days'] }}/{{ $perfRow['workdays'] }} hari</small></td>
                        <td>{{ $fmtHours((int) $perfRow['total_minutes']) }} jam</td>
                        <td>{!! $cell($perfRow, 'lead_baru', $perfRow['new_leads']) !!}</td>
                        <td>{!! $cell($perfRow, 'dihubungi', $perfRow['movement']['dihubungi']) !!}</td>
                        <td>{!! $cell($perfRow, 'tatap_muka', $perfRow['movement']['tatap_muka']) !!}</td>
                        <td>{!! $cell($perfRow, 'survey', $perfRow['movement']['survey']) !!}</td>
                        <td>{!! $cell($perfRow, 'utj', $perfRow['movement']['utj']) !!}</td>
                        <td>{!! $cell($perfRow, 'tanpa_kabar', $perfRow['stale_count']) !!}</td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="9">Tidak ada sales pada filter ini.</td></tr>
            @endforelse
        </tbody>
        <tfoot><tr>
            <th>Total tim</th>
            <td>{{ $perfTotals['submitted_days'] }}/{{ $perfTotals['workdays'] }} hari</td>
            <td>{{ $fmtHours((int) $perfTotals['total_minutes']) }} jam</td>
            <td>{{ $perfTotals['new_leads'] }}</td>
            <td>{{ $perfTotals['dihubungi'] }}</td>
            <td>{{ $perfTotals['tatap_muka'] }}</td>
            <td>{{ $perfTotals['survey'] }}</td>
            <td>{{ $perfTotals['utj'] }}</td>
            <td>{{ $perfTotals['stale'] }}</td>
        </tr></tfoot>
    </table>
    <div class="spv-perf-legend"><span><i class="is-done"></i>Kirim &amp; tercapai</span><span><i class="is-less"></i>Kirim kurang</span><span><i class="is-none"></i>Tidak kirim</span><em>Klik angka untuk melihat daftar leadnya. Hitungan sama dengan Laporan Aktivitas Sales.</em></div>
</div>

<div class="spv-perf-cards">
    @forelse($perfRows as $perfRow)
        @php
            $perfSub = $subFor($perfRow);
        @endphp
        <a class="spv-perf-card" data-spv-sales-id="{{ $perfRow['id'] }}" data-spv-sales-name="{{ $perfRow['name'] }}" href="{{ $rowLink($perfRow) }}">
            <span class="spv-perf-card-top"><strong>{{ $perfRow['name'] }}</strong><small>{{ $perfRow['submitted_days'] }}/{{ $perfRow['workdays'] }} hari</small></span>
            <span class="spv-perf-days">@foreach($perfRow['days'] as $perfDay)<span class="spv-perf-day is-{{ $perfDay['state'] }}"></span>@endforeach</span>
            <span class="spv-perf-stage-boxes">
                <span><strong>{{ $perfRow['new_leads'] }}</strong><small>Lead baru</small></span>
                <span><strong>{{ $perfRow['movement']['dihubungi'] }}</strong><small>Dihubungi</small></span>
                <span><strong>{{ $perfRow['movement']['tatap_muka'] }}</strong><small>Tatap muka</small></span>
                <span><strong>{{ $perfRow['movement']['survey'] }}</strong><small>Survey</small></span>
                <span><strong>{{ $perfRow['movement']['utj'] }}</strong><small>UTJ</small></span>
            </span>
            <small>@if($perfSub !== ''){{ $perfSub }} · @endif{{ $perfRow['stale_count'] }} lead tanpa kabar</small>
        </a>
    @empty
        <p>Tidak ada sales pada filter ini.</p>
    @endforelse
</div>
