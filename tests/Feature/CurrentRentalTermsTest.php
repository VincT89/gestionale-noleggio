<?php

namespace Tests\Feature;

use App\Domain\Rentals\PublicBookingService;
use App\Models\{AmdRentOption, PublicBooking, Rental, RentalContractSnapshot, VehicleProduct};
use App\Services\AmdRent\{BookingPaymentPolicy, MileageTerms};
use App\Services\LegalDocuments;
use Illuminate\Support\Facades\{Crypt, Http, Schema};
use Tests\Support\PublicBookingTestCase;

class CurrentRentalTermsTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        if (!Schema::hasColumn('vehicle_products', 'public_rental_category')) {
            (require database_path('migrations/2026_12_04_120000_add_public_rental_category_to_vehicle_products_table.php'))->up();
        }
        config(['amd_rent.payment_mode' => 'stripe', 'amd_rent.stripe_secret' => 'sk_test_fixture', 'amd_rent.stripe_live' => false]);
    }

    private function checkout(array $period = []): \Illuminate\Testing\TestResponse
    {
        $offer = $this->offer(vehicle: ['insurance_rca_cents' => 50000, 'insurance_kasko_cents' => 100000, 'insurance_furto_cents' => 150000]);
        $product = VehicleProduct::create(['name' => 'Segmento artificiale Standard', 'public_rental_category' => 'standard']);
        $offer->vehicle->update(['vehicle_product_id' => $product->id]);
        return $this->get(route('public-cars.booking.create', ['pricelist' => 1]
            + $this->period(array_replace(['return_at' => '2026-09-11T10:00', 'driver_age_band' => 'age_27_plus'], $period))))->assertOk();
    }

    private function submission(\Illuminate\Testing\TestResponse $page): array
    {
        return $page->viewData('filters') + $this->bookingDetailsFixture() + [
            'checkout_token' => $page->viewData('checkoutToken'), 'first_name' => 'Cliente', 'last_name' => 'Dimostrativo',
            'email' => 'current@example.test', 'phone' => '+390800000000', 'accept_summary' => 1,
            'accept_conditions' => 1, 'legal_documents_version' => app(LegalDocuments::class)->currentBookingVersion(),
        ];
    }

    public function test_current_checkout_displays_total_service_and_full_rental_separately_and_exports_the_real_view(): void
    {
        AmdRentOption::create(['organization_id' => 1, 'kind' => 'standard', 'name' => 'AMD Standard',
            'published' => true, 'coverage' => ['furto_incendio' => null, 'kasko' => null]]);
        AmdRentOption::create(['organization_id' => 1, 'kind' => 'plus', 'name' => 'AMD Plus', 'published' => true,
            'protection_type' => 'reduction', 'price_unit' => 'multiplier', 'price_multiplier_bps' => 18800,
            'description' => 'Riduzione dimostrativa delle franchigie.', 'exclusions' => 'Condizioni dimostrative.', 'depositable' => false]);
        $page = $this->checkout()->assertSee('110,00 €')->assertSee('10,00 €')->assertSee('100,00 €')
            ->assertSee('+88,00 € per il noleggio')->assertSee('accept_conditions', false)
            ->assertSee('2.600 km mensili')->assertDontSee('100 km per il periodo');
        $this->assertSame(BookingPaymentPolicy::CURRENT, $page->viewData('car')['customer_payment_policy']);
        $this->export('checkout.html', $page->getContent());
        $this->export('conditions.html', $this->get(app(LegalDocuments::class)->bookingUrl())->assertOk()->getContent());
    }

    public function test_conditions_must_be_explicitly_accepted_and_match_the_signed_form_version(): void
    {
        $service = app(LegalDocuments::class);
        $previousVersion = '6899c311cc9de911a3224483be8b37fc8789680b004f772032336f5d63c4f80b';
        $page = $this->checkout()->assertSee('name="accept_conditions" type="checkbox" value="1" required', false)
            ->assertSee('name="legal_documents_version" value="'.$service->currentBookingVersion().'"', false)
            ->assertSee($service->bookingUrl(), false);
        $this->assertNotSame($previousVersion, $service->currentBookingVersion());
        $data = $this->submission($page);
        $this->post(route('public-cars.booking.store', 1), array_replace($data, ['accept_conditions' => 0]))
            ->assertSessionHasErrors('accept_conditions');
        $previousIntent = json_decode(Crypt::decryptString($data['checkout_token']), true, 32, JSON_THROW_ON_ERROR);
        $previousIntent['legal_documents_version'] = $previousVersion;
        $this->post(route('public-cars.booking.store', 1), array_replace($data, [
            'checkout_token' => Crypt::encryptString(json_encode($previousIntent, JSON_THROW_ON_ERROR)),
            'legal_documents_version' => $previousVersion,
        ]))
            ->assertSessionHasErrors('accept_conditions');
        $this->post(route('public-cars.booking.store', 1), array_replace($data, ['legal_documents_version' => str_repeat('f', 64)]))
            ->assertSessionHasErrors('accept_conditions');
        $this->assertSame(0, PublicBooking::count());
    }

    public function test_payment_unavailability_does_not_confirm_a_new_booking_without_the_service(): void
    {
        $page = $this->checkout();
        config(['amd_rent.payment_mode' => 'pickup']);
        $this->post(route('public-cars.booking.store', 1), $this->submission($page))->assertSessionHasErrors('booking');
        $this->assertSame(0, PublicBooking::count());
    }

    public function test_reserved_terms_freeze_the_exact_documents_and_monthly_policy_without_an_invented_allowance(): void
    {
        $page = $this->checkout();
        $intent = json_decode(Crypt::decryptString($page->viewData('checkoutToken')), true, 32, JSON_THROW_ON_ERROR);
        $intent['booking_details'] = ['driver_age_band' => 'age_27_plus'] + $this->bookingDetailsFixture();
        $intent['accept_conditions'] = true;
        $booking = app(PublicBookingService::class)->reserve($intent,
            ['first_name' => 'Cliente', 'last_name' => 'Dimostrativo', 'email' => 'frozen@example.test', 'phone' => '+390800000000']);
        $this->assertSame(10000, $booking->total_cents);
        $this->assertSame(1000, $booking->online_due_cents);
        $this->assertSame(11000, $booking->customer_total_cents);
        $this->assertSame(10000, $booking->pickup_due_cents);
        $service = app(LegalDocuments::class);
        $accepted = $booking->quote_snapshot['legal_documents'];
        $this->assertSame($service->currentBookingVersion(), $accepted['version']);
        $this->assertSame(['integrazione', 'era', 'allegato-a'], array_column($accepted['documents'], 'id'));
        $this->assertNotNull($accepted['accepted_at']);
        $snapshot = RentalContractSnapshot::where('rental_id', $booking->rental_id)->firstOrFail()->pricing_snapshot;
        $this->assertSame(MileageTerms::CURRENT, $snapshot['mileage_policy']);
        $this->assertSame(2600, $snapshot['monthly_km_limit']);
        $this->assertArrayNotHasKey('included_km_total', $snapshot);
        $this->assertSame([$accepted['documents'][1], $accepted['documents'][0], $accepted['documents'][2]], $snapshot['legal_documents']['documents']);
        $this->assertSame($accepted['version'], $snapshot['legal_documents']['booking_version']);
        $html = view('pdfs.public-booking', ['booking' => $booking, 'car' => $booking->quote_snapshot])->render();
        $this->assertStringContainsString('110,00 EUR', $html);
        $this->assertStringContainsString('Servizio di prenotazione aggiuntivo (10%)', $html);
        $this->assertStringContainsString('100,00 EUR', $html);
        $this->assertStringContainsString('Condizioni delle prenotazioni online, pagina 1', $html);
        $this->assertStringContainsString('Allegato A — Tariffario, pagina 1', $html);
        $this->assertStringNotContainsString('Condizioni generali AMD Rent, pagina', $html);
        $documents = $service->documentsForSnapshot($accepted);
        preg_match_all('~src="data:image/png;base64,([^"]+)"~', $html, $images);
        $appendixHashes = array_map(fn (string $encoded) => hash('sha256', base64_decode($encoded, true)), array_slice($images[1], 1));
        $this->assertSame(array_column(array_merge(...array_column($documents, 'pages')), 'sha256'), $appendixHashes);
        $response = $this->get($booking->pdfUrl())->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->export('booking.pdf', $response->getContent());
    }

    private function export(string $name, string $html): void
    {
        $directory = getenv('ADM_ERA_LEGAL_PREVIEW_DIR');
        if (!$directory) return;
        $resolved = realpath($directory);
        $temporary = realpath(sys_get_temp_dir());
        if (!$resolved || !$temporary || dirname($resolved) !== $temporary || !str_starts_with(basename($resolved), 'amd-legal-qa-')) {
            throw new \RuntimeException('Directory anteprime non consentita.');
        }
        file_put_contents($resolved.DIRECTORY_SEPARATOR.$name, $html);
    }

    public function test_periodic_payments_are_described_without_a_fictitious_instalment_amount(): void
    {
        $page = $this->checkout(['return_at' => '2026-10-10T10:00']);
        $page->assertSee('Primo periodo al ritiro')->assertSee('successivi ogni 30 giorni')
            ->assertDontSee('3000 km per il periodo');
        $quote = $page->viewData('car');
        $this->assertSame(30, $quote['days']);
        $this->assertNull(BookingPaymentPolicy::pickupDue($quote, 30000));
        $booking = new PublicBooking(['total_cents' => $quote['total_cents'], 'quote_snapshot' => $quote,
            'payment_status' => 'failed', 'online_due_cents' => 30000]);
        $this->assertSame(0, $booking->payment_schedule['due_cents']);
        $this->assertSame('single', $booking->payment_schedule['mode']);
    }

    public function test_daily_allowance_is_not_silently_substituted_for_the_undefined_monthly_settlement(): void
    {
        $rental = (new Rental())->forceFill(['mileage_out' => 0, 'mileage_in' => 5000]);
        $rental->setRelation('pickupChecklist', null)->setRelation('returnChecklist', null);
        $rental->setRelation('contractSnapshot', new RentalContractSnapshot(['pricing_snapshot' => [
            'mileage_policy' => MileageTerms::CURRENT, 'monthly_km_limit' => 2600, 'km_daily_limit' => 100, 'days' => 30,
        ]]));
        $this->assertSame(0, $rental->distance_overage_km);
        $rental->setRelation('contractSnapshot', new RentalContractSnapshot(['pricing_snapshot' => ['km_daily_limit' => 100, 'days' => 30]]));
        $this->assertSame(2000, $rental->distance_overage_km);
    }
}
