<?php

namespace App\Services;

use App\Models\LeadMaster;
use App\Models\ProjectLeadPush;
use App\Models\SalesLead;
use App\ValueObjects\ResolvedSalesLeadSpreadsheetContract;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProjectLeadPushService
{
    public const SHEET = 'Lead';

    private const FIELDS = [
        'id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead',
        'nama_konsumen', 'no_hp', 'proyek', 'sales_pic', 'status_lead', 'keterangan',
    ];

    private const FALLBACK = 'Tidak Diketahui';

    public function __construct(
        private readonly GoogleSheetsApiService $googleSheets,
        private readonly SalesLeadSpreadsheetContract $contracts,
        private readonly AppSettingResolver $settings,
    ) {}

    public function globalEnabled(): bool
    {
        return (bool) $this->settings->value('project_lead_push.enabled');
    }

    /**
     * Kirim lead satu arah OASIS -> tab Lead file proyek. Tidak pernah membaca
     * baris sheet untuk menulis balik ke OASIS (tidak ada pull).
     *
     * @return array{status:string,appended:int,updated:int,skipped:int,tombstoned:int,pindah_proyek:int,fallback:int,sales_pic_fallback:int,error:?string}
     */
    public function pushProject(LeadMaster $project, bool $backfill = false, bool $dryRun = false): array
    {
        $summary = [
            'status' => 'skipped', 'appended' => 0, 'updated' => 0, 'skipped' => 0,
            'tombstoned' => 0, 'pindah_proyek' => 0, 'fallback' => 0, 'sales_pic_fallback' => 0,
            'fallback_details' => [], 'mapped_details' => [], 'validation_options' => [], 'error' => null,
        ];

        $spreadsheet = $project->spreadsheet;
        if ($spreadsheet === null || blank($spreadsheet->spreadsheet_id) || ! $spreadsheet->is_active) {
            $summary['error'] = 'File spreadsheet proyek belum diatur atau tidak aktif.';

            return $summary;
        }

        if (! $dryRun && ! $this->globalEnabled()) {
            $summary['status'] = 'disabled';
            $summary['error'] = 'Saklar global kirim lead ke file proyek sedang mati.';

            return $summary;
        }

        if (! $dryRun && ! $spreadsheet->lead_push_enabled) {
            $summary['status'] = 'disabled';
            $summary['error'] = 'Saklar Kirim lead ke file pada proyek ini mati.';

            return $summary;
        }

        try {
            $contract = $this->contracts->resolveForSpreadsheetId(
                (string) $spreadsheet->spreadsheet_id, 'lead', false, false,
            );
        } catch (Throwable $exception) {
            return $this->fail($spreadsheet, $summary, $this->reason($exception));
        }

        try {
            return $this->pushWithContract($project, $spreadsheet, $contract, $summary, $backfill, $dryRun);
        } catch (Throwable $exception) {
            return $this->fail($spreadsheet, $summary, $this->reason($exception));
        }
    }

    private function pushWithContract(LeadMaster $project, $spreadsheet, ResolvedSalesLeadSpreadsheetContract $contract, array $summary, bool $backfill, bool $dryRun): array
    {
        $spreadsheetId = (string) $spreadsheet->spreadsheet_id;
        $remote = $this->readTable($spreadsheetId, self::SHEET);
        $headers = $remote['headers'];

        if (! in_array('oasis_sync_id', $headers, true)) {
            if (! $dryRun) {
                $headers = $this->callWithBackoff(fn () => $this->googleSheets->ensureTrailingMetadataColumns(
                    $spreadsheetId, self::SHEET, $contract->sheetId, $headers,
                    SalesLeadSpreadsheetContract::META_HEADERS,
                ));
            }
        }
        $metaIndex = [
            'oasis_sync_id' => array_search('oasis_sync_id', $headers, true),
            'oasis_deleted_at' => array_search('oasis_deleted_at', $headers, true),
            'oasis_deleted_by' => array_search('oasis_deleted_by', $headers, true),
        ];

        $remoteBySync = [];
        $remoteByIdLead = [];
        $dropdownLists = [];
        foreach ($remote['rows'] as $rowNumber => $cells) {
            $syncId = trim((string) ($cells[$metaIndex['oasis_sync_id']] ?? ''));
            if ($syncId !== '') {
                $remoteBySync[$syncId] = $rowNumber;
            }
            $idLead = trim((string) ($cells[$contract->headerMap['id_lead']] ?? ''));
            if ($idLead !== '' && ! isset($remoteByIdLead[$idLead])) {
                $remoteByIdLead[$idLead] = $rowNumber;
            }
            foreach (['sumber_lead', 'kanal_masuk', 'aktivitas_lead'] as $field) {
                $column = $this->fieldColumnBeyondLead($headers, $field);
                if ($column !== null) {
                    $value = trim((string) ($cells[$column] ?? ''));
                    if ($value !== '') {
                        $dropdownLists[$field][$value] = $value;
                    }
                }
            }
        }

        $context = [
            'contract' => $contract,
            'dropdown' => [
                'sumber_lead' => $this->options($contract, 'sumber_lead', $dropdownLists),
                'kanal_masuk' => $this->options($contract, 'kanal_masuk', $dropdownLists),
                'aktivitas_lead' => $this->options($contract, 'aktivitas_lead', $dropdownLists),
                'proyek' => $contract->validationOptions['proyek'] ?? [],
                'status_lead' => $contract->validationOptions['status_lead'] ?? [],
                'sales_pic' => $contract->validationOptions['sales_pic'] ?? [],
            ],
            'promoNames' => $this->promoNames($spreadsheetId),
            'salesPics' => $this->salesPics($spreadsheetId),
        ];
        $context['statusMap'] = config('oasis_sheets.lead_push.status_map', []);
        $context['salesOptions'] = $context['dropdown']['sales_pic'] !== []
            ? $context['dropdown']['sales_pic']
            : array_map(
                fn (string $value): string => trim((string) preg_replace('/^[^,]+,\\s*/', '', $value)),
                array_values($context['salesPics']),
            );
        $summary['validation_options'] = array_filter([
            'status_lead' => $context['dropdown']['status_lead'],
            'proyek' => $context['dropdown']['proyek'],
            'sales_pic' => $contract->validationOptions['sales_pic'] ?? [],
        ], fn (array $options): bool => $options !== []);

        $markers = ProjectLeadPush::query()
            ->where('project_spreadsheet_id', $spreadsheet->id)
            ->get()
            ->keyBy('sales_lead_id');

        $movedMarkers = ProjectLeadPush::query()
            ->where('sales_lead_id', '>', 0)
            ->where('project_spreadsheet_id', '!=', $spreadsheet->id)
            ->with(['projectSpreadsheet', 'salesLead'])
            ->get()
            ->filter(fn (ProjectLeadPush $marker): bool => (int) $marker->salesLead?->project_id === (int) $project->id)
            ->values();

        if ($movedMarkers !== [] && ! $dryRun) {
            foreach ($movedMarkers as $movedMarker) {
                $oldSpreadsheet = $movedMarker->projectSpreadsheet;
                if ($oldSpreadsheet === null || blank($oldSpreadsheet->spreadsheet_id)) {
                    continue;
                }
                $oldContract = $this->contracts->resolveForSpreadsheetId((string) $oldSpreadsheet->spreadsheet_id, 'lead', false, false);
                $oldRemote = $this->readTable((string) $oldSpreadsheet->spreadsheet_id, self::SHEET);
                $oldHeaders = $oldRemote['headers'];
                $oldSyncIndex = array_search('oasis_sync_id', $oldHeaders, true);
                $oldDeletedAtIndex = array_search('oasis_deleted_at', $oldHeaders, true);
                $oldDeletedByIndex = array_search('oasis_deleted_by', $oldHeaders, true);
                $oldRow = null;
                foreach ($oldRemote['rows'] as $rowNumber => $cells) {
                    if (($oldSyncIndex !== false && trim((string) ($cells[$oldSyncIndex] ?? '')) === $movedMarker->sync_id)
                        || trim((string) ($cells[$oldContract->headerMap['id_lead']] ?? '')) === $movedMarker->salesLead?->external_lead_id) {
                        $oldRow = $rowNumber;
                        break;
                    }
                }
                if ($oldRow !== null) {
                    $ranges = [];
                    if ($oldDeletedAtIndex !== false) {
                        $ranges[] = ['range' => self::SHEET.'!'.$this->columnLetter($oldDeletedAtIndex + 1).$oldRow, 'values' => [[now()->toIso8601String()]]];
                    }
                    if ($oldDeletedByIndex !== false) {
                        $ranges[] = ['range' => self::SHEET.'!'.$this->columnLetter($oldDeletedByIndex + 1).$oldRow, 'values' => [['system']]];
                    }
                    if ($ranges !== []) {
                        $this->callWithBackoff(fn () => $this->googleSheets->batchUpdateRanges((string) $oldSpreadsheet->spreadsheet_id, $ranges));
                    }
                    $summary['pindah_proyek']++;
                }
                $movedMarker->delete();
            }
        } elseif ($movedMarkers !== []) {
            $summary['pindah_proyek'] = $movedMarkers->count();
        }

        $query = SalesLead::withTrashed()
            ->where('project_id', $project->id)
            ->with(['sales:id,name'])
            ->orderBy('id');

        $batchSize = $backfill ? 500 : max(1, $query->count());

        foreach ($query->get()->chunk($batchSize) as $leads) {
            $appends = [];
            $appendLeads = [];
            $updates = [];
            $tombstones = [];
            $markerWrites = [];

            foreach ($leads as $lead) {
                $marker = $markers->get($lead->id);
                $syncId = $marker?->sync_id
                    ?? (Str::isUuid((string) $lead->external_sync_id) ? (string) $lead->external_sync_id : (string) Str::uuid());
                $remoteRow = $remoteBySync[$syncId] ?? $remoteByIdLead[$this->idLead($lead)] ?? null;

                if ($lead->trashed()) {
                    if ($remoteRow === null) {
                        $summary['skipped']++;

                        continue;
                    }
                    $alreadyDeleted = trim((string) ($remote['rows'][$remoteRow][$metaIndex['oasis_deleted_at']] ?? '')) !== '';
                    if ($alreadyDeleted) {
                        $summary['skipped']++;

                        continue;
                    }
                    $summary['tombstoned']++;
                    $tombstones[] = ['lead' => $lead, 'row' => $remoteRow, 'sync_id' => $syncId];
                    $markerWrites[] = [$lead, $syncId, $this->hash(['deleted' => true, 'id' => $lead->id]), $remoteRow];

                    continue;
                }

                $values = $this->buildValues($lead, $project, $context, $summary);
                $hash = $this->hash($values);

                if ($marker !== null && ! $backfill && hash_equals($marker->pushed_hash, $hash)) {
                    $summary['skipped']++;

                    continue;
                }

                if ($remoteRow !== null) {
                    $remoteValues = array_combine(self::FIELDS, array_map(
                        fn (string $field): string => trim((string) ($remote['rows'][$remoteRow][$contract->headerMap[$field]] ?? '')),
                        self::FIELDS,
                    ));
                    $expected = array_combine(self::FIELDS, $values);
                    if ($remoteValues === $expected) {
                        $summary['skipped']++;
                        $markerWrites[] = [$lead, $syncId, $hash, $remoteRow];

                        continue;
                    }
                    $summary['updated']++;
                    $updates[] = ['lead' => $lead, 'row' => $remoteRow, 'values' => $values, 'sync_id' => $syncId];
                    $markerWrites[] = [$lead, $syncId, $hash, $remoteRow];

                    continue;
                }

                $summary['appended']++;
                $appends[] = $this->fullWidthRow($values, $syncId, $metaIndex, count($headers));
                $appendLeads[] = [$lead, $syncId, $hash];
            }

            if (! $dryRun) {
                $ranges = [];
                foreach ($updates as $update) {
                    $ranges[] = [
                        'range' => $this->sheet()."!A{$update['row']}:L{$update['row']}",
                        'values' => [$update['values']],
                    ];
                    if ($metaIndex['oasis_sync_id'] !== false) {
                        $ranges[] = [
                            'range' => $this->sheet()."!{$this->columnLetter($metaIndex['oasis_sync_id'] + 1)}{$update['row']}",
                            'values' => [[$update['sync_id']]],
                        ];
                    }
                }
                foreach ($tombstones as $tombstone) {
                    if ($metaIndex['oasis_deleted_at'] !== false) {
                        $ranges[] = [
                            'range' => $this->sheet()."!{$this->columnLetter($metaIndex['oasis_deleted_at'] + 1)}{$tombstone['row']}",
                            'values' => [[now()->toIso8601String()]],
                        ];
                    }
                    if ($metaIndex['oasis_deleted_by'] !== false) {
                        $ranges[] = [
                            'range' => $this->sheet()."!{$this->columnLetter($metaIndex['oasis_deleted_by'] + 1)}{$tombstone['row']}",
                            'values' => [[$tombstone['lead']->deleted_by ?? $tombstone['lead']->updated_by]],
                        ];
                    }
                }
                if ($ranges !== []) {
                    $this->callWithBackoff(fn () => $this->googleSheets->batchUpdateRanges($spreadsheetId, $ranges));
                }

                $firstAppendedRow = null;
                if ($appends !== []) {
                    $result = $this->callWithBackoff(fn () => $this->googleSheets->appendRows(
                        $spreadsheetId,
                        $this->sheet().'!A:'.$this->columnLetter(max(count($headers), ($metaIndex['oasis_sync_id'] ?: 11) + 1)),
                        $appends,
                    ));
                    $firstAppendedRow = $result->rowNumber;
                }

                foreach ($markerWrites as [$lead, $syncId, $hash, $rowNumber]) {
                    $this->storeMarker($spreadsheet, $lead->id, $syncId, $hash, $rowNumber);
                }
                foreach ($appendLeads as $offset => [$lead, $syncId, $hash]) {
                    $this->storeMarker($spreadsheet, $lead->id, $syncId, $hash, $firstAppendedRow === null ? null : $firstAppendedRow + $offset);
                }
            }
        }

        $summary['status'] = 'success';
        $summary['error'] = null;

        if (! $dryRun) {
            $spreadsheet->forceFill([
                'lead_push_last_at' => now(),
                'lead_push_appended_count' => $summary['appended'],
                'lead_push_updated_count' => $summary['updated'],
                'lead_push_skipped_count' => $summary['skipped'],
                'lead_push_last_error' => null,
            ])->saveQuietly();
        }

        if ($dryRun) {
            foreach ($summary['fallback_details'] as $field => $values) {
                arsort($values);
                $summary['fallback_details'][$field] = array_slice($values, 0, 10, true);
            }
        }

        Log::info('project_lead_push', [
            'project_id' => $project->id,
            'appended' => $summary['appended'],
            'updated' => $summary['updated'],
            'skipped' => $summary['skipped'],
            'tombstoned' => $summary['tombstoned'],
            'dry_run' => $dryRun,
            'backfill' => $backfill,
        ]);

        return $summary;
    }

    /** @return list<string> */
    private function buildValues(SalesLead $lead, LeadMaster $project, array $context, array &$summary): array
    {
        $contract = $context['contract'];

        $namaPromo = $this->promoName($lead, $context['promoNames']);
        $sumber = $this->matchOption($lead->effective_source, $context['dropdown']['sumber_lead']);
        if ($sumber === null && trim((string) $lead->effective_source) !== '' && $context['dropdown']['sumber_lead'] !== []) {
            $sumber = self::FALLBACK;
            $this->recordFallback($summary, 'sumber', $lead->effective_source);
            Log::info('project_lead_push_fallback', ['lead_id' => $lead->id, 'field' => 'sumber_lead']);
        }
        $kanal = $this->matchOption($lead->platform, $context['dropdown']['kanal_masuk']);
        if ($kanal === null && trim((string) $lead->platform) !== '' && $context['dropdown']['kanal_masuk'] !== []) {
            $kanal = self::FALLBACK;
            $this->recordFallback($summary, 'kanal', $lead->platform);
            Log::info('project_lead_push_fallback', ['lead_id' => $lead->id, 'field' => 'kanal_masuk']);
        }
        $aktivitasValue = $lead->campaign_name ?: $lead->campaign_id;
        $aktivitas = $this->matchOption($aktivitasValue, $context['dropdown']['aktivitas_lead']);
        if ($aktivitas === null && trim((string) $aktivitasValue) !== '' && $context['dropdown']['aktivitas_lead'] !== []) {
            $aktivitas = self::FALLBACK;
            $this->recordFallback($summary, 'aktivitas', $aktivitasValue);
            Log::info('project_lead_push_fallback', ['lead_id' => $lead->id, 'field' => 'aktivitas_lead']);
        }

        $projectName = $project->sheet_project_name ?: $project->project_name;
        $proyek = $this->matchProjectOption($projectName, $context['dropdown']['proyek']);
        if ($proyek === null && $context['dropdown']['proyek'] !== []) {
            $proyek = $projectName;
            $this->recordFallback($summary, 'proyek', $projectName);
        }
        $proyek ??= $projectName;
        $this->recordMapping($summary, 'proyek', $projectName, $proyek);

        $salesPic = $this->salesPicValue($lead, $context['salesOptions'], $summary);

        $statusLabel = $this->statusLabel($lead);
        $statusMapped = $this->mapConfiguredStatus($statusLabel, $context['statusMap']);
        $status = $this->matchOption($statusMapped, $context['dropdown']['status_lead']);
        if ($status === null && $context['dropdown']['status_lead'] !== []) {
            $this->recordFallback($summary, 'status', $statusMapped);
            Log::info('project_lead_push_fallback', ['lead_id' => $lead->id, 'field' => 'status_lead']);
            $status = $statusMapped;
        }
        $this->recordMapping($summary, 'status', $statusLabel, $status);

        $raw = [
            'id_lead' => $this->idLead($lead),
            'nama_promo' => $namaPromo,
            'tanggal_lead' => $lead->lead_date?->format('Y-m-d') ?? '',
            'sumber_lead' => $sumber ?? (string) $lead->effective_source,
            'kanal_masuk' => $kanal ?? (string) $lead->platform,
            'aktivitas_lead' => $aktivitas ?? (string) ($lead->campaign_name ?: $lead->campaign_id),
            'nama_konsumen' => (string) $lead->customer_name,
            'no_hp' => (string) $lead->phone,
            'proyek' => $proyek,
            'sales_pic' => $salesPic,
            'status_lead' => $status ?? $statusMapped,
            'keterangan' => (string) $lead->notes,
        ];

        return array_map(
            fn (string $field): mixed => $this->normalizeValueForEnteredWrite(
                $field,
                $contract instanceof ResolvedSalesLeadSpreadsheetContract
                    ? $this->contracts->valueForWrite($contract, $field, $raw[$field] ?? '')
                    : ($raw[$field] ?? ''),
            ),
            self::FIELDS,
        );
    }

    private function normalizeValueForEnteredWrite(string $field, mixed $value): string
    {
        $value = (string) $value;
        if ($field === 'tanggal_lead' || $value === '' || str_starts_with($value, "'")) {
            return $value;
        }

        return $field === 'id_lead' || $field === 'no_hp' || ctype_digit($value)
            ? "'".$value
            : $value;
    }

    private function promoName(SalesLead $lead, array $promoNames): string
    {
        $value = trim((string) $lead->id_promo);
        if ($value === '') {
            return 'No Promo';
        }
        $key = $this->normalize($value);

        return $promoNames[$key] ?? 'No Promo';
    }

    private function salesPicValue(SalesLead $lead, array $salesPics, array &$summary): string
    {
        $name = trim((string) ($lead->sales?->name ?? ''));
        if ($name === '') {
            return '';
        }
        $mapped = $this->matchSalesPic($name, $salesPics);
        if ($mapped === null) {
            $summary['sales_pic_fallback']++;
            $this->recordFallback($summary, 'sales_pic', $name);
            Log::info('project_lead_push_sales_pic_name_only', ['lead_id' => $lead->id]);

            return $name;
        }

        $this->recordMapping($summary, 'sales', $name, $mapped);

        return $mapped;
    }

    private function mapConfiguredStatus(string $status, array $map): string
    {
        foreach ($map as $from => $to) {
            if ($this->normalize((string) $from) === $this->normalize($status)) {
                return (string) $to;
            }
        }

        return $status;
    }

    private function statusLabel(SalesLead $lead): string
    {
        return match ($lead->resolveStageV3()) {
            'lead_baru' => 'Baru',
            'dihubungi' => 'Dihubungi',
            'tatap_muka' => 'Tatap Muka',
            'survey' => 'Survey',
            'utj' => 'UTJ',
            'gugur' => 'Gugur',
            default => 'Baru',
        };
    }

    private function idLead(SalesLead $lead): string
    {
        return trim((string) ($lead->external_lead_id ?: $lead->id));
    }

    private function options(ResolvedSalesLeadSpreadsheetContract $contract, string $field, array $dropdownLists): array
    {
        $options = array_values(array_filter(array_map(
            fn (mixed $value): string => trim((string) $value),
            $contract->validationOptions[$field] ?? [],
        ), fn (string $value): bool => $value !== ''));

        if ($options !== []) {
            return $options;
        }

        return array_values($dropdownLists[$field] ?? []);
    }

    private function matchProjectOption(string $value, array $options): ?string
    {
        $exact = $this->matchOption($value, $options);
        if ($exact !== null) {
            return $exact;
        }
        if (count($options) === 1) {
            return $options[0];
        }
        $candidates = array_filter($options, fn (string $option): bool => preg_match('/\\b'.preg_quote($value, '/').'\\b/iu', $option) === 1);

        return count($candidates) === 1 ? array_values($candidates)[0] : null;
    }

    private function matchSalesPic(string $value, array $salesPics): ?string
    {
        $exact = $salesPics[$this->normalize($value)] ?? null;
        if ($exact !== null) {
            return $exact;
        }
        $matches = array_filter($salesPics, fn (string $option): bool => preg_match('/^'.preg_quote($value, '/').'\\b/iu', $option) === 1);

        return count($matches) === 1 ? array_values($matches)[0] : null;
    }

    private function matchOption(?string $value, array $options): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || $options === []) {
            return null;
        }
        foreach ($options as $option) {
            if ($this->normalize($option) === $this->normalize($value)) {
                return $option;
            }
        }

        return null;
    }

    /** @return array<string,string> normalized promo name/id -> nama promo */
    private function promoNames(string $spreadsheetId): array
    {
        $table = $this->readTableIfExists($spreadsheetId, 'Promo');
        if ($table === null) {
            return [];
        }
        $headers = array_map(fn (string $header): string => $this->normalize($header), $table['headers']);
        $nameIndex = array_search($this->normalize('Nama Promo'), $headers, true);
        $idIndex = array_search($this->normalize('ID Promo'), $headers, true);
        if ($nameIndex === false) {
            return [];
        }
        $map = [];
        foreach ($table['rows'] as $cells) {
            $name = trim((string) ($cells[$nameIndex] ?? ''));
            if ($name === '') {
                continue;
            }
            $map[$this->normalize($name)] = $name;
            if ($idIndex !== false) {
                $id = trim((string) ($cells[$idIndex] ?? ''));
                if ($id !== '') {
                    $map[$this->normalize($id)] = $name;
                }
            }
        }

        return $map;
    }

    /** @return array<string,string> normalized nama sales -> "NIK, Nama" */
    private function salesPics(string $spreadsheetId): array
    {
        $table = $this->readTableIfExists($spreadsheetId, 'Data Sales');
        if ($table === null) {
            return [];
        }
        $headers = array_map(fn (string $header): string => $this->normalize($header), $table['headers']);
        $nameIndex = array_search($this->normalize('Nama Sales'), $headers, true);
        $nikIndex = array_search($this->normalize('NIK Sales'), $headers, true);
        $composedIndex = array_search($this->normalize('NIK, Nama'), $headers, true);
        if ($nameIndex === false) {
            return [];
        }
        $map = [];
        foreach ($table['rows'] as $cells) {
            $name = trim((string) ($cells[$nameIndex] ?? ''));
            if ($name === '') {
                continue;
            }
            if ($composedIndex !== false && trim((string) ($cells[$composedIndex] ?? '')) !== '') {
                $map[$this->normalize($name)] = trim((string) $cells[$composedIndex]);
            } elseif ($nikIndex !== false && trim((string) ($cells[$nikIndex] ?? '')) !== '') {
                $map[$this->normalize($name)] = trim((string) $cells[$nikIndex]).', '.$name;
            } else {
                $map[$this->normalize($name)] = $name;
            }
        }

        return $map;
    }

    private function readTableIfExists(string $spreadsheetId, string $sheet): ?array
    {
        try {
            $titles = $this->callWithBackoff(fn () => $this->googleSheets->sheetTitles($spreadsheetId));
        } catch (Throwable) {
            return null;
        }
        foreach ($titles as $title) {
            if ($this->normalize($title) === $this->normalize($sheet)) {
                return $this->readTable($spreadsheetId, $title);
            }
        }

        return null;
    }

    /** @return array{headers:list<string>,rows:array<int,list<string>>} */
    private function readTable(string $spreadsheetId, string $sheet): array
    {
        $raw = $this->callWithBackoff(fn () => $this->googleSheets->batchGetRaw(
            $spreadsheetId,
            [$this->quote($sheet).'!A:ZZ'],
            'FORMATTED_VALUE',
        ));
        $values = $raw[$sheet] ?? array_values($raw)[0] ?? [];
        $headers = array_map(fn (mixed $value): string => trim((string) $value), $values[0] ?? []);
        $rows = [];
        foreach (array_slice($values, 1) as $offset => $cells) {
            $rows[$offset + 2] = array_map(fn (mixed $value): string => trim((string) $value), $cells);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function fullWidthRow(array $values, string $syncId, array $metaIndex, int $headerCount): array
    {
        $width = max($headerCount, 12, ($metaIndex['oasis_sync_id'] ?: 11) + 1);
        $row = array_fill(0, $width, null);
        foreach (array_values($values) as $index => $value) {
            $row[$index] = $value;
        }
        if ($metaIndex['oasis_sync_id'] !== false) {
            $row[$metaIndex['oasis_sync_id']] = $syncId;
        }

        return $row;
    }

    private function fieldColumnBeyondLead(array $headers, string $field): ?int
    {
        foreach ($headers as $index => $header) {
            if ($index >= 12 && $this->normalize($header) === $this->normalize($field)) {
                return $index;
            }
        }

        return null;
    }

    private function storeMarker($spreadsheet, int $leadId, string $syncId, string $hash, ?int $rowNumber): void
    {
        ProjectLeadPush::query()->updateOrCreate(
            ['project_spreadsheet_id' => $spreadsheet->id, 'sales_lead_id' => $leadId],
            ['sync_id' => $syncId, 'pushed_hash' => $hash, 'pushed_at' => now(), 'sheet_row_number' => $rowNumber],
        );
    }

    private function fail($spreadsheet, array $summary, string $reason): array
    {
        $summary['status'] = 'gagal';
        $summary['error'] = $reason;
        $spreadsheet->forceFill(['lead_push_last_error' => $reason])->saveQuietly();
        Log::warning('project_lead_push_failed', ['project_spreadsheet_id' => $spreadsheet->id, 'reason' => $reason]);

        return $summary;
    }

    private function reason(Throwable $exception): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', $exception->getMessage()));
        $lower = Str::lower($message);

        if (str_contains($lower, '429') || str_contains($lower, 'rate limit') || str_contains($lower, 'too many requests')) {
            return 'Google membatasi permintaan sementara. Coba lagi beberapa menit lagi.';
        }
        if (str_contains($lower, '403') || str_contains($lower, 'permission')) {
            return 'Izin ditolak (403): aplikasi tidak punya akses ke file proyek.';
        }
        if (str_contains($lower, 'tidak ditemukan pada spreadsheet')) {
            return 'Tab Lead tidak ada pada file proyek. '.$message;
        }
        if (str_contains($lower, 'tidak memiliki header wajib') || str_contains($lower, 'header wajib')) {
            return 'Kolom wajib hilang pada tab Lead. '.$message;
        }
        if (str_contains($lower, '404') || str_contains($lower, 'not found')) {
            return 'File tidak ditemukan (404): periksa kembali ID spreadsheet proyek.';
        }

        return Str::limit($message === '' ? $exception::class : $message, 240, '');
    }

    private function callWithBackoff(callable $operation): mixed
    {
        $attempt = 0;
        while (true) {
            try {
                return $operation();
            } catch (Throwable $exception) {
                $attempt++;
                $message = Str::lower($exception->getMessage());
                $retryable = str_contains($message, '429')
                    || str_contains($message, '500')
                    || str_contains($message, '502')
                    || str_contains($message, '503')
                    || str_contains($message, '504')
                    || str_contains($message, 'rate');
                if (! $retryable || $attempt >= 3) {
                    throw $exception;
                }
                usleep((int) (250_000 * (2 ** ($attempt - 1))));
            }
        }
    }

    private function hash(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function recordFallback(array &$summary, string $field, mixed $value): void
    {
        $summary['fallback']++;
        $summary['fallback_details'][$field][(string) $value] = ($summary['fallback_details'][$field][(string) $value] ?? 0) + 1;
    }

    private function recordMapping(array &$summary, string $field, string $from, ?string $to): void
    {
        if ($from === '' || $to === null || $from === $to) {
            return;
        }
        $key = $from.' → '.$to;
        $summary['mapped_details'][$field][$key] = ($summary['mapped_details'][$field][$key] ?? 0) + 1;
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }

    private function sheet(): string
    {
        return $this->quote(self::SHEET);
    }

    private function quote(string $sheet): string
    {
        return "'".str_replace("'", "''", $sheet)."'";
    }

    private function columnLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $column--;
            $letter = chr(65 + ($column % 26)).$letter;
            $column = intdiv($column, 26);
        }

        return $letter;
    }
}
