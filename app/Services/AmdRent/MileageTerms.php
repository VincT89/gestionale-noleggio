<?php

namespace App\Services\AmdRent;

use Illuminate\Validation\ValidationException;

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

    /** A list with free daily mileage already included must never charge for that same benefit. */
    public static function offer(array $quote, ?array $rule): array
    {
        if ($quote['km_per_day'] !== 100 || !in_array($rule['unit'] ?? null, ['day', 'rental'], true)
            || !is_int($rule['amount_cents'] ?? null) || $rule['amount_cents'] <= 0
            || $rule['amount_cents'] > BookingOptions::MAX_MONEY_CENTS) return $quote;

        $amount = $rule['amount_cents'] * ($rule['unit'] === 'day' ? $quote['days'] : 1);
        if ($quote['total_cents'] + $amount <= BookingOptions::MAX_MONEY_CENTS) {
            $quote['free_mileage_offer'] = ['unit' => $rule['unit'], 'amount_cents' => $rule['amount_cents'], 'total_cents' => $amount];
        }

        return $quote;
    }

    /** Only the formula travels from the browser. The locked price list supplies the full supplement. */
    public static function select(array $quote, ?string $formula): array
    {
        $offer = $quote['free_mileage_offer'] ?? null;
        if (!$offer && $formula === null) return $quote;
        if (!$offer || !in_array($formula, ['standard', 'libera'], true)) {
            throw ValidationException::withMessages(['mileage_formula' => 'Controlla la formula chilometrica disponibile per questa auto.']);
        }
        unset($quote['free_mileage_offer']);
        $quote['mileage_selection'] = ['formula' => $formula] + ($formula === 'libera' ? $offer : ['total_cents' => 0]);
        $quote['km_per_day'] = $formula === 'libera' ? null : 100;
        $quote['total_cents'] += $quote['mileage_selection']['total_cents'];

        return $quote;
    }

    public static function supplementLabel(array $selection): string
    {
        $price = number_format($selection['amount_cents'] / 100, 2, ',', '.').' €';

        return $price.($selection['unit'] === 'day' ? ' al giorno' : ' per noleggio');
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
        unset($quote['free_mileage_offer']);
        if (isset($agreed['mileage_selection'])) {
            $quote['mileage_selection'] = $agreed['mileage_selection'];
            $quote['total_cents'] += $agreed['mileage_selection']['total_cents'];
        }
        foreach (['mileage_policy', 'monthly_km_limit', 'km_per_day', 'extra_km_cents'] as $field) {
            if (array_key_exists($field, $agreed)) $quote[$field] = $agreed[$field];
            elseif (in_array($field, ['mileage_policy', 'monthly_km_limit'], true)) unset($quote[$field]);
        }

        return $quote;
    }
}
