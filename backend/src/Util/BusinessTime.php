<?php

namespace App\Util;

/**
 * Calendar "today" for delivery operations (Germany).
 * Avoids UTC/server-default midnight mismatches that block night starts.
 */
final class BusinessTime
{
    public const TIMEZONE = 'Europe/Berlin';

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone(self::TIMEZONE);
    }

    /** Start of the current business day (00:00 Europe/Berlin). */
    public static function today(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', self::timezone()))->setTime(0, 0);
    }

    public static function todayKey(): string
    {
        return self::today()->format('Y-m-d');
    }
}
