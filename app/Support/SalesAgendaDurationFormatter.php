<?php

namespace App\Support;

final class SalesAgendaDurationFormatter
{
    public static function format(?int $minutes): string
    {
        $minutes = max(0, (int) $minutes);
        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($hours === 0) {
            return $remainingMinutes.' menit';
        }

        return $hours.' jam'.($remainingMinutes > 0 ? ' '.$remainingMinutes.' menit' : '');
    }
}
