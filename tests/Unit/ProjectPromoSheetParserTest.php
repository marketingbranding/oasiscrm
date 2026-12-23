<?php

namespace Tests\Unit;

use App\Services\ProjectPromoSheetParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProjectPromoSheetParserTest extends TestCase
{
    private ProjectPromoSheetParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new ProjectPromoSheetParser;
    }

    public function test_auto_prefixed_id_promo_header_is_recognized(): void
    {
        $rows = [
            ["[AUTO]\nID Promo", 'Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'],
            ['260811-(--01', 'DP 1 Juta', '', '', 'Catatan'],
        ];

        $this->assertSame(0, $this->parser->headerRowIndex($rows));
        $entry = $this->parser->parse($rows, 0)['entries'][0];
        $this->assertSame('260811-(--01', $entry['code']);
        $this->assertSame('DP 1 Juta', $entry['name']);
        $this->assertNull($entry['start_date']);
        $this->assertNull($entry['end_date']);
        $this->assertSame('Catatan', $entry['description']);
    }

    public function test_header_row_is_found_below_a_notice_row(): void
    {
        $rows = [
            ['Daftar promo proyek'],
            ['', '', ''],
            ['[AUTO] ID Promo', 'Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'],
            ['A-1', 'Promo A'],
        ];

        $this->assertSame(2, $this->parser->headerRowIndex($rows));
    }

    #[DataProvider('serialDates')]
    public function test_google_serial_dates_use_day_and_month_without_swapping(int $serial, string $expected): void
    {
        $result = $this->parser->date($serial);

        $this->assertSame($expected, $result['date']);
        $this->assertFalse($result['invalid']);
    }

    /** @return array<string, array{int,string}> */
    public static function serialDates(): array
    {
        return [
            '11 Agustus 2026' => [46245, '2026-08-11'],
            '1 Januari 2025' => [45658, '2025-01-01'],
            '31 Desember 2025' => [46022, '2025-12-31'],
        ];
    }

    #[DataProvider('textDates')]
    public function test_indonesian_text_dates_are_parsed(string $text, ?string $expected): void
    {
        $this->assertSame($expected, $this->parser->date($text)['date']);
    }

    /** @return array<string, array{string,?string}> */
    public static function textDates(): array
    {
        return [
            'lengkap' => ['11 Agustus 2026', '2026-08-11'],
            'singkat' => ['11 Agt 2026', '2026-08-11'],
            'iso' => ['2026-08-11', '2026-08-11'],
            'huruf kecil' => ['3 maret 2026', '2026-03-03'],
            'tidak valid' => ['31 Februari 2026', null],
            'bukan tanggal' => ['segera', null],
        ];
    }

    public function test_ambiguous_slash_date_is_not_guessed_and_counts_a_warning(): void
    {
        $result = $this->parser->date('01/11/2025');

        $this->assertNull($result['date']);
        $this->assertTrue($result['invalid']);

        $parsed = $this->parser->parse([
            ['Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai'],
            ['Promo Ambigu', '01/11/2025', '31/12/2025'],
        ], 0);

        $this->assertSame('Promo Ambigu', $parsed['entries'][0]['name']);
        $this->assertNull($parsed['entries'][0]['start_date']);
        $this->assertNull($parsed['entries'][0]['end_date']);
        $this->assertCount(2, $parsed['warnings']);
    }

    public function test_blank_rows_and_no_promo_are_skipped_silently(): void
    {
        $parsed = $this->parser->parse([
            ['[AUTO] ID Promo', 'Nama Promo', 'Tanggal Mulai'],
            ['', '', ''],
            ['A-1', 'No Promo', ''],
            ['A-4', 'Promo Simpan', ''],
        ], 0);

        $this->assertSame(['Promo Simpan'], array_column($parsed['entries'], 'name'));
        $this->assertSame([], $parsed['warnings']);
        $this->assertSame(0, $parsed['name_errors']);
    }

    public function test_error_in_name_column_skips_row_and_counts_name_error(): void
    {
        $parsed = $this->parser->parse([
            ['Nama Promo', 'Tanggal Mulai'],
            ['#REF!', ''],
            ['Promo Simpan', ''],
        ], 0);

        $this->assertSame(['Promo Simpan'], array_column($parsed['entries'], 'name'));
        $this->assertSame(1, $parsed['name_errors']);
        $this->assertCount(1, $parsed['warnings']);
        $this->assertStringContainsString('Nama Promo berisi nilai error (#REF!)', $parsed['warnings'][0]);
    }

    public function test_error_in_id_date_or_description_keeps_promo_and_blanks_the_cell(): void
    {
        $parsed = $this->parser->parse([
            ['[AUTO] ID Promo', 'Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'],
            ['#N/A', 'Promo Dengan Error', '#VALUE!', '#REF!', '#DIV/0!'],
        ], 0);

        $this->assertCount(1, $parsed['entries']);
        $entry = $parsed['entries'][0];
        $this->assertSame('Promo Dengan Error', $entry['name']);
        $this->assertNull($entry['code']);
        $this->assertNull($entry['start_date']);
        $this->assertNull($entry['end_date']);
        $this->assertNull($entry['description']);
        $this->assertCount(4, $parsed['warnings']);
        $this->assertSame(0, $parsed['name_errors']);
    }

    public function test_error_in_unknown_column_is_ignored(): void
    {
        $parsed = $this->parser->parse([
            ['Nama Promo', 'Kolom Lain'],
            ['Promo Aman', '#N/A'],
        ], 0);

        $this->assertSame(['Promo Aman'], array_column($parsed['entries'], 'name'));
        $this->assertSame([], $parsed['warnings']);
    }

    public function test_too_long_name_is_skipped_and_too_long_code_is_blanked(): void
    {
        $long = str_repeat('A', 256);
        $parsed = $this->parser->parse([
            ['[AUTO] ID Promo', 'Nama Promo'],
            [$long, $long],
            [str_repeat('B', 256), 'Promo Kode Panjang'],
        ], 0);

        $this->assertSame(['Promo Kode Panjang'], array_column($parsed['entries'], 'name'));
        $this->assertNull($parsed['entries'][0]['code']);
        $this->assertCount(2, $parsed['warnings']);
        $this->assertStringContainsString('nama promo lebih dari 255 karakter', $parsed['warnings'][0]);
        $this->assertStringContainsString('ID Promo lebih dari 255 karakter', $parsed['warnings'][1]);
    }

    public function test_duplicate_names_merge_earliest_start_latest_end_and_winning_row_description(): void
    {
        $parsed = $this->parser->parse([
            ['Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'],
            ['Promo Kembar', '11 Agustus 2026', '31 Desember 2026', 'Keterangan lama'],
            ['promo kembar ', '1 Juli 2026', '31 Januari 2027', 'Keterangan baru'],
        ], 0);

        $this->assertCount(1, $parsed['entries']);
        $entry = $parsed['entries'][0];
        $this->assertSame('Promo Kembar', $entry['name']);
        $this->assertSame('2026-07-01', $entry['start_date']);
        $this->assertSame('2027-01-31', $entry['end_date']);
        $this->assertSame('Keterangan baru', $entry['description']);
        $this->assertSame(3, $entry['row_number']);
        $this->assertSame([], $parsed['warnings'], 'Penggabungan nama kembar bukan peringatan halaman.');
        $this->assertCount(1, $parsed['merges']);
    }

    public function test_duplicate_with_empty_date_wins_as_unbounded(): void
    {
        $parsed = $this->parser->parse([
            ['Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'],
            ['Promo Kosong', '11 Agustus 2026', '31 Desember 2026', 'Keterangan berbatas'],
            ['Promo Kosong', '', '', 'Keterangan tanpa batas'],
        ], 0);

        $entry = $parsed['entries'][0];
        $this->assertNull($entry['start_date']);
        $this->assertNull($entry['end_date']);
        $this->assertSame('Keterangan tanpa batas', $entry['description']);
        $this->assertSame(3, $entry['row_number']);
    }
}
