<?php

namespace Tests\Feature;

use App\Models\{AmdRentEnquiry, Location, PublicBooking, PublicCustomer, PublicDeliveryLocation};
use App\Services\Geocoding\PlaceSelection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Auth, DB, Http, Mail, Schema};
use Spatie\Permission\Models\Permission;
use Tests\Support\PublicBookingTestCase;

class AmdRentNotificationsTest extends PublicBookingTestCase
{
    private const CUSTOMER = 'cliente@example.test';
    private const RENTER = 'noleggiatore@example.test';
    private const STAFF = 'operazioni@example.test';
    private const OUTBOX = 'amd_rent_mail_outbox';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rental_checklists', fn (Blueprint $table) => $table->id());
        (require database_path('migrations/2026_12_10_120000_add_amd_rent_handover_and_cancellation.php'))->up();
        (require database_path('migrations/2026_12_11_120000_add_cancellation_requests_to_public_bookings.php'))->up();
        (require database_path('migrations/2026_12_11_100000_create_amd_rent_mail_outbox.php'))->up();

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('email')->nullable();
        });
        Schema::create('rental_charges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rental_id');
            $table->string('payment_reference')->nullable();
            $table->softDeletes();
        });
        DB::table('organizations')->where('id', 1)->update(['email' => self::RENTER]);
        DB::table('organizations')->where('id', 2)->update(['email' => 'altro-noleggiatore@example.test']);
        config([
            'amd_rent.outbound_mail_enabled' => true,
            'amd_rent.outbound_mail_staff_email' => self::STAFF,
        ]);
        Mail::fake();
    }

    public function test_confirmed_payment_enqueues_each_booking_notification_once(): void
    {
        $booking = $this->book();
        $this->assertSame([], $this->recipients('booking_paid'));

        $this->confirmPayment($booking);
        $this->confirmPayment($booking);

        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('booking_paid'));
        Mail::assertNothingSent();
    }

    public function test_refund_received_first_does_not_send_a_booking_confirmation(): void
    {
        $booking = $this->book();
        $session = $this->paidSession($booking);
        Http::fake(['https://api.stripe.com/v1/checkout/sessions/'.$session['id'] => Http::response($session)]);
        $charge = [
            'id' => 'ch_refund_first', 'object' => 'charge', 'livemode' => false, 'currency' => 'eur',
            'metadata' => ['booking_reference' => $booking->reference], 'payment_intent' => $session['payment_intent'],
            'amount' => $booking->online_due_cents, 'amount_refunded' => $booking->online_due_cents,
        ];

        $this->webhook('charge.refunded', $charge);
        $this->confirmPayment($booking);
        $this->webhook('charge.refunded', $charge);

        $this->assertSame('review', $booking->fresh()->payment_status);
        $this->assertSame($booking->online_due_cents, $booking->fresh()->refunded_cents);
        $this->assertSame([], $this->recipients('booking_paid'));
        $this->assertSame([], $this->recipients('booking_cancelled'));
        $this->assertSame([self::CUSTOMER, self::STAFF], $this->recipients('refund_registered'));
    }

    public function test_customer_cancellation_request_keeps_the_car_reserved_until_era_confirms(): void
    {
        $booking = $this->book();
        $this->confirmPayment($booking);
        $this->signIn($this->customer());

        $details = route('public-account.booking', $booking->reference);
        $request = route('public-account.booking.cancellation.store', $booking->reference);
        $this->get($details)->assertOk()->assertSee('Richiedi annullamento');
        $this->postJson($request, ['reason' => 'customer'])->assertUnprocessable()
            ->assertJsonValidationErrors('acknowledge_fee');
        $this->postJson($request, ['reason' => 'supplier'])->assertUnprocessable()
            ->assertJsonValidationErrors('note');
        $note = 'Motivo dimostrativo inserito dal cliente';
        $this->post($request, ['reason' => 'customer', 'acknowledge_fee' => 1, 'note' => $note])
            ->assertStatus(303)->assertRedirect($details);
        $this->post($request, ['reason' => 'supplier', 'note' => 'Secondo invio di prova'])
            ->assertStatus(303)->assertRedirect($details);

        $booking->refresh();
        $this->assertSame('customer', $booking->cancellation_request_reason);
        $this->assertNotNull($booking->cancellation_requested_at);
        $this->assertSame($note, $booking->cancellation_request_note);
        $this->assertSame('reserved', $booking->rental->status);
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('cancellation_requested'));
        $this->assertSame([], $this->recipients('booking_cancelled'));
        $this->get($details)->assertOk()->assertSee('Annullamento richiesto');
        $this->get($booking->confirmationUrl())->assertOk()->assertDontSee($note)->assertDontSee('Richiedi annullamento');

        $operator = $this->publisher();
        $operator->givePermissionTo(Permission::findOrCreate('rentals.cancel', 'web'));
        $pending = route('public-bookings.index', ['cancellation' => 1]);
        config(['era.modern_for_renters' => true]);
        $this->flushSession();
        $this->actingAs($this->publisher(2, 'renter'), 'web')->get($pending)
            ->assertOk()->assertDontSee($booking->reference)->assertDontSee($note);
        $this->flushSession();
        Auth::forgetGuards();
        $this->actingAs($operator, 'web')->get($pending)
            ->assertOk()->assertSee($booking->reference)->assertSee('Annullamento richiesto dal cliente')->assertSee($note);
        $this->postJson(route('rentals.cancel', $booking->rental), ['cancellation_cause' => 'customer'])
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->get($pending)->assertOk()->assertDontSee($booking->reference);
        $this->assertSame($booking->online_due_cents, $booking->fresh()->online_paid_cents);
        $this->assertSame(0, $booking->fresh()->refunded_cents);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('booking_cancelled'));
        Mail::assertNothingSent();
    }

    public function test_unverified_or_other_customers_cannot_request_cancellation(): void
    {
        $booking = $this->book();
        $this->confirmPayment($booking);
        $request = route('public-account.booking.cancellation.store', $booking->reference);
        $data = ['reason' => 'customer', 'acknowledge_fee' => 1];

        $this->post($request, $data)->assertRedirect(route('public-account.login'));
        $this->signIn($this->customer(verified: false));
        $this->post($request, $data)->assertRedirect(route('public-account.verification.notice'));
        $this->signIn($this->customer('altro-cliente@example.test'));
        $this->post($request, $data)->assertNotFound();

        $this->assertNull($booking->fresh()->cancellation_requested_at);
        $this->assertSame([], $this->recipients('cancellation_requested'));
    }

    public function test_unpaid_bookings_and_bookings_past_pickup_cannot_request_cancellation(): void
    {
        $booking = $this->book();
        $this->signIn($this->customer());
        $request = route('public-account.booking.cancellation.store', $booking->reference);
        $data = ['reason' => 'customer', 'acknowledge_fee' => 1];

        $this->post($request, $data)->assertStatus(409);
        $this->confirmPayment($booking);
        $this->travelTo($booking->pickup_at->copy()->addMinute());
        $this->post($request, $data)->assertStatus(409);

        $this->assertNull($booking->fresh()->cancellation_requested_at);
        $this->assertSame([], $this->recipients('cancellation_requested'));
    }

    public function test_a_resubmitted_long_term_request_sends_one_acknowledgement_and_one_staff_notice(): void
    {
        $page = $this->get(route('public-site.long-term'))->assertOk();
        $data = [
            'customer_name' => 'Cliente dimostrativo', 'email' => self::CUSTOMER, 'phone' => '+393200000000',
            'customer_type' => 'business', 'company_name' => 'Azienda dimostrativa', 'vehicle_request' => 'Panda',
            'duration_months' => 36, 'annual_km' => 15000, 'accept_contact' => 1, 'request_token' => $page->viewData('token'),
        ];

        $this->post(route('public-site.long-term.store'), $data)->assertStatus(303);
        $this->post(route('public-site.long-term.store'), $data)->assertStatus(303);

        $this->assertNull(AmdRentEnquiry::sole()->organization_id);
        $this->assertSame([self::CUSTOMER, self::STAFF], $this->recipients('long_term_requested'));
    }

    public function test_delivery_request_notifies_the_correct_renter_and_its_quote_notifies_the_customer(): void
    {
        $this->offer();
        Location::findOrFail(1)->update(['lat' => 41.12, 'lng' => 16.86]);
        $service = PublicDeliveryLocation::firstOrFail();
        $service->update(['custom_delivery_enabled' => true, 'delivery_origin_location_id' => 1,
            'delivery_radius_km' => 10, 'custom_delivery_fee_cents' => 3000]);
        $this->startSession();
        $point = app(PlaceSelection::class)->issue([
            ['label' => 'Hotel dimostrativo, via di prova 10, Bari', 'lat' => 41.12, 'lng' => 16.86],
        ])[0];
        $form = $this->bookingForm(['place_id' => $service->public_pickup_place_id, 'request_delivery' => 1,
            'delivery_address' => $point['label'], 'delivery_place' => $point['token']]);

        $this->post(route('public-cars.booking.store', 1), $form)->assertStatus(303);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('delivery_requested'));
        $this->assertSame([], $this->recipients('booking_paid'));
        $this->assertDatabaseCount('rentals', 0);

        $case = AmdRentEnquiry::sole();
        $this->actingAs($this->publisher(), 'web')->put(route('amd-rent.enquiries.update', $case), [
            'revision' => $case->revision, 'status' => 'quoted', 'delivery_fee' => 30, 'quote_valid_until' => '2026-09-09',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([self::CUSTOMER], $this->recipients('delivery_quoted'));
        $this->assertSame([], $this->recipients('booking_paid'));
    }

    private function book(): PublicBooking
    {
        $this->offer();
        $this->post(route('public-cars.booking.store', 1), $this->bookingForm())->assertStatus(303);
        return PublicBooking::sole();
    }

    private function bookingForm(array $filters = []): array
    {
        $page = $this->get(route('public-cars.booking.create', ['pricelist' => 1] + $this->period($filters)))->assertOk();
        return $page->viewData('filters') + $this->bookingDetailsFixture() + [
            'checkout_token' => $page->viewData('checkoutToken'), 'first_name' => 'Cliente', 'last_name' => 'Dimostrativo',
            'email' => self::CUSTOMER, 'phone' => '+393200000000', 'accept_summary' => 1,
        ];
    }

    private function customer(string $email = self::CUSTOMER, bool $verified = true): PublicCustomer
    {
        $customer = PublicCustomer::create(['first_name' => 'Cliente', 'last_name' => 'Dimostrativo', 'email' => $email,
            'phone' => '+393200000000', 'password' => 'PasswordTest2026']);
        if ($verified) $customer->markEmailAsVerified();
        return $customer;
    }

    private function signIn(PublicCustomer $customer): void
    {
        $this->actingAs($customer, 'public_customer');
        Auth::shouldUse('web');
        $this->withSession(['public_customer_password_hash' => $customer->getAuthPassword()]);
    }

    private function confirmPayment(PublicBooking $booking): void
    {
        $this->webhook('checkout.session.completed', $this->paidSession($booking));
    }

    private function paidSession(PublicBooking $booking): array
    {
        return [
            'id' => $booking->stripe_session_id, 'client_reference_id' => $booking->reference,
            'metadata' => ['booking_reference' => $booking->reference], 'mode' => 'payment', 'livemode' => false,
            'currency' => 'eur', 'amount_total' => $booking->online_due_cents, 'payment_status' => 'paid', 'status' => 'complete',
            'payment_intent' => 'pi_test_'.$booking->id,
        ];
    }

    private function webhook(string $type, array $object): void
    {
        $body = json_encode(['id' => 'evt_fixture', 'object' => 'event', 'type' => $type, 'livemode' => false,
            'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_fixture');
        $this->call('POST', route('amd-rent.stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $body)->assertOk();
    }

    private function recipients(string $event): array
    {
        return DB::table(self::OUTBOX)->where('event', $event)->orderBy('recipient')->pluck('recipient')->all();
    }
}
