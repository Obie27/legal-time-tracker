<?php
namespace App\Core;

// "Today" and "now" for business rules, in one place so tests can pin them. The timer, the billing run and
// every stored timestamp read the time here and nowhere else.
class Clock {
    // Tests set this to a moment; everything below then behaves as if it were that moment.
    public static ?\DateTimeImmutable $now = null;

    // Today's date in the firm's time zone (midnight).
    public static function today(): \DateTimeImmutable {
        $moment = self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        return $moment->setTimezone(new \DateTimeZone(Tenant::timezone()))->setTime(0, 0);
    }

    // The current instant (UTC).
    public static function instant(): \DateTimeImmutable {
        return self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    // A UTC timestamp to store ("Y-m-d H:i:s").
    public static function utcStamp(): string {
        return self::instant()->format('Y-m-d H:i:s');
    }
}
