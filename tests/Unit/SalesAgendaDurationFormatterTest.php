<?php

namespace Tests\Unit;

use App\Support\SalesAgendaDurationFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesAgendaDurationFormatterTest extends TestCase
{
    #[DataProvider('durationProvider')]
    public function test_br219_formats_agenda_minutes_as_human_duration(int $minutes, string $expected): void
    {
        $this->assertSame($expected, SalesAgendaDurationFormatter::format($minutes));
    }

    public static function durationProvider(): array
    {
        return [
            'zero' => [0, '0 menit'],
            'thirty' => [30, '30 menit'],
            'one hour' => [60, '1 jam'],
            'one hour thirty' => [90, '1 jam 30 menit'],
        ];
    }
}
