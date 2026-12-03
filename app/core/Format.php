<?php
namespace App\Core;

// How dates and times are shown to people: DD/MM/YYYY, and times in South African time (SAST).
// The database stores UTC and ISO dates; only the display changes. Form fields keep ISO values because
// the browser's date picker needs them, and shows them in the person's own format.
class Format {
    // "2028-03-25" (or a datetime) becomes "25/03/2028". Empty or unreadable input is returned as it is.
    public static function date(?string $value): string {
        if ($value === null || $value === '') {
            return '';
        }
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : $value;
    }

    // A UTC timestamp ("2028-03-25 08:30:00") becomes "25/03/2028 10:30" in the firm's time zone.
    public static function dateTime(?string $utc): string {
        if ($utc === null || $utc === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(Tenant::timezone()))->format('d/m/Y H:i');
        } catch (\Exception) {
            return $utc;
        }
    }
}
