<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class IndonesianDateFormatter
{
    /** @var array<int, string> */
    private const SHORT_MONTHS = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public static function shortDate(CarbonInterface $date): string
    {
        return $date->format('d').' '.self::SHORT_MONTHS[(int) $date->format('n')].' '.$date->format('Y');
    }
}
