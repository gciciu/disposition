<?php

namespace App\Util;

/**
 * Customer-facing arrival window used in Lieferankündigung emails.
 * < 12:00 → 7 und 12; 12:00–15:59 → 11 und 16; ≥ 16:00 → 17 und 20.
 */
final class AnnouncementTimeWindow
{
    public static function fromArrivalTime(?string $arrivalTime): string
    {
        $minutes = self::minutesFromMidnight($arrivalTime);
        if (null === $minutes || $minutes < 12 * 60) {
            return '7 und 12';
        }
        if ($minutes < 16 * 60) {
            return '11 und 16';
        }

        return '17 und 20';
    }

    private static function minutesFromMidnight(?string $arrivalTime): ?int
    {
        if (null === $arrivalTime || '' === trim($arrivalTime)) {
            return null;
        }

        if (1 !== preg_match('/^(\d{1,2}):(\d{2})$/', trim($arrivalTime), $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return ($hours * 60) + $minutes;
    }
}
