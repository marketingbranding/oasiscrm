<?php

namespace App\Services;

use App\Models\ProjectPromo;
use App\Models\ProjectSpreadsheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Membaca tab "Promo" setiap file spreadsheet proyek dan menyimpannya sebagai
 * daftar promo per proyek. Hanya memakai panggilan baca Google; tidak menulis
 * ke spreadsheet.
 */
class ProjectPromoSheetSyncService
{
    public const SHEET = 'Promo';

    public function __construct(
        private readonly GoogleSheetsApiService $googleSheets,
        private readonly GoogleSheetsRequestRetry $retry,
        private readonly ProjectPromoSheetParser $parser,
    ) {}

    /**
     * @return array{projects: list<array<string,mixed>>, totals: array<string,int>}
     */
    public function sync(?int $projectId = null, bool $dryRun = false): array
    {
        $spreadsheets = ProjectSpreadsheet::query()
            ->where('is_active', true)
            ->when($projectId !== null, fn ($query) => $query->where('lead_master_id', $projectId))
            ->with('project')
            ->orderBy('lead_master_id')
            ->get();

        $projects = [];
        foreach ($spreadsheets as $spreadsheet) {
            $projects[] = $this->syncProject($spreadsheet, $dryRun);
        }

        return ['projects' => $projects, 'totals' => $this->totals($projects)];
    }

    /** @return array<string,mixed> */
    private function syncProject(ProjectSpreadsheet $spreadsheet, bool $dryRun): array
    {
        $summary = [
            'project_id' => (int) $spreadsheet->lead_master_id,
            'project_name' => (string) ($spreadsheet->project?->project_name ?? $spreadsheet->lead_master_id),
            'ok' => false,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'removed' => 0,
            'warnings' => [],
            'merges' => [],
            'error' => null,
        ];

        try {
            $read = $this->readEntries($spreadsheet);
        } catch (Throwable $exception) {
            $summary['error'] = $this->message($exception);
            if (! $dryRun) {
                $spreadsheet->forceFill(['promo_sync_error' => $summary['error']])->save();
            }

            return $summary;
        }

        $warnings = $read['warnings'];
        $summary['merges'] = $read['merges'];

        if ($read['entries'] === []) {
            $warnings[] = 'Tab Promo terbaca tetapi belum berisi promo.';
        }

        try {
            $applied = $this->apply($spreadsheet, $read['entries'], $dryRun, $read['name_errors'] === 0);
        } catch (Throwable $exception) {
            $summary['error'] = 'Gagal menyimpan promo: '.trim(mb_substr($exception->getMessage(), 0, 200));
            $summary['warnings'] = $warnings;
            if (! $dryRun) {
                $spreadsheet->forceFill(['promo_sync_error' => $summary['error']])->save();
            }

            return $summary;
        }

        $summary = [...$summary, ...$applied];
        $summary['warnings'] = $warnings;
        $summary['ok'] = $summary['error'] === null;

        if (! $dryRun) {
            $spreadsheet->forceFill([
                'promo_synced_at' => now(),
                'promo_sync_error' => $warnings === [] ? null : implode(' ', $warnings),
            ])->save();
        }

        return $summary;
    }

    /**
     * @return array{entries: list<array<string,mixed>>, warnings: list<string>, merges: list<string>, name_errors: int}
     */
    private function readEntries(ProjectSpreadsheet $spreadsheet): array
    {
        $spreadsheetId = trim((string) $spreadsheet->spreadsheet_id);
        if ($spreadsheetId === '') {
            throw new RuntimeException('ID file spreadsheet proyek belum diatur.');
        }

        $titles = $this->retry->run(fn () => $this->googleSheets->sheetTitles($spreadsheetId));
        $tab = null;
        foreach ($titles as $title) {
            if ($this->parser->normalizeName((string) $title) === $this->parser->normalizeName(self::SHEET)) {
                $tab = (string) $title;
                break;
            }
        }
        if ($tab === null) {
            throw new RuntimeException('Tab Promo tidak ada pada file spreadsheet proyek.');
        }

        $raw = $this->retry->run(fn () => $this->googleSheets->batchGetRaw(
            $spreadsheetId,
            [$this->quote($tab).'!A1:Z2000'],
            'UNFORMATTED_VALUE',
        ));
        $rows = $raw[$tab] ?? array_values($raw)[0] ?? [];

        $headerRowIndex = $this->parser->headerRowIndex($rows);
        if ($headerRowIndex === null) {
            throw new RuntimeException('Kolom "Nama Promo" tidak ada pada tab Promo.');
        }

        return $this->parser->parse($rows, $headerRowIndex);
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @return array{created:int,updated:int,unchanged:int,removed:int}
     */
    private function apply(ProjectSpreadsheet $spreadsheet, array $entries, bool $dryRun, bool $allowRemoval): array
    {
        $existing = ProjectPromo::query()
            ->where('lead_master_id', $spreadsheet->lead_master_id)
            ->get()
            ->keyBy('name_normalized');

        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
        $seen = [];
        $now = now();
        $projectId = (int) $spreadsheet->lead_master_id;

        $work = function () use ($entries, $existing, $projectId, $allowRemoval, &$counts, &$seen, $now): void {
            foreach ($entries as $entry) {
                $seen[] = $entry['name_normalized'];
                $promo = $existing->get($entry['name_normalized']);
                $attributes = [
                    'code' => $entry['code'],
                    'name' => $entry['name'],
                    'name_normalized' => $entry['name_normalized'],
                    'start_date' => $entry['start_date'],
                    'end_date' => $entry['end_date'],
                    'description' => $entry['description'],
                    'row_number' => $entry['row_number'],
                    'removed_at' => null,
                ];

                if ($promo === null) {
                    ProjectPromo::create($attributes + ['lead_master_id' => $projectId]);
                    $counts['created']++;

                    continue;
                }
                if ($this->differs($promo, $attributes)) {
                    $promo->forceFill($attributes + ['updated_at' => $now])->save();
                    $counts['updated']++;

                    continue;
                }
                $counts['unchanged']++;
            }

            if ($entries !== [] && $allowRemoval) {
                foreach ($existing as $promo) {
                    if ($promo->removed_at === null && ! in_array($promo->name_normalized, $seen, true)) {
                        $promo->forceFill(['removed_at' => $now, 'updated_at' => $now])->save();
                        $counts['removed']++;
                    }
                }
            }
        };

        if ($dryRun) {
            $this->countOnly($entries, $existing, $counts, $allowRemoval);

            return $counts;
        }

        DB::transaction($work);

        return $counts;
    }

    /** @param  array<string,mixed>  $attributes */
    private function differs(ProjectPromo $promo, array $attributes): bool
    {
        return (string) $promo->code !== (string) $attributes['code']
            || (string) $promo->name !== (string) $attributes['name']
            || $promo->start_date?->toDateString() !== $attributes['start_date']
            || $promo->end_date?->toDateString() !== $attributes['end_date']
            || (string) $promo->description !== (string) $attributes['description']
            || (int) $promo->row_number !== (int) $attributes['row_number']
            || $promo->removed_at !== null;
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @param  Collection<string,ProjectPromo>  $existing
     * @param  array<string,int>  $counts
     */
    private function countOnly(array $entries, $existing, array &$counts, bool $allowRemoval): void
    {
        $seen = [];
        foreach ($entries as $entry) {
            $seen[] = $entry['name_normalized'];
            $promo = $existing->get($entry['name_normalized']);
            if ($promo === null) {
                $counts['created']++;
            } elseif ($this->differs($promo, [...$entry, 'removed_at' => null])) {
                $counts['updated']++;
            } else {
                $counts['unchanged']++;
            }
        }
        if ($entries !== [] && $allowRemoval) {
            $counts['removed'] = $existing->filter(
                fn (ProjectPromo $promo): bool => $promo->removed_at === null && ! in_array($promo->name_normalized, $seen, true),
            )->count();
        }
    }

    private function quote(string $sheet): string
    {
        return "'".str_replace("'", "''", $sheet)."'";
    }

    private function message(Throwable $exception): string
    {
        $httpCode = $this->retry->httpCode($exception);

        return match (true) {
            $httpCode === 403 => 'Izin ditolak (403): aplikasi tidak punya akses ke file proyek.',
            $httpCode === 404 => 'File tidak ditemukan (404): periksa kembali ID spreadsheet proyek.',
            $httpCode === 429 => 'Google membatasi permintaan sementara. Coba lagi beberapa menit lagi.',
            $httpCode !== null && $httpCode >= 500 => "Google gagal memproses permintaan ({$httpCode}). Coba lagi nanti.",
            default => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Gagal membaca tab Promo: '.trim(mb_substr($exception->getMessage(), 0, 200)),
        };
    }

    /** @param  list<array<string,mixed>>  $projects */
    private function totals(array $projects): array
    {
        $totals = ['projects' => count($projects), 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'warnings' => 0, 'failed' => 0];
        foreach ($projects as $project) {
            foreach (['created', 'updated', 'unchanged', 'removed'] as $key) {
                $totals[$key] += (int) $project[$key];
            }
            $totals['warnings'] += count($project['warnings']);
            if (! $project['ok']) {
                $totals['failed']++;
            }
        }

        return $totals;
    }
}
