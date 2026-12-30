<?php

namespace App\Util;

/**
 * Customer-facing day phrase for Lieferankündigung emails.
 * Day before delivery → "morgen"; any other day → German date with "am".
 */
final class AnnouncementDeliveryWhen
{
    private const WEEKDAYS = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    private const MONTHS = [
        1 => 'Januar',
        2 => 'Februar',
        3 => 'März',
        4 => 'April',
        5 => 'Mai',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'August',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Dezember',
    ];

    public static function phrase(
        ?\DateTimeImmutable $scheduledDate,
        ?\DateTimeImmutable $now = null,
    ): string {
        if (!$scheduledDate instanceof \DateTimeImmutable) {
            return 'morgen';
        }

        $deliveryKey = $scheduledDate->format('Y-m-d');
        $today = ($now ?? new \DateTimeImmutable('now', BusinessTime::timezone()))
            ->setTimezone(BusinessTime::timezone())
            ->setTime(0, 0);
        $tomorrowKey = $today->modify('+1 day')->format('Y-m-d');

        if ($deliveryKey === $tomorrowKey) {
            return 'morgen';
        }

        return 'am '.self::formatGermanDate($deliveryKey);
    }

    /**
     * "Dienstag, dem 5. Januar 2027" — dative after "am", day as ordinal with period.
     */
    public static function formatGermanDate(string $ymd): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, BusinessTime::timezone());
        if (!$date instanceof \DateTimeImmutable) {
            return $ymd;
        }

        $weekday = self::WEEKDAYS[(int) $date->format('N')];
        $day = (int) $date->format('j');
        $month = self::MONTHS[(int) $date->format('n')];
        $year = $date->format('Y');

        return sprintf('%s, dem %d. %s %s', $weekday, $day, $month, $year);
    }
}
