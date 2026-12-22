<?php

namespace App\Services;

use App\Models\LeadMaster;
use App\Models\ProjectLeadPush;
use App\Models\SalesLead;
use App\ValueObjects\ResolvedSalesLeadSpreadsheetContract;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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

        $step = 'baca daftar tab';
        try {
            // Daftar tab dibaca satu kali per run lalu dipakai bersama kontrak,
            // tab Promo, dan tab Data Sales agar kuota Google lebih hemat.
            $titles = $this->callWithBackoff(fn () => $this->googleSheets->sheetTitles((string) $spreadsheet->spreadsheet_id));
            $step = 'baca kontrak';
            // Resolusi kontrak di sini hanya membaca (allowRemoteMutation=false),
            // jadi aman diulang dengan backoff yang sama saat Google membatasi.
            $contract = $this->callWithBackoff(fn () => $this->contracts->resolveForSpreadsheetId(
                (string) $spreadsheet->spreadsheet_id, 'lead', false, false, $titles,
            ));
        } catch (Throwable $exception) {
            return $this->fail($spreadsheet, $summary, $this->reason($exception), $step, $exception);
        }

        try {
            return $this->pushWithContract($project, $spreadsheet, $contract, $summary, $backfill, $dryRun, $titles, $step);
        } catch (Throwable $exception) {
            return $this->fail($spreadsheet, $summary, $this->reason($exception), $step, $exception);
        }
    }

    /** @param list<string> $titles */
    private function pushWithContract(LeadMaster $project, $spreadsheet, ResolvedSalesLeadSpreadsheetContract $contract, array &$summary, bool $backfill, bool $dryRun, array $titles, string &$step): array
    {
        $spreadsheetId = (string) $spreadsheet->spreadsheet_id;
        $step = 'baca tab '.self::SHEET;
        $remote = $this->readTable($spreadsheetId, self::SHEET);
        $headers = $remote['headers'];

        $metadataPresent = array_values(array_intersect(SalesLeadSpreadsheetContract::META_HEADERS, $headers));
        if ($metadataPresent !== [] && count($metadataPresent) !== count(SalesLeadSpreadsheetContract::META_HEADERS)) {
            $missingMetadata = array_values(array_diff(SalesLeadSpreadsheetContract::META_HEADERS, $headers));
            throw new \DomainException('Kolom metadata tab Lead tidak lengkap. Kolom yang hilang: '.implode(', ', $missingMetadata).'.');
        }
        if ($metadataPresent === [] && ! $dryRun) {
            $step = 'tulis header';
            $headers = $this->callWithBackoff(fn () => $this->googleSheets->ensureTrailingMetadataColumns(
                $spreadsheetId, self::SHEET, $contract->sheetId, $headers,
                SalesLeadSpreadsheetContract::META_HEADERS,
            ));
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

        $step = 'baca tab Promo';
        $promoNames = $this->promoNames($spreadsheetId, $titles);
        $step = 'baca tab Data Sales';
        $salesPics = $this->salesPics($spreadsheetId, $titles);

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
            'promoNames' => $promoNames,
            'salesPics' => $salesPics,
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
            $oldTitlesBySpreadsheet = [];
            foreach ($movedMarkers as $movedMarker) {
                $oldSpreadsheet = $movedMarker->projectSpreadsheet;
                if ($oldSpreadsheet === null || blank($oldSpreadsheet->spreadsheet_id)) {
                    continue;
                }
                $oldSpreadsheetId = (string) $oldSpreadsheet->spreadsheet_id;
                $step = 'baca daftar tab proyek lama';
                $oldTitlesBySpreadsheet[$oldSpreadsheetId] ??= $this->callWithBackoff(fn () => $this->googleSheets->sheetTitles($oldSpreadsheetId));
                $step = 'baca kontrak proyek lama';
                $oldContract = $this->callWithBackoff(fn () => $this->contracts->resolveForSpreadsheetId($oldSpreadsheetId, 'lead', false, false, $oldTitlesBySpreadsheet[$oldSpreadsheetId]));
                $step = 'baca tab Lead proyek lama';
                $oldRemote = $this->readTable($oldSpreadsheetId, self::SHEET);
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
                        $step = 'tulis tombstone pindah proyek';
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

        $nextWriteRow = $this->nextLeadWriteRow($remote['rows']);
        $gridRowCount = $this->leadGridRowCount($spreadsheetId);
        $batchNumber = 0;
        foreach ($query->get()->chunk($batchSize) as $leads) {
            $batchNumber++;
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
                    $updates[] = ['lead' => $lead, 'row' => $remoteRow, 'values' => $values, 'sync_id' => $syncId];
                    $markerWrites[] = [$lead, $syncId, $hash, $remoteRow];

                    continue;
                }

                $appends[] = $this->fullWidthRow($values, $syncId, $metaIndex, count($headers));
                $appendLeads[] = [$lead, $syncId, $hash];
            }

            if (! $dryRun) {
                $ranges = [];
                foreach ($updates as $update) {
                    $ranges[] = [
                        'range' => $this->sheet()."!A{$update['row']}:L{$update['row']}",
                        'values' => [array_slice($update['values'], 0, 12)],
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
                    $step = "tulis batch ke-{$batchNumber}";
                    $this->callWithBackoff(fn () => $this->googleSheets->batchUpdateRanges($spreadsheetId, $ranges));
                    // Baru dihitung setelah batch benar-benar tertulis, supaya
                    // laporan gagal tetap menunjukkan jumlah batch sebelumnya.
                    $summary['updated'] += count($updates);
                    $summary['tombstoned'] += count($tombstones);
                }

                $firstAppendedRow = null;
                if ($appends !== []) {
                    $firstAppendedRow = $nextWriteRow;
                    $lastWriteRow = $firstAppendedRow + count($appends) - 1;
                    $requiredRows = $lastWriteRow - $gridRowCount;
                    if ($requiredRows > 0) {
                        $step = "tambah baris grid batch ke-{$batchNumber}";
                        // appendDimension mengubah ukuran grid saja; tidak menyisipkan
                        // baris di tengah dan tidak boleh diulang pada 5xx.
                        $this->callWithBackoff(
                            fn () => $this->googleSheets->appendDimension($spreadsheetId, $contract->sheetId, $requiredRows),
                            retryOnServerError: false,
                        );
                        $gridRowCount = $lastWriteRow;
                    }
                    $step = "append batch ke-{$batchNumber}";
                    $dataRange = $this->sheet()."!A{$firstAppendedRow}:L{$lastWriteRow}";
                    $syncColumn = $metaIndex['oasis_sync_id'] === false ? null : $this->columnLetter($metaIndex['oasis_sync_id'] + 1);
                    $writeRanges = [[
                        'range' => $dataRange,
                        'values' => array_map(fn (array $row): array => array_slice($row, 0, 12), $appends),
                    ]];
                    if ($syncColumn !== null) {
                        $writeRanges[] = [
                            'range' => $this->sheet()."!{$syncColumn}{$firstAppendedRow}:{$syncColumn}{$lastWriteRow}",
                            'values' => array_map(fn (array $row): array => [$row[$metaIndex['oasis_sync_id']] ?? ''], $appends),
                        ];
                    }
                    $this->callWithBackoff(fn () => $this->googleSheets->batchUpdateRanges($spreadsheetId, $writeRanges));
                    $nextWriteRow = $lastWriteRow + 1;
                    $summary['appended'] += count($appends);
                }

                foreach ($markerWrites as [$lead, $syncId, $hash, $rowNumber]) {
                    $this->storeMarker($spreadsheet, $lead->id, $syncId, $hash, $rowNumber);
                }
                foreach ($appendLeads as $offset => [$lead, $syncId, $hash]) {
                    $this->storeMarker($spreadsheet, $lead->id, $syncId, $hash, $firstAppendedRow === null ? null : $firstAppendedRow + $offset);
                }
            } else {
                // Dry-run tidak menulis, jadi yang dilaporkan adalah rencana batch ini.
                $summary['appended'] += count($appends);
                $summary['updated'] += count($updates);
                $summary['tombstoned'] += count($tombstones);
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
            'no_hp' => $this->normalizeProjectLeadPhone($lead->phone),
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

    private function normalizeProjectLeadPhone(?string $phone): string
    {
        $value = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', (string) $phone);
        $value = (string) preg_replace('/[\p{Pd}\x{2212}]/u', '-', $value);
        $value = trim((string) preg_replace('/[\p{Zs}\x{0009}]/u', ' ', $value));
        if ($value === '' || preg_match('/[[:alpha:]]/u', $value) === 1) {
            return $value;
        }

        if (preg_match('/[\\/,;&]/', $value) === 1) {
            return $value;
        }

        $compact = str_replace([' ', "\u{00A0}", '-', '.', '(', ')'], '', $value);
        if (str_starts_with($compact, '+620')) {
            $compact = '0'.substr($compact, 4);
        } elseif (str_starts_with($compact, '620')) {
            $compact = '0'.substr($compact, 3);
        } elseif (str_starts_with($compact, '+62')) {
            $compact = '0'.substr($compact, 3);
        } elseif (str_starts_with($compact, '62')) {
            $compact = '0'.substr($compact, 2);
        } elseif (preg_match('/^8\d{8,11}$/', $compact) === 1) {
            $compact = '0'.$compact;
        }

        return preg_match('/^0\d{8,13}$/', $compact) === 1 ? $compact : $value;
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
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // $salesPics kini list biasa berisi nilai opsi, bukan map ternormalisasi:
        // cocokkan persis (case-insensitive) terhadap nilai opsi dulu, agar
        // "Arif" tidak dianggap ambigu bila dropdown juga memuat "Arif Budi".
        foreach ($salesPics as $option) {
            if ($this->normalize((string) $option) === $this->normalize($value)) {
                return (string) $option;
            }
        }
        // Dukungan bentuk map lama (kunci ternormalisasi -> nilai opsi).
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

    /**
     * @param  list<string>|null  $titles
     * @return array<string,string> normalized promo name/id -> nama promo
     */
    private function promoNames(string $spreadsheetId, ?array $titles = null): array
    {
        $table = $this->readTableIfExists($spreadsheetId, 'Promo', $titles);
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

    /**
     * @param  list<string>|null  $titles
     * @return array<string,string> normalized nama sales -> "NIK, Nama"
     */
    private function salesPics(string $spreadsheetId, ?array $titles = null): array
    {
        $table = $this->readTableIfExists($spreadsheetId, 'Data Sales', $titles);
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

    /** @param list<string>|null $titles */
    private function readTableIfExists(string $spreadsheetId, string $sheet, ?array $titles = null): ?array
    {
        if ($titles === null) {
            try {
                $titles = $this->callWithBackoff(fn () => $this->googleSheets->sheetTitles($spreadsheetId));
            } catch (Throwable) {
                return null;
            }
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

    /** @param array<int, list<string>> $rows */
    private function nextLeadWriteRow(array $rows): int
    {
        $lastLeadRow = 1;
        foreach ($rows as $rowNumber => $cells) {
            $leadCells = array_slice($cells, 0, 12);
            if (collect($leadCells)->contains(fn (mixed $value): bool => trim((string) $value) !== '')) {
                $lastLeadRow = max($lastLeadRow, (int) $rowNumber);
            }
        }

        return max(2, $lastLeadRow + 1);
    }

    private function leadGridRowCount(string $spreadsheetId): int
    {
        $metadata = $this->googleSheets->sheetMetadata($spreadsheetId);
        foreach ($metadata as $sheet) {
            if ($this->normalize((string) ($sheet['title'] ?? '')) === $this->normalize(self::SHEET)) {
                return max(1, (int) ($sheet['row_count'] ?? 1));
            }
        }

        return 1;
    }

    private function fullWidthRow(array $values, string $syncId, array $metaIndex, int $headerCount): array
    {
        $width = max($headerCount, 12, ($metaIndex['oasis_sync_id'] ?: 11) + 1);
        $row = array_fill(0, $width, '');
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

    private function fail($spreadsheet, array $summary, string $reason, string $step = 'tidak diketahui', ?Throwable $exception = null): array
    {
        $summary['status'] = 'gagal';
        $summary['error'] = $reason;
        $spreadsheet->forceFill(['lead_push_last_error' => $reason])->saveQuietly();
        // Hanya metrik kegagalan Google yang aman dicatat: tidak ada isi baris,
        // nama konsumen, nomor HP, atau kredensial di konteks log ini.
        $context = [
            'project_spreadsheet_id' => $spreadsheet->id,
            'reason' => $reason,
            'step' => $step,
            'http_code' => $exception !== null ? $this->httpCode($exception) : null,
            'appended' => $summary['appended'] ?? 0,
            'updated' => $summary['updated'] ?? 0,
        ];
        if ($this->httpCode($exception ?? new \RuntimeException) === 400) {
            $context['error_type'] = $this->googleErrorType($exception);
        }
        $googleErrors = $exception !== null ? $this->googleErrorDetails($exception) : [];
        if ($googleErrors !== []) {
            $context['google_errors'] = $googleErrors;
        }
        $retryAfter = $exception !== null ? $this->retryAfterSeconds($exception) : null;
        if ($retryAfter !== null) {
            $context['retry_after_seconds'] = $retryAfter;
        }
        Log::warning('project_lead_push_failed', $context);

        return $summary;
    }

    private function httpCode(Throwable $exception): ?int
    {
        for ($current = $exception, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
            $code = $current->getCode();
            if (is_int($code) && $code >= 100 && $code <= 599) {
                return $code;
            }
            if (is_string($code) && ctype_digit($code) && (int) $code >= 100 && (int) $code <= 599) {
                return (int) $code;
            }
            if (method_exists($current, 'getResponse')) {
                try {
                    $response = $current->getResponse();
                    $status = $response !== null && method_exists($response, 'getStatusCode') ? (int) $response->getStatusCode() : 0;
                    if ($status >= 100 && $status <= 599) {
                        return $status;
                    }
                } catch (Throwable) {
                    // Respons tidak tersedia; lanjutkan ke previous.
                }
            }
        }

        return null;
    }

    private function googleErrorType(?Throwable $exception): string
    {
        foreach ($this->googleErrorDetails($exception ?? new \RuntimeException) as $error) {
            if (($error['reason'] ?? null) === 'invalid') {
                return 'invalid_json_payload';
            }
        }

        return 'invalid_request';
    }

    /** @return list<array<string,string>> */
    private function googleErrorDetails(Throwable $exception): array
    {
        for ($current = $exception, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
            if (! $current instanceof GoogleServiceException || ! method_exists($current, 'getErrors')) {
                continue;
            }
            $details = [];
            foreach ((array) $current->getErrors() as $error) {
                if (! is_array($error)) {
                    continue;
                }
                $detail = [];
                foreach (['domain', 'reason', 'locationType', 'location'] as $key) {
                    if (isset($error[$key]) && is_string($error[$key]) && $error[$key] !== '') {
                        $detail[$key] = Str::limit($error[$key], 120, '');
                    }
                }
                if ($detail !== []) {
                    $details[] = $detail;
                }
            }
            if ($details !== []) {
                return $details;
            }
        }

        return [];
    }

    private function retryAfterSeconds(Throwable $exception): ?int
    {
        for ($current = $exception, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
            if (! method_exists($current, 'getResponse')) {
                continue;
            }
            try {
                $response = $current->getResponse();
                $header = $response !== null && method_exists($response, 'getHeaderLine') ? trim((string) $response->getHeaderLine('Retry-After')) : '';
                if ($header !== '' && ctype_digit($header)) {
                    return (int) $header;
                }
            } catch (Throwable) {
                // Header tidak tersedia; abaikan.
            }
        }

        return null;
    }

    private function reason(Throwable $exception): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', $exception->getMessage()));
        $lower = Str::lower($message);

        $httpCode = $this->httpCode($exception);
        if ($httpCode !== null) {
            return match ($httpCode) {
                400 => 'Google menolak format data yang dikirim (400). Data belum tertulis pada langkah ini.',
                403 => 'Izin ditolak (403): aplikasi tidak punya akses ke file proyek.',
                404 => 'File tidak ditemukan (404): periksa kembali ID spreadsheet proyek.',
                429 => 'Google membatasi permintaan sementara. Coba lagi beberapa menit lagi.',
                default => $httpCode >= 500 && $httpCode <= 599
                    ? "Google gagal memproses permintaan ({$httpCode}). Coba lagi nanti."
                    : "Google menolak permintaan ({$httpCode}). Data belum tertulis pada langkah ini.",
            };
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

    /**
     * Jenis kegagalan dikenali dari kode HTTP exception (getCode()), bukan
     * dari teks pesan. 429 memakai jeda kuota yang panjang (5/15/30/60 detik
     * + jitter, maks. 5 percobaan); 5xx memakai jeda pendek seperti semula
     * (maks. 3 percobaan). Operasi yang mengubah ukuran grid menonaktifkan
     * pengulangan 5xx ($retryOnServerError = false).
     */
    private function callWithBackoff(callable $operation, bool $retryOnServerError = true): mixed
    {
        $quotaAttempt = 0;
        $serverAttempt = 0;
        while (true) {
            try {
                return $operation();
            } catch (Throwable $exception) {
                $httpCode = $this->httpCode($exception);

                if ($httpCode === 429) {
                    $quotaAttempt++;
                    if ($quotaAttempt >= 5) {
                        throw $exception;
                    }
                    $baseSeconds = [1 => 5, 2 => 15, 3 => 30, 4 => 60][$quotaAttempt];
                    Sleep::for($baseSeconds)->seconds()->and(random_int(0, 999))->milliseconds();

                    continue;
                }

                if ($retryOnServerError && in_array($httpCode, [500, 502, 503, 504], true)) {
                    $serverAttempt++;
                    if ($serverAttempt >= 3) {
                        throw $exception;
                    }
                    Sleep::for(250 * (2 ** ($serverAttempt - 1)))->milliseconds();

                    continue;
                }

                throw $exception;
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
