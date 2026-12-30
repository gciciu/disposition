<?php

namespace App\Tests\Util;

use App\Util\AnnouncementDeliveryWhen;
use App\Util\BusinessTime;
use PHPUnit\Framework\TestCase;

final class AnnouncementDeliveryWhenTest extends TestCase
{
    public function testUsesMorgenWhenDeliveryIsTomorrow(): void
    {
        $now = new \DateTimeImmutable('2026-12-30 18:00:00', BusinessTime::timezone());
        $delivery = new \DateTimeImmutable('2026-12-31');

        self::assertSame('morgen', AnnouncementDeliveryWhen::phrase($delivery, $now));
    }

    public function testUsesGermanDateWhenSentEarlierThanOneDay(): void
    {
        $now = new \DateTimeImmutable('2026-12-28 10:00:00', BusinessTime::timezone());
        $delivery = new \DateTimeImmutable('2026-12-31');

        self::assertSame(
            'am Donnerstag, dem 31. Dezember 2026',
            AnnouncementDeliveryWhen::phrase($delivery, $now),
        );
    }

    public function testUsesGermanDateWhenDeliveryIsToday(): void
    {
        $now = new \DateTimeImmutable('2026-12-31 08:00:00', BusinessTime::timezone());
        $delivery = new \DateTimeImmutable('2026-12-31');

        self::assertSame(
            'am Donnerstag, dem 31. Dezember 2026',
            AnnouncementDeliveryWhen::phrase($delivery, $now),
        );
    }

    public function testFallsBackToMorgenWhenDateIsMissing(): void
    {
        self::assertSame('morgen', AnnouncementDeliveryWhen::phrase(null));
    }
}
