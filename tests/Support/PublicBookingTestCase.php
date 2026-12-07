<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

abstract class PublicBookingTestCase extends PublicCarsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('rentals', function (Blueprint $t) {
            foreach (['number_id', 'assignment_id', 'customer_id', 'pickup_location_id', 'return_location_id'] as $field) $t->unsignedBigInteger($field)->nullable();
            $t->decimal('amount', 12, 2)->nullable(); $t->decimal('final_amount_override', 12, 2)->nullable();
            $t->text('notes')->nullable();
            $t->unique(['organization_id', 'number_id']);
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->string('name');
            foreach (['first_name', 'last_name', 'email', 'phone'] as $field) $t->string($field)->nullable();
            $t->date('birthdate')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('renter_contract_number_ledger', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('rental_id');
            $t->unsignedBigInteger('number_id'); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
            $t->unique(['organization_id', 'number_id']); $t->unique(['organization_id', 'rental_id']);
        });
        Schema::create('rental_contract_snapshots', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('rental_id')->unique(); $t->json('pricing_snapshot');
            $t->unsignedBigInteger('created_by_user_id')->nullable(); $t->timestamps();
        });
        Schema::create('rental_coverages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('rental_id')->unique();
            foreach (['rca', 'kasko', 'furto_incendio', 'cristalli', 'assistenza'] as $f) { $t->boolean($f)->default(false); $t->decimal('franchise_'.$f, 12, 2)->nullable(); }
            $t->timestamps();
        });
        (require database_path('migrations/2026_09_08_160000_create_public_bookings_table.php'))->up();
        (require database_path('migrations/2026_09_24_100000_create_amd_rent_operations.php'))->up();
        (require database_path('migrations/2026_10_07_120100_add_total_commission_to_amd_rent_settings.php'))->up();
        (require database_path('migrations/2026_11_05_120000_set_default_amd_rent_commission_to_fifteen_percent.php'))->up();
        (require database_path('migrations/2026_09_25_100000_create_public_customer_accounts.php'))->up();
        (require database_path('migrations/2026_11_17_120000_create_amd_rent_options_table.php'))->up();
        (require database_path('migrations/2026_11_26_120000_add_public_checkout_settings.php'))->up();
        config(['amd_rent.payment_mode' => 'stripe', 'amd_rent.stripe_secret' => 'sk_test_fixture',
            'amd_rent.stripe_webhook_secret' => 'whsec_fixture', 'amd_rent.stripe_live' => false]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://api.stripe.com/v1/checkout/sessions' => function ($request) {
            $booking = \App\Models\PublicBooking::where('reference', $request['client_reference_id'])->firstOrFail();
            return \Illuminate\Support\Facades\Http::response([
                'id' => 'cs_test_'.$booking->id, 'object' => 'checkout.session', 'client_reference_id' => $booking->reference,
                'metadata' => ['booking_reference' => $booking->reference], 'livemode' => false, 'mode' => 'payment',
                'currency' => 'eur', 'amount_total' => $booking->online_due_cents, 'payment_status' => 'unpaid',
                'status' => 'open', 'payment_intent' => 'pi_test_'.$booking->id,
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_'.$booking->id,
            ]);
        }]);
        foreach ([2 => 'rentals.viewAny', 3 => 'rentals.view', 4 => 'rentals.create'] as $id => $name) {
            DB::table('permissions')->insert(['id' => $id, 'name' => $name]);
            DB::table('role_has_permissions')->insert(['role_id' => 2, 'permission_id' => $id]);
        }
    }

    /** Opt in per default fixture session so specialised suites can still test provider read failures. */
    protected function fakeOpenStripeCheckoutRead(\App\Models\PublicBooking $booking): void
    {
        $this->assertSame('cs_test_'.$booking->id, $booking->stripe_session_id);
        \Illuminate\Support\Facades\Http::fake(['https://api.stripe.com/v1/checkout/sessions/'.$booking->stripe_session_id
            => \Illuminate\Support\Facades\Http::response([
                'id' => $booking->stripe_session_id, 'object' => 'checkout.session',
                'client_reference_id' => $booking->reference, 'metadata' => ['booking_reference' => $booking->reference],
                'livemode' => false, 'mode' => 'payment', 'currency' => 'eur', 'amount_total' => $booking->online_due_cents,
                'payment_status' => 'unpaid', 'status' => 'open', 'payment_intent' => 'pi_test_'.$booking->id,
                'url' => $booking->checkout_url,
            ])]);
    }
}
