<?php

namespace App\Services\AmdRent;

class CustomerDeposit
{
    /** New quotes charge a separate booking service; accepted snapshots retain their own rate. */
    public const BPS = 1000;

    public static function currentBps(): int
    {
        return config('amd_rent.payment_mode') === 'stripe' ? self::BPS : 0;
    }

    public static function label(?int $bps = null): string
    {
        return Commission::label($bps ?? self::currentBps());
    }
}
