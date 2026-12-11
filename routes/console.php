<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/** Run checkout reconciliation on the installation configured for Stripe. */
if (config('amd_rent.checkout_expiry_schedule_enabled')) {
    Schedule::command('amd-rent:expire-checkouts')->everyMinute()->withoutOverlapping();
}

if (config('amd_rent.outbound_mail_enabled') && config('amd_rent.outbound_mail_worker')) {
    Schedule::command('amd-rent:send-mail')->everyMinute()->withoutOverlapping();
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/** In a split deployment, ERA owns assignment updates for the shared database. */
if (config('era.assignments_schedule_enabled')) {
    Schedule::command('assignments:activate-scheduled')
        ->everyMinute()
        ->description('Attiva assegnazioni scheduled e aggiorna default_pickup_location_id quando diventano active.');

    Schedule::command('assignments:close-expired')
        ->everyMinute()
        ->description('Chiude assegnazioni active con end_at passato (status=ended).');
}
