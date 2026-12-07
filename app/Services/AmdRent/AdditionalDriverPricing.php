<?php

namespace App\Services\AmdRent;

class AdditionalDriverPricing
{
    public const CURRENT = 'five_per_30_v1';

    /** The cap limits billed days, while the authorised driver may use the car throughout the rental. */
    public static function billableDays(int $days): int
    {
        $days = max(0, $days);

        return intdiv($days, 30) * 5 + min($days % 30, 5);
    }

    /** Missing policy markers identify previously agreed daily pricing. */
    public static function total(int $dailyCents, int $days, ?string $policy = null): int
    {
        $billedDays = $policy === self::CURRENT ? self::billableDays($days) : max(0, $days);

        return max(0, $dailyCents) * $billedDays;
    }
}
