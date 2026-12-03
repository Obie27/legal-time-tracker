<?php
namespace App\Core;

// Timestamps are stored UTC as "Y-m-d H:i:s". The API speaks ISO 8601 (UTC, with Z). The firm's own time zone (Johannesburg
// unless the firm chose another) is only used to decide which day or month a moment belongs to.
class Time {

    // Any ISO-ish date/time to a UTC database stamp. Anything unreadable is a 400.
    public static function toUtc(?string $iso, string $label): string {
        try {
            if ($iso === null || $iso === '') {
                throw new \Exception('empty');
            }
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            throw ApiException::bad("$label is not a valid date/time");
        }
    }

    // A database stamp to the ISO form the front end reads.
    public static function iso(?string $utc): ?string {
        if ($utc === null) {
            return null;
        }
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s') . '.000Z';
    }

    // The firm's calendar day of a UTC stamp (or ISO time), "Y-m-d".
    public static function sastDate(string $utc): string {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(Tenant::timezone()))->format('Y-m-d');
    }

    // "2026-01" to the UTC stamps bounding that month in the firm's time zone, and the first day of the next month.
    public static function monthRange(?string $month): array {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string) $month, $m)) {
            throw ApiException::bad('month must be YYYY-MM');
        }
        $tz = new \DateTimeZone(Tenant::timezone());
        $from = new \DateTimeImmutable("{$m[1]}-{$m[2]}-01 00:00:00", $tz);
        $to = $from->modify('+1 month');
        $utc = new \DateTimeZone('UTC');
        return [
            'from' => $from->setTimezone($utc)->format('Y-m-d H:i:s'),
            'to' => $to->setTimezone($utc)->format('Y-m-d H:i:s'),
            'next_month_first_day' => $to->format('Y-m-d'),
        ];
    }
}
