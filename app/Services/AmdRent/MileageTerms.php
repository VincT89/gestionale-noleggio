<?php

namespace App\Services\AmdRent;

final class MileageTerms
{
    public const CURRENT = 'monthly_2600_v1';

    public static function current(array $quote): array
    {
        return array_replace($quote, ['mileage_policy' => self::CURRENT, 'monthly_km_limit' => 2600]);
    }

    public static function isCurrent(array $quote): bool
    {
        return ($quote['mileage_policy'] ?? null) === self::CURRENT;
    }

    /** The documents define a monthly cap, but not a month boundary or a proportional allowance. */
    public static function description(array $quote): string
    {
        return ($quote['km_per_day'] === null ? 'Formula libera: nessun limite giornaliero.' : 'Formula Standard: 100 km al giorno.')
            .' Massimo 2.600 km mensili.';
    }

    /** A delivery proposal retains the exact mileage terms and rate already quoted by the rental company. */
    public static function withAgreed(array $quote, array $agreed): array
    {
        foreach (['mileage_policy', 'monthly_km_limit', 'km_per_day', 'extra_km_cents'] as $field) {
            if (array_key_exists($field, $agreed)) $quote[$field] = $agreed[$field];
            elseif (in_array($field, ['mileage_policy', 'monthly_km_limit'], true)) unset($quote[$field]);
        }

        return $quote;
    }
}
