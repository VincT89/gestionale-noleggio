<?php

namespace Tests\Feature;

use App\Models\{AmdRentEnquiry, Location, PublicBooking, PublicCustomer, PublicDeliveryLocation};
use App\Services\Contracts\GenerateRentalContract;
use App\Services\Geocoding\PlaceSelection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\{Auth, DB, Http, Mail, Schema, Storage, View};
use Spatie\Permission\Models\Permission;
use Symfony\Component\Mime\Email;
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
        $this->assertSame([], $this->recipients('booking_contract_draft'));

        $this->confirmPayment($booking);
        $this->confirmPayment($booking);

        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('booking_paid'));
        $this->assertSame([self::CUSTOMER], $this->recipients('booking_contract_draft'));
        Mail::assertNothingSent();
    }

    public function test_customer_receives_the_draft_after_payment_and_the_signed_contract_after_signature(): void
    {
        $this->prepareContractRendering();
        (require database_path('migrations/2026_01_27_110045_create_media_email_deliveries_table.php'))->up();
        $disk = Storage::fake('contract-mail-test');
        config([
            'filesystems.default' => 'contract-mail-test',
            'filesystems.disks.contract-mail-test' => ['driver' => 'local', 'root' => $disk->path('')],
            'media-library.disk_name' => 'contract-mail-test',
            'rentals.admin_email' => null,
        ]);
        $transport = $this->arrayMailer();
        $booking = $this->book();
        $rental = $booking->rental;
        $storedSnapshot = $rental->contractSnapshot()->sole();
        $snapshot = $storedSnapshot->pricing_snapshot;
        unset($snapshot['legal_documents']['pdf_layout']);
        $storedSnapshot->update(['pricing_snapshot' => $snapshot]);
        $renderedWithSignatures = [];
        $renderedLayouts = [];
        View::composer('contracts.rental', function ($view) use (&$renderedWithSignatures, &$renderedLayouts) {
            $data = $view->getData();
            $renderedWithSignatures[] = $data['render_signatures'];
            $renderedLayouts[] = $data['legal_documents_snapshot']['pdf_layout'];
        });

        $this->confirmPayment($booking);
        $this->assertCount(0, $transport->messages());
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertCount(4, $transport->messages());
        $this->assertSame([false], $renderedWithSignatures);
        $attachments = $transport->messages()->map(fn ($message) => $message->getOriginalMessage())
            ->filter(fn (Email $message) => $message->getAttachments() !== []);
        $draft = $attachments->sole();
        $this->assertSame(self::CUSTOMER, $draft->getTo()[0]->getAddress());
        $attachment = $draft->getAttachments()[0];
        $this->assertSame('bozza-contratto-'.$booking->reference.'.pdf', $attachment->getFilename());
        $this->assertSame('application/pdf', $attachment->getMediaType().'/'.$attachment->getMediaSubtype());
        $this->assertStringStartsWith('%PDF-', $attachment->getBody());
        $this->assertDatabaseCount('media', 0);
        $this->assertSame($snapshot, $rental->contractSnapshot()->sole()->pricing_snapshot);

        $rental->addMedia(UploadedFile::fake()->image('firma-di-collaudo.png', 40, 20))->toMediaCollection('signature_customer');
        $signed = app(GenerateRentalContract::class)->handle($rental, forceSigned: true);
        $this->app->terminate();

        $this->assertSame([false, true], $renderedWithSignatures);
        $this->assertSame(['era-articles-only', 'era-articles-only'], $renderedLayouts);
        $this->assertCount(5, $transport->messages());
        $email = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame(self::CUSTOMER, $email->getTo()[0]->getAddress());
        $this->assertStringContainsString('Contratto firmato', $email->getSubject());
        $this->assertSame($signed->file_name, $email->getAttachments()[0]->getFilename());
        $this->assertStringStartsWith('%PDF-', $email->getAttachments()[0]->getBody());

        Schema::table('rental_checklists', function (Blueprint $table) {
            $table->unsignedBigInteger('rental_id');
            $table->string('type');
        });
        DB::table('rental_checklists')->insert(['rental_id' => $rental->id, 'type' => 'pickup']);
        $operator = $this->publisher();
        foreach (['rentals.view', 'rentals.contract.upload_signed', 'media.attach.contract_signed', 'media.attach.rental_document'] as $name) {
            $operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($operator, 'web')->post(route('rentals.media.contract.signed.store', $rental), [
            'file' => UploadedFile::fake()->image('contratto-firmato-di-collaudo.png', 40, 20),
        ])->assertCreated();

        $uploadedContract = $rental->fresh()->currentContractDocument('signatures');
        $mirror = $rental->checklists()->firstOrFail()->getFirstMedia('signatures');
        $this->assertNotSame($signed->id, $uploadedContract->id);
        $this->assertEquals($uploadedContract->id, $mirror->getCustomProperty('copied_from_signed_contract'));
        $this->assertCount(5, $transport->messages());
    }

    public function test_a_draft_render_failure_only_retries_the_contract_email(): void
    {
        $this->prepareContractRendering();
        $transport = $this->arrayMailer();
        $booking = $this->book();
        $this->confirmPayment($booking);
        View::composer('contracts.rental', fn () => throw new \RuntimeException('Errore di rendering simulato.'));

        $this->artisan('amd-rent:send-mail')->assertSuccessful();

        $this->assertCount(3, $transport->messages());
        $this->assertDatabaseHas(self::OUTBOX, [
            'event' => 'booking_contract_draft', 'recipient' => self::CUSTOMER, 'attempts' => 1, 'sent_at' => null,
        ]);
        $this->assertSame(3, DB::table(self::OUTBOX)->where('event', 'booking_paid')->whereNotNull('sent_at')->count());
    }

    public function test_the_draft_never_reaches_a_bookings_previous_customer_address(): void
    {
        $this->prepareContractRendering();
        $transport = $this->arrayMailer();
        $booking = $this->book();
        $this->confirmPayment($booking);
        $booking->rental->customer()->update(['email' => 'nuovo@example.test']);
        $rendered = false;
        View::composer('contracts.rental', function () use (&$rendered) {
            $rendered = true;
        });

        $this->artisan('amd-rent:send-mail');

        $this->assertFalse($rendered);
        $this->assertCount(3, $transport->messages());
        $this->assertSame(3, DB::table(self::OUTBOX)->where('event', 'booking_paid')->whereNotNull('sent_at')->count());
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
        $this->assertSame([], $this->recipients('booking_contract_draft'));
        $this->assertSame([], $this->recipients('booking_cancelled'));
        $this->assertSame([self::CUSTOMER, self::STAFF], $this->recipients('refund_registered'));
    }

    public function test_customer_cancellation_request_keeps_the_car_reserved_until_era_confirms(): void
    {
        $booking = $this->book(['pickup_at' => '2026-10-25T10:00', 'return_at' => '2026-10-28T10:00']);
        $this->confirmPayment($booking);
        /** The deadline crosses the end of daylight saving time in Italy. */
        $deadline = $booking->pickup_at->copy()->utc()->subHours(48)->tz(config('app.timezone'));
        $this->travelTo($deadline);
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
        $this->travelTo($deadline->copy()->addMinute());
        $this->post($request, ['reason' => 'supplier', 'note' => 'Secondo invio di prova'])
            ->assertStatus(303)->assertRedirect($details);

        $booking->refresh();
        $this->assertSame('customer', $booking->cancellation_request_reason);
        $this->assertTrue($booking->cancellation_requested_at->equalTo($deadline));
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

    public function test_late_voluntary_cancellation_is_rejected_but_the_customer_can_report_a_delivery_problem(): void
    {
        $booking = $this->book();
        $this->confirmPayment($booking);
        $this->travelTo($booking->pickup_at->copy()->utc()->subHours(48)->addMinute()->tz(config('app.timezone')));
        $this->signIn($this->customer());

        $details = route('public-account.booking', $booking->reference);
        $request = route('public-account.booking.cancellation.store', $booking->reference);
        $this->get($details)->assertOk()->assertSee('48 ore')->assertDontSee('Richiedi annullamento')
            ->assertSee('Segnala un problema con la consegna');
        $this->postJson($request, ['reason' => 'customer', 'acknowledge_fee' => 1])
            ->assertConflict()->assertJsonPath('message', fn (string $message) => str_contains($message, '48 ore'));

        $this->assertNull($booking->fresh()->cancellation_requested_at);
        $this->assertSame([], $this->recipients('cancellation_requested'));

        $this->post($request, ['reason' => 'supplier', 'note' => 'Il noleggiatore ha segnalato un problema.'])
            ->assertStatus(303)->assertRedirect($details);
        $booking->refresh();
        $this->assertSame('supplier', $booking->cancellation_request_reason);
        $this->assertSame('reserved', $booking->rental->status);
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame([self::CUSTOMER, self::RENTER, self::STAFF], $this->recipients('cancellation_requested'));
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

    private function book(array $filters = []): PublicBooking
    {
        $this->offer();
        $this->post(route('public-cars.booking.store', 1), $this->bookingForm($filters))->assertStatus(303);
        return PublicBooking::sole();
    }

    private function prepareContractRendering(): void
    {
        (require database_path('migrations/2026_09_09_160000_create_rental_extensions_table.php'))->up();
        (require database_path('migrations/2026_01_09_184526_add_second_driver_and_final_amount_override_to_rentals_table.php'))->up();
    }

    private function arrayMailer(): ArrayTransport
    {
        config([
            'amd_rent.outbound_mail_worker' => true,
            'mail.default' => 'array',
            'mail.from.address' => 'mittente@example.test',
        ]);
        Mail::swap(new MailManager($this->app));

        return Mail::mailer('array')->getSymfonyTransport();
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
