<?php

namespace App\Enums;

enum SalesAttendanceStatus: string
{
    case OnTime = 'tepat_waktu';
    case Late = 'terlambat';
    case EarlyLeave = 'pulang_cepat';

    public function label(): string
    {
        return match ($this) {
            self::OnTime => 'Tepat waktu',
            self::Late => 'Terlambat',
            self::EarlyLeave => 'Pulang cepat',
        };
    }
}
