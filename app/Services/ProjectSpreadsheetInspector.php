<?php

namespace App\Services;

use App\Models\LeadMaster;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ProjectSpreadsheetInspector
{
    /** @var list<string> */
    public const REQUIRED_TABS = ['Akad', 'PSJB', 'trx_master', 'project_registry', 'Data Sales'];

    public function __construct(private readonly GoogleSheetsApiService $googleSheets) {}

    /**
     * Baca hanya daftar tab (metadata) dan baris judul (baris 1) tiap tab.
     * Tidak pernah membaca baris data dan tidak menulis ke spreadsheet.
     *
     * @return array{status:string,project_id:int,tab_count:int,required_found:list<string>,required_missing:list<string>,error:?string,share_hint:?string,checked_at:string}
     */
    public function inspectProject(LeadMaster $project): array
    {
        $row = $project->spreadsheet;
        $checkedAt = now();
        $base = [
            'status' => 'skipped',
            'project_id' => $project->id,
            'tab_count' => 0,
            'required_found' => [],
            'required_missing' => self::REQUIRED_TABS,
            'error' => null,
            'share_hint' => null,
            'checked_at' => $checkedAt->toJSON(),
        ];

        if ($row === null || blank($row->spreadsheet_id)) {
            return $base;
        }

        try {
            $metadata = $this->googleSheets->sheetMetadata((string) $row->spreadsheet_id);
            $ranges = array_map(
                fn (array $sheet): string => $this->googleSheets->quoteSheetName($sheet['title']).'!1:1',
                $metadata,
            );
            $headersBySheet = $ranges === [] ? [] : $this->googleSheets->batchGetRaw((string) $row->spreadsheet_id, $ranges);

            $tabs = [];
            foreach ($metadata as $sheet) {
                $title = (string) $sheet['title'];
                $headerRow = $headersBySheet[$title][0] ?? [];
                $tabs[] = [
                    'title' => $title,
                    'headers' => array_map(fn (mixed $value): string => trim((string) $value), $headerRow),
                    'row_count' => (int) ($sheet['row_count'] ?? 0),
                ];
            }

            $titles = array_column($tabs, 'title');
            $found = array_values(array_intersect(self::REQUIRED_TABS, $titles));
            $missing = array_values(array_diff(self::REQUIRED_TABS, $titles));

            $payload = [
                'project_id' => $project->id,
                'spreadsheet_id' => $row->spreadsheet_id,
                'checked_at' => $checkedAt->toJSON(),
                'status' => 'ok',
                'tab_count' => count($tabs),
                'required_found' => $found,
                'required_missing' => $missing,
                'tabs' => $tabs,
            ];
            Storage::disk('local')->put(
                'sheet-inspect/'.$checkedAt->format('Y-m-d')."/{$project->id}.json",
                json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            );

            $row->forceFill([
                'last_checked_at' => $checkedAt,
                'last_status' => 'ok',
                'last_error' => null,
            ])->saveQuietly();

            return array_merge($base, [
                'status' => 'ok',
                'tab_count' => count($tabs),
                'required_found' => $found,
                'required_missing' => $missing,
            ]);
        } catch (Throwable $exception) {
            $error = $this->shortError($exception);
            $row->forceFill([
                'last_checked_at' => $checkedAt,
                'last_status' => 'gagal',
                'last_error' => $error,
            ])->saveQuietly();

            return array_merge($base, [
                'status' => 'gagal',
                'error' => $error,
                'share_hint' => $this->isAccessDenied($exception) ? $this->shareHint() : null,
            ]);
        }
    }

    public function serviceAccountEmail(): ?string
    {
        $path = (string) config('services.google_sheets.credentials_path', '');
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        $email = is_array($decoded) ? ($decoded['client_email'] ?? null) : null;

        return is_string($email) && str_contains($email, '@') ? $email : null;
    }

    public function shareHint(): string
    {
        $email = $this->serviceAccountEmail() ?? 'email service account';

        return 'Bagikan file ke '.$email.' sebagai Viewer';
    }

    private function isAccessDenied(Throwable $exception): bool
    {
        $message = Str::lower($exception->getMessage());

        return str_contains($message, '403')
            || str_contains($message, 'permission_denied')
            || str_contains($message, 'does not have permission')
            || str_contains($message, 'permission denied');
    }

    private function shortError(Throwable $exception): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', $exception->getMessage()));

        return Str::limit($message === '' ? $exception::class : $message, 240, '');
    }
}
