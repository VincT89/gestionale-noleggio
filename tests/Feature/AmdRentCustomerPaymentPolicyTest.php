<?php

namespace Tests\Feature;

use App\Models\{AmdRentEnquiry, PublicBooking, Rental};
use App\Services\AmdRent\{AdditionalDriverPricing, BookingPaymentPolicy, BookingPayments, Commission, DeliveryQuotes};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Http, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PublicBookingTestCase;

class AmdRentCustomerPaymentPolicyTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['amd_rent.payment_mode' => 'stripe', 'amd_rent.stripe_secret' => 'sk_test_fixture', 'amd_rent.stripe_live' => false]);
        Schema::create('rental_charges', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('rental_id'); $table->string('kind'); $table->boolean('is_commissionable');
            $table->decimal('amount', 12, 2); $table->boolean('payment_recorded'); $table->dateTime('payment_recorded_at');
            $table->string('payment_method'); $table->string('payment_reference')->nullable(); $table->uuid('request_key')->nullable();
            $table->string('description')->nullable(); $table->unsignedBigInteger('created_by')->nullable(); $table->softDeletes(); $table->timestamps();
            $table->unique(['rental_id', 'request_key']);
        });
    }

    public function test_new_service_is_additional_and_includes_all_selected_services_but_not_the_deposit(): void
    {
        $quote = BookingPaymentPolicy::current(['total_cents' => 13000, 'days' => 3, 'deposit_cents' => 50000,
            'commission_bps' => 3000, 'selected_extras' => [['total_cents' => 3000, 'depositable' => false, 'commissionable' => false]]]);
        $this->assertSame(1300, DeliveryQuotes::onlineDue($quote));
        $this->assertSame(14300, BookingPaymentPolicy::customerTotal($quote));
        $this->assertSame(13000, BookingPaymentPolicy::pickupDue($quote, 1300));
        $this->assertSame(13000, BookingPaymentPolicy::pickupDue($quote, 0));
        $this->assertSame(1001, BookingPaymentPolicy::serviceFeeCents(BookingPaymentPolicy::current(['total_cents' => 10005])));
    }

    public function test_retry_of_an_older_checkout_preserves_the_original_payload_and_key(): void
    {
        $booking = $this->booking();
        $payload = ['mode' => 'payment', 'payment_method_types' => ['card'], 'client_reference_id' => $booking->reference,
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => $booking->online_due_cents,
                'product_data' => ['name' => 'Servizio di prenotazione']]]], 'success_url' => $booking->confirmationUrl()];
        $booking->update(['checkout_payload' => $payload]);

        app(BookingPayments::class)->checkout($booking);

        $this->assertSame($payload, $booking->fresh()->checkout_payload);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Stripe-Version', '2026-08-26.dahlia')
            && $request->hasHeader('Idempotency-Key', 'amd-rent-checkout-'.$booking->reference)
            && $request->data() === $payload);
    }

    public function test_new_quotes_keep_the_ten_percent_fee_when_checkout_is_temporarily_disabled(): void
    {
        config(['amd_rent.payment_mode' => 'pickup']);
        $quote = BookingPaymentPolicy::current(['total_cents' => 10000, 'customer_deposit_bps' => 0]);
        $this->assertSame(1000, $quote['customer_deposit_bps']);
        $this->assertSame(1000, BookingPaymentPolicy::onlineDue($quote));
        $this->assertSame(11000, BookingPaymentPolicy::customerTotal($quote));
    }

    public function test_legacy_deposits_and_older_commission_based_payments_keep_their_original_rules(): void
    {
        $legacy = ['total_cents' => 10000, 'customer_deposit_bps' => 1500, 'commission_bps' => 3000];
        $this->assertSame(1500, DeliveryQuotes::onlineDue($legacy));
        $this->assertSame(8500, BookingPaymentPolicy::pickupDue($legacy, 1500));
        $this->assertSame(10000, BookingPaymentPolicy::customerTotal($legacy));
        $this->assertSame(2000, DeliveryQuotes::onlineDue(['total_cents' => 10000, 'commission_bps' => 2000]));
    }

    public function test_monthly_rentals_expose_a_schedule_without_inventing_the_first_instalment(): void
    {
        $booking = $this->booking(days: 35);
        $this->assertNull($booking->pickup_due_cents);
        $this->assertSame(['mode' => 'periodic_30_days', 'due_cents' => null, 'period_days' => 30], $booking->payment_schedule);
        $this->assertSame(33000, $booking->customer_total_cents);
        $this->assertStringContainsString('si paga il primo periodo', $booking->shareText());
        $this->assertStringNotContainsString('Noleggio e servizi al ritiro: 300,00', $booking->shareText());
        $this->assertSame(25500, BookingPaymentPolicy::pickupDue(['total_cents' => 30000, 'days' => 35], 4500));
        $short = BookingPaymentPolicy::current(['total_cents' => 30000, 'days' => 29]);
        $this->assertSame(30000, BookingPaymentPolicy::pickupDue($short, 3000));
        $this->assertNull(BookingPaymentPolicy::pickupDue(array_replace($short, ['days' => 30]), 3000));
    }

    public function test_service_settlement_is_idempotent_and_does_not_reduce_the_rental_balance_or_collect_its_commission(): void
    {
        $booking = $this->booking();
        $payments = app(BookingPayments::class);
        $session = $this->stripeSessionFixture($booking);
        $payments->settle($session);
        $payments->settle($session);
        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame(3000, $booking->online_paid_cents);
        $this->assertSame(30000, $booking->pickup_due_cents);
        $this->assertSame(33000, $booking->customer_total_cents);
        $this->assertDatabaseCount('rental_charges', 0);
        $this->assertSame(4500, Commission::earnedCents($booking));
        $this->assertSame(0, Commission::collectedCents($booking));
        $this->assertEquals(0, $booking->rental->fresh()->admin_fee_collected_amount);
    }

    public function test_a_recorded_service_refund_does_not_create_a_negative_rental_advance(): void
    {
        $booking = $this->booking();
        $payments = app(BookingPayments::class);
        $payments->settle($this->stripeSessionFixture($booking));
        $refund = ['id' => 'ch_service_fixture', 'payment_intent' => 'pi_test_'.$booking->id,
            'amount' => 3000, 'amount_refunded' => 1000, 'livemode' => false, 'currency' => 'eur'];
        $payments->refunded($refund);
        $payments->refunded($refund);
        $booking->refresh();
        $this->assertSame(1000, $booking->refunded_cents);
        $this->assertSame(30000, $booking->pickup_due_cents);
        $this->assertSame(0, Commission::collectedCents($booking));
        $this->assertDatabaseCount('rental_charges', 0);
    }

    public function test_legacy_settlement_and_partial_refund_still_change_the_rental_advance(): void
    {
        $booking = $this->booking(service: false);
        $payments = app(BookingPayments::class);
        $payments->settle($this->stripeSessionFixture($booking));
        $booking->refresh();
        $this->assertSame(4500, $booking->online_paid_cents);
        $this->assertSame(25500, $booking->pickup_due_cents);
        $this->assertDatabaseCount('rental_charges', 1);
        $payments->refunded(['id' => 'ch_legacy_fixture', 'payment_intent' => 'pi_test_'.$booking->id,
            'amount' => 4500, 'amount_refunded' => 1000, 'livemode' => false, 'currency' => 'eur']);
        $this->assertSame(26500, $booking->fresh()->pickup_due_cents);
        $this->assertDatabaseCount('rental_charges', 2);
    }

    public function test_delivery_reuses_the_agreed_payment_policy_instead_of_the_current_search_policy(): void
    {
        $car = BookingPaymentPolicy::current(['id' => 1, 'supplier_id' => 1, 'place_id' => 1,
            'custom_delivery_enabled' => true, 'total_cents' => 10000, 'days' => 3, 'commission_bps' => 1500]);
        foreach ([false, true] as $service) {
            $agreed = $service ? $car : array_diff_key($car, ['customer_payment_policy' => true]);
            $agreed['customer_deposit_bps'] = $service ? 1000 : 1500;
            $case = new AmdRentEnquiry(['type' => 'delivery', 'status' => 'quoted', 'organization_id' => 1,
                'quote_expires_at' => now()->addDay(), 'delivery_fee_cents' => 1000,
                'booking_context' => ['pricelist' => 1, 'period' => ['place_id' => 1], 'car' => $agreed]]);
            $case->id = 777;
            $result = app(DeliveryQuotes::class)->apply($car, $case, collect());
            $this->assertSame($service, BookingPaymentPolicy::isService($result));
            $this->assertSame($service ? 1100 : 1650, DeliveryQuotes::onlineDue($result));
        }
    }

    #[DataProvider('driverPeriods')]
    public function test_additional_driver_caps_billed_days_including_partial_thirty_day_periods(int $days, int $billed): void
    {
        $this->assertSame($billed, AdditionalDriverPricing::billableDays($days));
        $this->assertSame($billed * 900, AdditionalDriverPricing::total(900, $days, AdditionalDriverPricing::CURRENT));
        $this->assertSame($days * 900, AdditionalDriverPricing::total(900, $days));
    }

    public static function driverPeriods(): array
    {
        return [[1, 1], [5, 5], [10, 5], [30, 5], [31, 6], [35, 10], [60, 10]];
    }

    private function booking(bool $service = true, int $days = 3): PublicBooking
    {
        $offer = $this->offer();
        $rental = Rental::withoutEvents(fn () => Rental::create(['organization_id' => 1, 'vehicle_id' => 1,
            'status' => 'reserved', 'planned_pickup_at' => '2026-09-10 10:00:00',
            'planned_return_at' => now()->setDate(2026, 9, 10)->setTime(10, 0)->addDays($days), 'amount' => '300.00']));
        $quote = ['total_cents' => 30000, 'days' => $days, 'commission_bps' => 1500, 'customer_deposit_bps' => 1500,
            'organization' => 'Agenzia dimostrativa', 'title' => 'Auto di prova', 'location' => 'Sede di prova', 'city' => 'Bari'];
        if ($service) $quote = BookingPaymentPolicy::current($quote);

        return PublicBooking::create(['reference' => 'AMD-POLICY-FIXTURE', 'request_hash' => hash('sha256', 'payment-policy-fixture'),
            'rental_id' => $rental->id, 'organization_id' => 1, 'public_rental_offer_id' => $offer->id,
            'first_name' => 'Cliente', 'last_name' => 'Dimostrativo', 'email' => 'customer@example.test', 'phone' => '+393200000000',
            'pickup_at' => $rental->planned_pickup_at, 'return_at' => $rental->planned_return_at,
            'total_cents' => 30000, 'deposit_cents' => 50000, 'payment_method' => 'stripe', 'payment_status' => 'pending',
            'online_due_cents' => DeliveryQuotes::onlineDue($quote), 'quote_snapshot' => $quote,
            'payment_expires_at' => now()->addMinutes(30), 'accepted_at' => now()]);
    }

    private function stripeSessionFixture(PublicBooking $booking): array
    {
        return ['id' => 'cs_test_'.$booking->id, 'client_reference_id' => $booking->reference,
            'metadata' => ['booking_reference' => $booking->reference], 'livemode' => false, 'mode' => 'payment',
            'currency' => 'eur', 'amount_total' => $booking->online_due_cents, 'payment_status' => 'paid', 'status' => 'complete',
            'payment_intent' => 'pi_test_'.$booking->id];
    }
}
