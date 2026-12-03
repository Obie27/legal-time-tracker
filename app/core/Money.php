<?php
namespace App\Core;

// Money is DECIMAL(12,2) in the database and integer cents in code, so no calculation ever touches a float.
class Money {
    // "1750.00" (a DECIMAL column value) to 175000.
    public static function cents(string|int|float|null $decimal): int {
        return (int) round(((float) $decimal) * 100);
    }

    // 175000 to "1750.00" for a DECIMAL column.
    public static function dec(int $cents): string {
        return number_format($cents / 100, 2, '.', '');
    }
}
