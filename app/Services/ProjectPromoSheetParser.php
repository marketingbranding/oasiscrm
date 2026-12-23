<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Membaca tabel tab "Promo" pada file spreadsheet proyek menjadi baris promo.
 * Nilai sel dibaca mentah (UNFORMATTED_VALUE) supaya tanggal serial tidak
 * tertukar hari/bulan.
 */
class ProjectPromoSheetParser
{
    /** Epoch serial tanggal Google Sheets. */
    private const SERIAL_EPOCH = '1899-12-30';

    /** Kapasitas kolom `project_promos.name` dan `project_promos.code`. */
    public const MAX_TEXT_LENGTH = 255;

    private const COLUMNS = [
        'nama promo' => 'Nama Promo',
        'id promo' => 'ID Promo',
        'tanggal mulai' => 'Tanggal Mulai',
        'tanggal selesai' => 'Tanggal Selesai',
        'keterangan' => 'Keterangan',
    ];

    private const MONTHS = [
        'januari' => 1, 'jan' => 1,
        'februari' => 2, 'feb' => 2, 'pebruari' => 2,
        'maret' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5,
        'juni' => 6, 'jun' => 6,
        'juli' => 7, 'jul' => 7,
        'agustus' => 8, 'agu' => 8, 'agt' => 8, 'ags' => 8, 'aug' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'okt' => 10, 'oct' => 10,
        'november' => 11, 'nov' => 11,
        'desember' => 12, 'des' => 12, 'dec' => 12,
    ];

    /**
     * Cari indeks baris judul kolom (0-based) yang memuat "Nama Promo".
     *
     * @param  list<list<mixed>>  $rows
     */
    public function headerRowIndex(array $rows, int $limit = 10): ?int
    {
        foreach (array_slice($rows, 0, $limit, true) as $index => $cells) {
            if (array_key_exists('nama promo', $this->headerMap($cells))) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array{entries: list<array{row_number:int,code:?string,name:string,name_normalized:string,start_date:?string,end_date:?string,description:?string}>, warnings: list<string>, merges: list<string>, name_errors: int}
     */
    public function parse(array $rows, int $headerRowIndex): array
    {
        $map = $this->headerMap($rows[$headerRowIndex] ?? []);
        $entries = [];
        $warnings = [];
        $merges = [];
        $nameErrors = 0;

        foreach (array_slice($rows, $headerRowIndex + 1, null, true) as $index => $cells) {
            $rowNumber = (int) $index + 1;
            $nameCell = $this->cell($cells, $map, 'nama promo');

            if ($this->isErrorCell($nameCell)) {
                $nameErrors++;
                $warnings[] = "Baris {$rowNumber}: Nama Promo berisi nilai error (".trim((string) $nameCell).'), baris dilewati.';

                continue;
            }

            $entry = $this->parseRow($cells, $map, $rowNumber, $warnings);
            if ($entry === null) {
                continue;
            }

            $key = $entry['name_normalized'];
            if (isset($entries[$key])) {
                $entries[$key] = $this->merge($entries[$key], $entry);
                $merges[] = "Baris {$entry['row_number']}: nama promo \"{$entry['name']}\" kembar dengan baris sebelumnya; digabung, keterangan memakai baris {$entries[$key]['row_number']}.";

                continue;
            }
            $entries[$key] = $entry;
        }

        return ['entries' => array_values($entries), 'warnings' => $warnings, 'merges' => $merges, 'name_errors' => $nameErrors];
    }

    /** @param  list<mixed>  $cells */
    private function parseRow(array $cells, array $map, int $rowNumber, array &$warnings): ?array
    {
        $name = trim((string) $this->cell($cells, $map, 'nama promo'));
        if ($name === '' || Str::lower($name) === 'no promo') {
            return null;
        }
        if (mb_strlen($name) > self::MAX_TEXT_LENGTH) {
            $warnings[] = "Baris {$rowNumber}: nama promo lebih dari ".self::MAX_TEXT_LENGTH.' karakter, baris dilewati.';

            return null;
        }

        $code = trim((string) $this->guarded($cells, $map, 'id promo', $rowNumber, $warnings));
        if (mb_strlen($code) > self::MAX_TEXT_LENGTH) {
            $warnings[] = "Baris {$rowNumber}: ID Promo lebih dari ".self::MAX_TEXT_LENGTH.' karakter dan dikosongkan.';
            $code = '';
        }

        $start = $this->date($this->guarded($cells, $map, 'tanggal mulai', $rowNumber, $warnings));
        if ($start['invalid']) {
            $warnings[] = "Baris {$rowNumber}: tanggal mulai \"{$start['raw']}\" tidak dikenali dan dikosongkan.";
        }
        $end = $this->date($this->guarded($cells, $map, 'tanggal selesai', $rowNumber, $warnings));
        if ($end['invalid']) {
            $warnings[] = "Baris {$rowNumber}: tanggal selesai \"{$end['raw']}\" tidak dikenali dan dikosongkan.";
        }

        $description = trim((string) $this->guarded($cells, $map, 'keterangan', $rowNumber, $warnings));

        return [
            'row_number' => $rowNumber,
            'code' => $code === '' ? null : $code,
            'name' => $name,
            'name_normalized' => $this->normalizeName($name),
            'start_date' => $start['date'],
            'end_date' => $end['date'],
            'description' => $description === '' ? null : $description,
        ];
    }

    /**
     * @param  array<string,mixed>  $current
     * @param  array<string,mixed>  $incoming
     * @return array<string,mixed>
     */
    private function merge(array $current, array $incoming): array
    {
        $current['start_date'] = $this->earliestDate($current['start_date'], $incoming['start_date']);
        $winner = $this->laterEndRow($current, $incoming);
        $current['end_date'] = $this->latestDate($current['end_date'], $incoming['end_date']);

        if ($winner === $incoming) {
            $current['row_number'] = $incoming['row_number'];
            $current['description'] = $incoming['description'];
            $current['code'] = $incoming['code'];
        }

        return $current;
    }

    /** Baris dengan Tanggal Selesai paling akhir; tanggal kosong berarti tanpa batas. */
    private function laterEndRow(array $current, array $incoming): array
    {
        if ($current['end_date'] === null) {
            return $current;
        }
        if ($incoming['end_date'] === null) {
            return $incoming;
        }

        return $incoming['end_date'] > $current['end_date'] ? $incoming : $current;
    }

    public function normalizeName(string $name): string
    {
        return Str::of($name)->lower()->squish()->value();
    }

    /**
     * @param  list<mixed>  $cells
     * @return array<string,int>
     */
    private function headerMap(array $cells): array
    {
        $map = [];
        foreach (array_values($cells) as $index => $value) {
            $header = $this->normalizeHeader($value);
            if ($header !== '' && ! isset($map[$header])) {
                $map[$header] = $index;
            }
        }

        return $map;
    }

    private function normalizeHeader(mixed $value): string
    {
        $text = Str::lower(trim((string) $value));
        $text = (string) preg_replace('/\[auto\]/u', ' ', $text);
        $text = (string) preg_replace('/[^a-z0-9]+/u', ' ', $text);

        return trim($text);
    }

    /** @param  list<mixed>  $cells */
    private function cell(array $cells, array $map, string $header): mixed
    {
        $index = $map[$header] ?? null;

        return $index === null ? null : ($cells[$index] ?? null);
    }

    /**
     * Nilai kolom yang dikenal; nilai error dikosongkan dan dicatat sebagai
     * peringatan karena perlu diperbaiki di spreadsheet.
     *
     * @param  list<mixed>  $cells
     */
    private function guarded(array $cells, array $map, string $header, int $rowNumber, array &$warnings): mixed
    {
        $value = $this->cell($cells, $map, $header);
        if ($this->isErrorCell($value)) {
            $warnings[] = "Baris {$rowNumber}: ".self::COLUMNS[$header].' berisi nilai error ('.trim((string) $value).') dan dikosongkan.';

            return null;
        }

        return $value;
    }

    private function isErrorCell(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#(REF!|N\/A|DIV\/0!|VALUE!|NAME\?|NUM!|NULL!)$/i', trim($value)) === 1;
    }

    /**
     * @return array{date:?string,invalid:bool,raw:string}
     */
    public function date(mixed $value): array
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return ['date' => null, 'invalid' => false, 'raw' => ''];
        }

        if (is_int($value) || is_float($value) || preg_match('/^\d+(\.\d+)?$/', $raw) === 1) {
            $serial = (int) floor((float) $raw);
            if ($serial >= 20000 && $serial <= 80000) {
                return ['date' => CarbonImmutable::parse(self::SERIAL_EPOCH)->addDays($serial)->toDateString(), 'invalid' => false, 'raw' => $raw];
            }

            return ['date' => null, 'invalid' => true, 'raw' => $raw];
        }

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $match) === 1) {
            $date = $this->build((int) $match[1], (int) $match[2], (int) $match[3]);

            return ['date' => $date, 'invalid' => $date === null, 'raw' => $raw];
        }

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\.?\s+(\d{4})$/', $raw, $match) === 1) {
            $month = self::MONTHS[Str::lower($match[2])] ?? null;
            $date = $month === null ? null : $this->build((int) $match[3], $month, (int) $match[1]);

            return ['date' => $date, 'invalid' => $date === null, 'raw' => $raw];
        }

        return ['date' => null, 'invalid' => true, 'raw' => $raw];
    }

    private function build(int $year, int $month, int $day): ?string
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return null;
        }
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function latestDate(?string $current, ?string $candidate): ?string
    {
        if ($current === null || $candidate === null) {
            return null;
        }

        return $candidate > $current ? $candidate : $current;
    }

    private function earliestDate(?string $current, ?string $candidate): ?string
    {
        if ($current === null || $candidate === null) {
            return null;
        }

        return $candidate < $current ? $candidate : $current;
    }
}
