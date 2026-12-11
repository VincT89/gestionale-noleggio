<?php

namespace App\Services\AmdRent;

final class DemoReadyDefaults
{
    public static function vehicles(): array
    {
        $models = [
            'standard' => [
                ['Fiat', 'Panda'], ['Fiat', '500'], ['Toyota', 'Yaris'], ['Renault', 'Clio'], ['Peugeot', '208'],
                ['Opel', 'Corsa'], ['Ford', 'Fiesta'], ['Volkswagen', 'Polo'], ['Citroën', 'C3'], ['Hyundai', 'i20'],
            ],
            'suv' => [
                ['Dacia', 'Duster'], ['Jeep', 'Renegade'], ['Peugeot', '2008'], ['Renault', 'Captur'], ['Volkswagen', 'T-Roc'],
                ['Nissan', 'Qashqai'], ['Toyota', 'C-HR'], ['Hyundai', 'Tucson'], ['Kia', 'Sportage'], ['Ford', 'Kuga'],
            ],
            'luxury' => [
                ['Mercedes-Benz', 'Classe E'], ['BMW', 'Serie 5'], ['Audi', 'A6'], ['Mercedes-Benz', 'Classe S'], ['BMW', 'Serie 7'],
                ['Audi', 'A8'], ['Volvo', 'S90'], ['Lexus', 'ES'], ['Jaguar', 'XF'], ['Maserati', 'Ghibli'],
            ],
        ];
        $labels = ['standard' => 'Standard', 'suv' => 'SUV', 'luxury' => 'Luxury'];
        $vehicles = [];
        foreach ($models as $category => $examples) {
            foreach ($examples as $index => [$make, $model]) {
                $vehicles[sprintf('%s-%02d', $category, $index + 1)] = [
                    'category' => $category, 'label' => $labels[$category], 'make' => $make, 'model' => $model,
                    'km_per_day' => $category === 'suv' ? null : 100,
                ];
            }
        }

        return $vehicles;
    }

    public static function categories(): array
    {
        return ['standard', 'suv', 'luxury'];
    }

    public static function ageSettings(): array
    {
        return [
            '_public_age_policy' => DriverAgePricing::CURRENT,
            'age_18_21' => ['amount_cents' => 1000, 'unit' => 'day'],
            'age_22_26' => ['amount_cents' => 0, 'unit' => 'rental'],
            'age_27_plus' => ['amount_cents' => 0, 'unit' => 'rental'],
        ];
    }

    public static function price(): array
    {
        return [
            'currency' => 'EUR', 'base_daily_cents' => 10000, 'weekend_pct' => 0,
            'extra_km_cents' => 30, 'deposit_cents' => 50000, 'second_driver_daily_cents' => 0,
            'rounding' => 'none', 'driver_age_supplements' => self::ageSettings(),
        ];
    }

    /** Stable array keys identify examples independently of names and prices edited by the Admin. */
    public static function options(): array
    {
        $global = ['vehicle_id' => null, 'vehicle_product_id' => null, 'published' => true, 'is_available' => true];
        $protection = $global + [
            'description' => 'Esempio dimostrativo di coperture e franchigie. Non è un’offerta assicurativa.',
            'exclusions' => 'Condizioni simulate per la presentazione. Nessuna copertura reale viene attivata.',
        ];
        $service = $global + [
            'kind' => 'service', 'depositable' => true, 'commissionable' => true, 'covers_second_driver' => false,
            'description' => 'Accessorio dimostrativo. Prezzo e disponibilità sono modificabili dall’Admin in ERA.',
            'exclusions' => 'Esempio per la presentazione: nessun servizio reale viene prenotato.',
        ];

        return [
            'standard' => $protection + ['kind' => 'standard', 'name' => 'Protezione standard',
                'coverage' => ['rca' => 150000, 'furto_incendio' => 300000, 'kasko' => null],
                'franchise_multipliers' => ['kasko' => 30000]],
            'plus' => $protection + ['kind' => 'plus', 'name' => 'AMD Plus',
                'coverage' => ['rca' => 50000, 'furto_incendio' => 150000, 'kasko' => null],
                'franchise_multipliers' => ['kasko' => 15000], 'protection_type' => 'reduction',
                'price_unit' => 'multiplier', 'price_cents' => null, 'price_multiplier_bps' => 18800,
                'depositable' => true, 'commissionable' => true],
            'snowchains' => $service + ['name' => 'Catene da neve — demo', 'price_cents' => 1000, 'price_unit' => 'rental'],
            'childseat' => $service + ['name' => 'Seggiolino — demo', 'price_cents' => 500, 'price_unit' => 'day'],
        ];
    }
}
