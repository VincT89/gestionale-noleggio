<?php

namespace App\Services\AmdRent;

class BookingPaymentPolicy
{
    public const CURRENT = 'booking_service_v1';

    public static function isService(array $quote): bool
    {
        return ($quote['customer_payment_policy'] ?? null) === self::CURRENT;
    }

    public static function current(array $quote): array
    {
        return array_replace($quote, ['customer_payment_policy' => self::CURRENT,
            'customer_deposit_bps' => CustomerDeposit::BPS]);
    }

    /** Every selected service belongs to the fee base, independently of legacy deposit exclusions. */
    public static function serviceFeeCents(array $quote): int
    {
        if (!self::isService($quote)) return 0;

        return intdiv((int) $quote['total_cents'] * (int) ($quote['customer_deposit_bps'] ?? CustomerDeposit::BPS) + 5000, 10000);
    }

    public static function customerTotal(array $quote): int
    {
        return (int) $quote['total_cents'] + self::serviceFeeCents($quote);
    }

    public static function onlineDue(array $quote): int
    {
        return self::isService($quote) ? self::serviceFeeCents($quote) : DeliveryQuotes::onlineDue($quote);
    }

    /** The online service never reduces the rental company's receivable. */
    public static function pickupDue(array $quote, int $netOnline): ?int
    {
        return self::pickupSchedule($quote, (int) ($quote['days'] ?? 1), $netOnline)['due_cents'];
    }

    public static function pickupSchedule(array $quote, int $days, int $netOnline = 0): array
    {
        if (self::isService($quote) && $days >= 30) {
            /** A total quote does not specify the price of each 30-day instalment. */
            return ['mode' => 'periodic_30_days', 'due_cents' => null, 'period_days' => 30];
        }

        return ['mode' => 'single', 'due_cents' => self::isService($quote)
            ? (int) $quote['total_cents'] : max(0, (int) $quote['total_cents'] - $netOnline), 'period_days' => null];
    }
}
