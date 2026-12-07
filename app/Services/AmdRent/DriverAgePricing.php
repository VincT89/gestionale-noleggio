<?php

namespace App\Services\AmdRent;

use App\Models\VehiclePricelist;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class DriverAgePricing
{
    public const CURRENT = 'age_21_24_v1';
    public const LEGACY = 'legacy';
    public const BANDS = ['age_21' => '21 anni', 'age_22_23' => 'Da 22 a 23 anni', 'age_24_plus' => '24 anni o più'];
    public const LEGACY_BANDS = ['18_21' => 'Da 18 a 21 anni compresi', 'over_21' => 'Oltre 21 anni'];

    public static function ageAtPickup(string $birthdate, string $pickupAt): int
    {
        /** Count completed birthdays on the local pickup date, without using today's age or fractional years. */
        $birth = CarbonImmutable::createFromFormat('!Y-m-d', $birthdate, config('app.timezone'));
        $pickup = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $pickupAt, config('app.timezone'))->startOfDay();
        return $birth > $pickup ? -1 : $birth->diff($pickup)->y;
    }

    public static function bandForAge(int $age, bool $legacy = false): ?string
    {
        if ($legacy) return $age < 18 ? null : ($age <= 21 ? '18_21' : 'over_21');

        return $age < 21 ? null : ($age === 21 ? 'age_21' : ($age < 24 ? 'age_22_23' : 'age_24_plus'));
    }

    public static function minAgeForPricelist(VehiclePricelist $pricelist): ?int
    {
        return $pricelist->vehicle?->product?->minimumPublicDriverAge();
    }

    public static function requiresTariffReview(VehiclePricelist $pricelist): bool
    {
        $settings = $pricelist->driver_age_supplements ?? [];
        if (($settings['_public_age_policy'] ?? null) === self::CURRENT) return false;

        /** A new age bracket must not silently inherit or waive a previously configured supplement. */
        return array_intersect_key($settings, self::LEGACY_BANDS) !== [];
    }

    public static function eligibility(VehiclePricelist $pricelist, ?string $band = null): array
    {
        $minimum = self::minAgeForPricelist($pricelist);
        $reason = $minimum === null ? 'category_missing' : null;
        if ($reason === null && self::requiresTariffReview($pricelist)) $reason = 'age_pricing_review';
        if ($reason === null && $band !== null) {
            $lowerAge = ['age_21' => 21, 'age_22_23' => 22, 'age_24_plus' => 24][$band] ?? null;
            if ($lowerAge === null || $lowerAge < $minimum) $reason = 'age_not_allowed';
        }

        return ['eligible' => $reason === null, 'reason' => $reason, 'minimum_age' => $minimum];
    }

    public function apply(array $car, VehiclePricelist $pricelist, ?string $band): array
    {
        $legacy = ($car['driver_age_policy'] ?? self::CURRENT) === self::LEGACY;
        $labels = $legacy ? self::LEGACY_BANDS : self::BANDS;
        if (!$legacy) {
            $eligibility = self::eligibility($pricelist, $band);
            if (!$eligibility['eligible']) {
                $message = $eligibility['reason'] === 'age_not_allowed'
                    ? 'Per questa auto il conducente deve avere almeno '.$eligibility['minimum_age'].' anni alla data del ritiro.'
                    : 'Questa auto richiede una verifica delle condizioni prima di poter essere prenotata.';
                throw ValidationException::withMessages(['driver_age_band' => $message]);
            }
            $car['driver_age_policy'] = self::CURRENT;
            $car['minimum_driver_age'] = $eligibility['minimum_age'];
            $car['rental_category'] = $pricelist->vehicle->product->public_rental_category;
        }
        $settings = $pricelist->driver_age_supplements ?? [];
        $car['driver_age_required'] = !$band && (!$legacy || $settings !== []);
        if (!$band) return $car;
        if (!isset($labels[$band])) throw ValidationException::withMessages(['driver_age_band' => 'Scegli la fascia di età del conducente alla data del ritiro.']);
        $rule = $settings[$band] ?? null;
        $unit = $rule['unit'] ?? 'rental';
        $amount = (int) ($rule['amount_cents'] ?? 0);
        if ($amount < 0 || !in_array($unit, ['day', 'rental'], true)) {
            throw ValidationException::withMessages(['booking' => 'Il supplemento per età richiede una verifica del listino.']);
        }
        $total = $amount * ($unit === 'day' ? $car['days'] : 1);
        if ($car['total_cents'] + $total > BookingOptions::MAX_MONEY_CENTS) {
            throw ValidationException::withMessages(['booking' => 'Il totale supera l’importo massimo gestibile.']);
        }
        /** Keep the vehicle rate separate so AMD Plus never multiplies the age supplement. */
        $car['vehicle_rental_total_cents'] = $car['total_cents'];
        $car['driver_age'] = ['band' => $band, 'label' => $labels[$band], 'unit' => $unit, 'unit_cents' => $amount, 'total_cents' => $total];
        $car['total_cents'] += $total;
        return $car;
    }

    public static function retainAgreed(array $car, array $agreed): array
    {
        if (!isset($agreed['driver_age'])) return $car;
        /** A delivery proposal keeps the age supplement accepted with the original request. */
        $difference = $agreed['driver_age']['total_cents'] - ($car['driver_age']['total_cents'] ?? 0);
        $car['total_cents'] += $difference;
        if (isset($car['rental_total_cents'])) $car['rental_total_cents'] += $difference;
        $car['driver_age'] = $agreed['driver_age'];
        $car['driver_age_policy'] = $agreed['driver_age_policy'] ?? self::LEGACY;
        foreach (['minimum_driver_age', 'rental_category'] as $field) {
            if (array_key_exists($field, $agreed)) $car[$field] = $agreed[$field];
            else unset($car[$field]);
        }
        $car['driver_age_required'] = false;
        return $car;
    }
}
