<?php

namespace Tests\Feature;

use App\Livewire\Vehicles\Pricing;
use App\Models\{AmdRentOption, PublicBooking, RentalContractSnapshot, Vehicle, VehiclePricelist};
use App\Services\AmdRent\{BookingOptions, DeliveryQuotes, DriverAgePricing};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PublicBookingTestCase;

class PublicCheckoutSettingsTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        /** Match MySQL's existing sorting and publication helpers in the disposable SQLite fixture. */
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', static function ($value, ...$choices) {
            $index = array_search($value, $choices, true);
            return $index === false ? 0 : $index + 1;
        });
        DB::connection()->getPdo()->sqliteCreateFunction('IF', static fn ($condition, $yes, $no) => $condition ? $yes : $no);
        Schema::table('vehicle_pricelists', function (Blueprint $table) {
            $table->string('notes')->nullable();
            $table->unsignedInteger('second_driver_daily_cents')->nullable();
        });
    }

    protected function ageRules(): array
    {
        return ['age_18_21' => ['amount_cents' => 1000, 'unit' => 'day'],
            'age_22_26' => ['amount_cents' => 500, 'unit' => 'rental'],
            'age_27_plus' => ['amount_cents' => 500, 'unit' => 'rental'], '_public_age_policy' => DriverAgePricing::CURRENT];
    }

    protected function car(array $prices = []): void
    {
        $this->offer(price: $prices, vehicle: ['insurance_rca_cents' => 50000, 'insurance_kasko_cents' => 100000]);
    }

    protected function checkout(array $filters = []): \Illuminate\Testing\TestResponse
    {
        return $this->get(route('public-cars.booking.create', ['pricelist' => 1] + $this->period(array_replace(['driver_age_band' => 'age_27_plus'], $filters))))->assertOk();
    }

    protected function form(\Illuminate\Testing\TestResponse $page, array $changes = []): array
    {
        $form = array_replace($page->viewData('filters') + $this->bookingDetailsFixture() + [
            'checkout_token' => $page->viewData('checkoutToken'), 'first_name' => 'Cliente', 'last_name' => 'Dimostrativo',
            'email' => 'cliente@example.test', 'phone' => '+390800000000', 'accept_summary' => 1,
        ], $changes);
        if (!array_key_exists('birthdate', $changes) && $form['driver_age_band'] === 'age_18_21') $form['birthdate'] = '2005-01-01';
        if (!array_key_exists('birthdate', $changes) && $form['driver_age_band'] === 'age_22_26') $form['birthdate'] = '2003-01-01';
        return $form;
    }

    public static function invalidBirthdates(): array
    {
        return ['missing' => [null], 'empty' => [''], 'invalid day' => ['2006-02-30'], 'invalid format' => ['10/09/2006'],
            'future' => ['2026-09-09'], 'under eighteen at pickup' => ['2008-09-11'], 'array' => [['1980-01-01']]];
    }

    #[DataProvider('invalidBirthdates')]
    public function test_birthdate_is_required_and_invalid_future_or_underage_dates_cannot_create_an_order(mixed $invalid): void
    {
        $this->car();
        $page = $this->checkout();
        $page->assertSee('Data di nascita del conducente')->assertSee('name="birthdate"', false);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['birthdate' => $invalid]))
            ->assertRedirect()->assertSessionHasErrors('birthdate');
        $this->assertDatabaseCount('public_bookings', 0);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_a_young_driver_cannot_keep_an_older_band_even_when_the_prices_are_identical(): void
    {
        $this->car();
        $page = $this->checkout(['driver_age_band' => 'age_27_plus']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['birthdate' => '2005-01-01']))
            ->assertSessionHasErrors('driver_age_band');
        $this->assertDatabaseCount('public_bookings', 0);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_birthdays_are_counted_at_pickup_for_current_and_historical_age_bands(): void
    {
        foreach ([['2008-09-10', 18, 'age_18_21'], ['2005-09-10', 21, 'age_18_21'],
            ['2004-09-11', 21, 'age_18_21'], ['2004-09-10', 22, 'age_22_26'],
            ['2002-09-10', 24, 'age_22_26'], ['1999-09-10', 27, 'age_27_plus']] as [$birthdate, $age, $band]) {
            $this->assertSame($age, DriverAgePricing::ageAtPickup($birthdate, '2026-09-10T10:00'));
            $this->assertSame($band, DriverAgePricing::bandForAge($age));
        }
        $this->assertSame('18_21', DriverAgePricing::bandForAge(18, DriverAgePricing::LEGACY));
        $this->assertSame('over_21', DriverAgePricing::bandForAge(22, DriverAgePricing::LEGACY));
        $this->assertSame(17, DriverAgePricing::ageAtPickup('2008-09-11', '2026-09-10T10:00'));
        $this->assertNull(DriverAgePricing::bandForAge(17));
        $this->assertSame(20, DriverAgePricing::ageAtPickup('2004-02-29', '2025-02-28T23:59'));
        $this->assertSame(21, DriverAgePricing::ageAtPickup('2004-02-29', '2025-03-01T00:00'));
    }

    public function test_a_driver_turning_twenty_one_by_pickup_can_book_and_the_declared_details_are_saved(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules()]);
        $page = $this->checkout(['driver_age_band' => 'age_18_21']);
        $data = $this->form($page, ['birthdate' => '2005-09-10', 'driver_age_at_pickup' => 99]);
        $this->post(route('public-cars.booking.store', 1), $data)->assertStatus(303);
        $booking = PublicBooking::sole();
        $details = $booking->quote_snapshot['booking_details'];
        $this->assertSame('2005-09-10', $details['birthdate']);
        $this->assertSame(21, $details['driver_age_at_pickup']);
        $this->assertSame('2005-09-10', $booking->rental->customer->birthdate->toDateString());
        $this->assertSame($details, RentalContractSnapshot::sole()->pricing_snapshot['amd_rent_options']['booking_details']);
        $this->get($booking->confirmationUrl())->assertOk()->assertSee('10/09/2005')->assertSee('21 anni');
        $document = view('pdfs.public-booking', ['booking' => $booking, 'car' => $booking->quote_snapshot])->render();
        $this->assertStringContainsString('10/09/2005', $document);
        $this->assertStringContainsString('21 anni', $document);
        $this->actingAs($this->publisher())->get(route('public-bookings.index'))->assertOk()
            ->assertSee('Dati del conducente, fatturazione, protezione ed extra')->assertSee('10/09/2005')->assertSee('21 anni');
    }

    public function test_search_compares_complete_prices_for_the_selected_age_and_budget(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules()]);
        $filters = $this->period(['driver_age_band' => 'age_18_21', 'budget' => 362]);
        $this->get(route('public-cars.index', $filters))->assertOk()->assertViewHas('results', fn ($cars) => $cars->isEmpty());
        $this->get(route('public-cars.index', array_replace($filters, ['budget' => 363])))->assertOk()
            ->assertViewHas('results', fn ($cars) => $cars->first()['total_cents'] === 33000);
        $older = $this->checkout(['driver_age_band' => 'age_27_plus']);
        $this->assertSame(30500, $older->viewData('car')['total_cents']);
        $this->assertSame(500, $older->viewData('car')['driver_age']['total_cents']);
    }

    public function test_a_priced_age_band_cannot_be_omitted_or_changed_after_quoting(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules()]);
        $this->get(route('public-cars.booking.create', ['pricelist' => 1] + $this->period(['driver_age_band' => null])))->assertRedirect()
            ->assertSessionHasErrors('driver_age_band');
        $page = $this->checkout(['driver_age_band' => 'age_27_plus']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['driver_age_band' => 'age_18_21']))
            ->assertSessionHasErrors('checkout_token');
        $this->assertDatabaseCount('public_bookings', 0);
    }

    public function test_company_details_privacy_age_and_mileage_are_frozen_with_the_order(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules(), 'extra_km_cents' => 75, 'deposit_cents' => 60000]);
        $page = $this->checkout(['driver_age_band' => 'age_18_21']);
        $data = $this->form($page, ['booking_customer_type' => 'company', 'company_name' => 'Azienda dimostrativa',
            'vat_number' => '01234567890', 'sdi_code' => 'ABC1234', 'pec' => 'azienda@example.test']);
        $this->post(route('public-cars.booking.store', 1), $data)->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame(33000, $booking->total_cents);
        $details = $booking->quote_snapshot['booking_details'];
        $this->assertSame('Azienda dimostrativa', $details['company_name']);
        $this->assertSame('2026-11-26', $details['privacy']['version']);
        $snapshot = RentalContractSnapshot::sole()->pricing_snapshot;
        $this->assertSame(100, $snapshot['km_daily_limit']);
        $this->assertSame(75, $snapshot['extra_km_cents']);
        $this->assertSame(60000, $snapshot['deposit_cents']);
        $this->assertSame($details, $snapshot['amd_rent_options']['booking_details']);
        VehiclePricelist::first()->update(['driver_age_supplements' => ['age_18_21' => ['amount_cents' => 9999, 'unit' => 'day'], '_public_age_policy' => DriverAgePricing::CURRENT], 'extra_km_cents' => 99]);
        $this->get($booking->confirmationUrl())->assertOk()->assertSee('Azienda dimostrativa')->assertSee('330,00 €')->assertSee('0,75 €/km');
    }

    public function test_privacy_and_company_fields_are_validated_and_private_requests_exclude_company_data(): void
    {
        $this->car();
        $page = $this->checkout();
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['accept_privacy' => 0]))->assertSessionHasErrors('accept_privacy');
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['booking_customer_type' => 'company']))->assertSessionHasErrors(['company_name', 'vat_number']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['company_name' => 'Da escludere', 'vat_number' => '12345']))->assertStatus(303);
        $this->assertArrayNotHasKey('company_name', PublicBooking::sole()->quote_snapshot['booking_details']);
    }

    public function test_supplier_identity_is_hidden_until_an_order_exists(): void
    {
        $this->car();
        $this->get(route('public-cars.show', ['pricelist' => 1] + $this->period()))->assertOk()
            ->assertDontSee('Proprietario di prova')->assertDontSee('Sede di prova 1')->assertDontSee('Indirizzo di prova');
        $page = $this->checkout()->assertDontSee('Proprietario di prova')->assertDontSee('Sede di prova 1')->assertDontSee('Indirizzo di prova');
        $this->post(route('public-cars.booking.store', 1), $this->form($page))->assertStatus(303);
        $this->get(PublicBooking::sole()->confirmationUrl())->assertOk()->assertSee('Proprietario di prova')->assertSee('Sede di prova 1');
    }

    public function test_unavailable_accessories_cannot_be_selected_and_services_follow_protection(): void
    {
        $this->car();
        $blocked = AmdRentOption::create(['organization_id' => 1, 'kind' => 'service', 'name' => 'Catene dimostrative non disponibili',
            'published' => true, 'is_available' => false, 'price_unit' => 'rental', 'price_cents' => 500]);
        AmdRentOption::create(['organization_id' => 1, 'kind' => 'service', 'name' => 'Seggiolino dimostrativo',
            'published' => true, 'is_available' => true, 'price_unit' => 'day', 'price_cents' => 1000]);
        $page = $this->checkout()->assertSee('Seggiolino dimostrativo')->assertDontSee($blocked->name)
            ->assertSeeInOrder(['AMD Standard', 'Cosa ti serve in viaggio?', 'Seggiolino dimostrativo', 'Dati di fatturazione']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['extras' => [$blocked->id], 'displayed_total_cents' => 30500]))->assertSessionHasErrors('extras');
        $this->assertDatabaseCount('public_bookings', 0);
    }

    public function test_plus_multiplier_excludes_the_age_supplement_and_deposit_stays_separate(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules()]);
        AmdRentOption::create(['organization_id' => 1, 'kind' => 'standard', 'name' => 'Standard', 'published' => true,
            'coverage' => ['kasko' => null]]);
        $plus = AmdRentOption::create(['organization_id' => 1, 'kind' => 'plus', 'name' => 'AMD Plus', 'published' => true,
            'protection_type' => 'reduction', 'price_unit' => 'multiplier', 'price_multiplier_bps' => 18800, 'depositable' => true]);
        $depositNotice = 'Per questo veicolo potrebbe essere richiesta una cauzione, da versare al noleggiatore al momento del ritiro.';
        $page = $this->checkout(['return_at' => '2026-09-11T10:00', 'driver_age_band' => 'age_18_21'])
            ->assertSee('1.000,00 €')->assertSee('333,33 €')->assertSee('+88,00 € per il noleggio')
            ->assertSee($depositNotice)->assertDontSee('Cauzione in sede');
        $summary = \Illuminate\Support\Str::betweenFirst($page->getContent(), 'aria-labelledby="booking-summary-title">', '</aside>');
        $this->assertStringContainsString($depositNotice, $summary);
        $this->assertStringNotContainsString('500,00 €', $summary);
        $this->assertSame(1, substr_count($page->getContent(), $depositNotice));
        $car = BookingOptions::withAgreedOptions($page->viewData('car'), $page->viewData('bookingOptions') + ['selected_extras' => $page->viewData('bookingOptions')['extras']]);
        $this->assertSame(19800, $car['total_cents']);
        $this->assertSame(1980, DeliveryQuotes::onlineDue($car));
        $legacy = array_replace($car, ['customer_deposit_bps' => 1500]);
        unset($legacy['customer_payment_policy']);
        $this->assertSame(2970, DeliveryQuotes::onlineDue($legacy));
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['extras' => [$plus->id], 'displayed_total_cents' => 19800]))->assertStatus(303);
        $this->assertSame(50000, PublicBooking::sole()->deposit_cents);
        $this->assertSame('333.33', PublicBooking::sole()->rental->coverage->franchise_kasko);
    }

    public function test_delivery_age_terms_can_be_retained_when_the_current_price_changes(): void
    {
        $car = ['total_cents' => 15000, 'rental_total_cents' => 12000, 'vehicle_rental_total_cents' => 10000,
            'driver_age' => ['band' => '18_21', 'label' => 'Da 18 a 21 anni compresi', 'unit' => 'day', 'unit_cents' => 2000, 'total_cents' => 2000]];
        $agreed = ['driver_age' => array_replace($car['driver_age'], ['unit_cents' => 1000, 'total_cents' => 1000])];
        $kept = DriverAgePricing::retainAgreed($car, $agreed);
        $this->assertSame(14000, $kept['total_cents']);
        $this->assertSame(11000, $kept['rental_total_cents']);
        $this->assertSame(10000, $kept['vehicle_rental_total_cents']);
    }

    public function test_admin_can_save_clear_age_and_mileage_settings_on_a_draft(): void
    {
        $this->car();
        $this->actingAs($this->publisher());
        Livewire::test(Pricing::class, ['vehicle' => Vehicle::first()])->call('duplicateActiveToDraft')
            ->call('setMileageMode', 'unlimited')->assertSet('km_included_per_day', null)
            ->call('setMileageMode', '100')->assertSet('km_included_per_day', 100)
            ->set('driver_age_rules.age_18_21.enabled', true)->set('driver_age_rules.age_18_21.amount', '12.50')
            ->set('driver_age_rules.age_18_21.unit', 'day')->call('saveDraft')->assertHasNoErrors();
        $draft = VehiclePricelist::where('status', 'draft')->sole();
        $this->assertSame(['age_18_21' => ['amount_cents' => 1250, 'unit' => 'day'], '_public_age_policy' => DriverAgePricing::CURRENT], $draft->driver_age_supplements);
        $this->assertSame(100, $draft->km_included_per_day);
    }

    public static function renterInterfaces(): array
    {
        return ['classic' => [false], 'modern' => [true]];
    }

    #[DataProvider('renterInterfaces')]
    public function test_renter_sees_current_pricing_terms_and_keeps_existing_age_rules(bool $modern): void
    {
        config(['era.modern_for_renters' => $modern]);
        $legacyRules = ['18_21' => ['amount_cents' => 1000, 'unit' => 'day'], 'over_21' => ['amount_cents' => 500, 'unit' => 'rental']];
        $mileage = ['amount_cents' => 1300, 'unit' => 'rental'];
        $this->offer(1, 2, price: ['driver_age_supplements' => $legacyRules, 'free_mileage_supplement' => $mileage]);
        DB::table('vehicle_assignments')->insert(['vehicle_id' => 1, 'renter_org_id' => 2, 'start_at' => '2026-01-01']);
        foreach ([91 => 'vehicle_pricing.viewAny', 92 => 'vehicle_pricing.create'] as $id => $name) {
            DB::table('permissions')->insert(['id' => $id, 'name' => $name]);
            DB::table('role_has_permissions')->insert(['role_id' => 2, 'permission_id' => $id]);
        }
        $this->actingAs($this->publisher(2, 'renter'));
        Livewire::test(Pricing::class, ['vehicle' => Vehicle::first()])->call('duplicateActiveToDraft')
            ->call('setTab', 'settings')
            ->assertSee('2.600 km mensili')->assertSee('formula libera senza limite giornaliero')
            ->assertSee('La cauzione si versa in sede')->assertSee('servizio di prenotazione online di AMD Rent (10% aggiuntivo)')
            ->assertDontSee('chilometri illimitati')->assertDontSee('acconto online')
            ->assertDontSee('Offri Formula Libera con supplemento')->set('free_mileage_eur', '0.01')
            ->set('extra_km_eur', null)->call('saveDraft')->assertHasErrors(['extra_km_eur'])->set('extra_km_eur', 0.30)
            ->set('km_included_per_day', null)->assertDontSee('Supplementi per età del conducente')->set('driver_age_rules.18_21.enabled', true)
            ->set('driver_age_rules.18_21.amount', 0)->call('saveDraft')->assertHasNoErrors();
        $this->assertSame($legacyRules, VehiclePricelist::where('status', 'draft')->sole()->driver_age_supplements);
        $this->assertSame($mileage, VehiclePricelist::where('status', 'draft')->sole()->free_mileage_supplement);
        $this->assertSame(100, VehiclePricelist::where('status', 'draft')->sole()->km_included_per_day);
    }

    public function test_delivery_proposal_preserves_the_age_supplement_after_a_list_change(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules()]);
        \App\Models\Location::first()->update(['lat' => 41.12, 'lng' => 16.86]);
        $delivery = \App\Models\PublicDeliveryLocation::first();
        $delivery->update(['custom_delivery_enabled' => true, 'delivery_origin_location_id' => 1, 'delivery_radius_km' => 10, 'custom_delivery_fee_cents' => 3000]);
        $this->startSession();
        $point = app(\App\Services\Geocoding\PlaceSelection::class)->issue([['label' => 'Hotel dimostrativo, Bari', 'lat' => 41.12, 'lng' => 16.86]])[0];
        $page = $this->checkout(['driver_age_band' => 'age_18_21', 'place_id' => $delivery->public_pickup_place_id,
            'request_delivery' => 1, 'delivery_address' => $point['label'], 'delivery_place' => $point['token']]);
        $this->post(route('public-cars.booking.store', 1), $this->form($page))->assertStatus(303);
        $case = \App\Models\AmdRentEnquiry::sole();
        $this->assertSame(36000, $case->booking_context['car']['total_cents']);
        $this->assertSame('2005-01-01', $case->booking_context['car']['booking_details']['birthdate']);
        $this->assertSame(21, $case->booking_context['car']['booking_details']['driver_age_at_pickup']);
        $case->update(['status' => 'quoted', 'delivery_fee_cents' => 4000, 'quote_expires_at' => '2026-09-09', 'revision' => 2]);
        VehiclePricelist::first()->update(['driver_age_supplements' => ['age_18_21' => ['amount_cents' => 9000, 'unit' => 'day'], '_public_age_policy' => DriverAgePricing::CURRENT]]);
        $review = $this->post(\Illuminate\Support\Facades\URL::signedRoute('public-enquiries.accept', ['reference' => $case->reference]), ['accept_quote' => 1])->assertOk();
        $this->assertSame(37000, $review->viewData('car')['total_cents']);
        $this->assertSame(3000, $review->viewData('car')['driver_age']['total_cents']);
        $this->assertSame('2005-01-01', $review->viewData('bookingDetails')['birthdate']);
        $review->assertSee('value="2005-01-01"', false);
        $this->post(route('public-cars.booking.store', 1), $this->form($review))->assertStatus(303);
        $this->assertSame(37000, PublicBooking::sole()->total_cents);
        $this->assertSame(21, PublicBooking::sole()->quote_snapshot['booking_details']['driver_age_at_pickup']);
    }

    public function test_existing_pricing_still_works_before_the_optional_mileage_column_is_installed(): void
    {
        $this->car();
        (require database_path('migrations/2026_12_09_120000_add_free_mileage_supplement_to_vehicle_pricelists.php'))->down();
        $this->checkout()->assertDontSee('name="mileage_formula"', false);
        $this->actingAs($this->publisher());
        Livewire::test(Pricing::class, ['vehicle' => Vehicle::first()])
            ->call('setTab', 'settings')->call('saveDraft')->assertHasNoErrors()
            ->set('offer_free_mileage', true)->set('free_mileage_eur', '15')
            ->call('saveDraft')->assertHasErrors(['free_mileage_eur'])->assertSee('aggiornare il database di ERA');
        $this->assertSame(1, VehiclePricelist::where('status', 'draft')->count());
    }

    public function test_mileage_admin_sets_daily_or_fixed_price_on_draft_and_can_disable_it(): void
    {
        $this->car(['km_included_per_day' => null]);
        $this->actingAs($this->publisher());
        $form = Livewire::test(Pricing::class, ['vehicle' => Vehicle::first()])->call('duplicateActiveToDraft')
            ->assertSee('Offri Formula Libera con supplemento')->assertSet('offer_free_mileage', false)
            ->set('offer_free_mileage', true)->assertSet('km_included_per_day', 100)
            ->assertSee('Al giorno')->assertSee('Fisso per noleggio')
            ->call('saveDraft')->assertHasErrors(['free_mileage_eur'])
            ->set('free_mileage_eur', '0')->call('saveDraft')->assertHasErrors(['free_mileage_eur'])
            ->set('free_mileage_eur', '1.234')->set('free_mileage_unit', 'week')->call('saveDraft')
            ->assertHasErrors(['free_mileage_eur', 'free_mileage_unit'])
            ->set('free_mileage_eur', '15.05')->set('free_mileage_unit', 'day')->call('saveDraft')->assertHasNoErrors();
        $draft = VehiclePricelist::where('status', 'draft')->sole();
        $this->assertSame(['amount_cents' => 1505, 'unit' => 'day'], $draft->free_mileage_supplement);
        $this->assertNull(VehiclePricelist::where('status', 'active')->sole()->km_included_per_day);
        $form->set('free_mileage_unit', 'rental')->call('saveDraft')->assertHasNoErrors()->call('publish');
        $this->assertSame('rental', VehiclePricelist::forPublicRental()->sole()->free_mileage_supplement['unit']);
        $form->call('duplicateActiveToDraft')->assertSet('free_mileage_eur', '15.05')->assertSet('free_mileage_unit', 'rental')
            ->set('offer_free_mileage', false)->call('saveDraft')->assertHasNoErrors();
        $this->assertNull(VehiclePricelist::where('status', 'draft')->sole()->free_mileage_supplement);
    }

    public static function mileageChoices(): array
    {
        return [
            'one day standard' => [1, 'day', 'standard', 0],
            'one day free' => [1, 'day', 'libera', 1505],
            'three days daily' => [3, 'day', 'libera', 4515],
            'three days fixed' => [3, 'rental', 'libera', 1505],
            'monthly schedule' => [30, 'rental', 'libera', 1505],
        ];
    }

    #[DataProvider('mileageChoices')]
    public function test_mileage_selection_and_stripe_amount_are_frozen(int $days, string $unit, string $formula, int $charge): void
    {
        $this->car(['free_mileage_supplement' => ['amount_cents' => 1505, 'unit' => $unit]]);
        $page = $this->checkout(['return_at' => now()->addDays(2 + $days)->format('Y-m-d\T10:00')])
            ->assertSee('name="mileage_formula"', false)->assertSee('Dettaglio del prezzo');
        $this->assertSame('standard', $page->viewData('checkoutQuote')['mileage_selection']['formula']);
        $this->assertSame(10000 * $days, $page->viewData('checkoutQuote')['total_cents']);
        $total = 10000 * $days + $charge;
        $fee = intdiv($total + 5, 10);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, [
            'mileage_formula' => $formula, 'displayed_total_cents' => $total, 'mileage_amount_cents' => 1,
        ]))->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame($total, $booking->total_cents);
        $this->assertSame($total + $fee, $booking->customer_total_cents);
        $this->assertSame($fee, $booking->online_due_cents);
        Http::assertSent(fn ($request) => (int) $request['line_items'][0]['price_data']['unit_amount'] === $fee);
        $this->assertSame($days >= 30 ? null : $total, $booking->pickup_due_cents);
        $this->assertSame(50000, $booking->deposit_cents);
        $selection = $booking->quote_snapshot['mileage_selection'];
        $this->assertSame($charge, $selection['total_cents']);
        $this->assertSame($formula, $selection['formula']);
        $this->assertArrayNotHasKey('free_mileage_offer', $booking->quote_snapshot);
        $snapshot = RentalContractSnapshot::sole()->pricing_snapshot;
        $this->assertSame($selection, $snapshot['amd_rent_options']['mileage_selection']);
        $this->assertSame($charge ? null : 100, $snapshot['km_daily_limit']);
        $this->assertSame(2600, $snapshot['monthly_km_limit']);
        VehiclePricelist::sole()->update(['free_mileage_supplement' => null, 'extra_km_cents' => 99]);
        $pdf = view('pdfs.public-booking', ['booking' => $booking, 'car' => $booking->quote_snapshot])->render();
        $pdf = strip_tags($pdf);
        $this->assertStringContainsString('0,30 EUR/km', $pdf);
        if ($charge) {
            $this->assertStringContainsString('Supplemento Formula Libera', $pdf);
            $this->assertStringContainsString($unit === 'day' ? '15,05 € al giorno' : '15,05 € per noleggio', $pdf);
            $this->get($booking->confirmationUrl())->assertOk()->assertSee('nessun limite giornaliero')->assertSee('0,30 €/km');
        } else {
            $this->assertStringNotContainsString('Supplemento Formula Libera', $pdf);
        }
    }

    public function test_mileage_cannot_be_forged_omitted_or_repriced_after_opening_checkout(): void
    {
        $this->car();
        $store = route('public-cars.booking.store', 1);
        $plain = $this->checkout()->assertDontSee('name="mileage_formula"', false);
        $this->post($store, $this->form($plain, ['mileage_formula' => 'libera']))->assertSessionHasErrors('mileage_formula');
        VehiclePricelist::sole()->update(['free_mileage_supplement' => ['amount_cents' => 1500, 'unit' => 'day']]);
        $page = $this->checkout();
        $this->post($store, $this->form($page))->assertSessionHasErrors('mileage_formula');
        $this->post($store, $this->form($page, ['mileage_formula' => 'unknown']))->assertSessionHasErrors('mileage_formula');
        $this->post($store, $this->form($page, ['mileage_formula' => 'libera', 'displayed_total_cents' => 30000]))->assertSessionHasErrors('extras');
        $this->assertSame(34500, $this->checkout()->viewData('checkoutQuote')['total_cents']);
        VehiclePricelist::sole()->update(['free_mileage_supplement' => ['amount_cents' => 1500, 'unit' => 'rental']]);
        $this->post($store, $this->form($page, ['mileage_formula' => 'libera', 'displayed_total_cents' => 31500]))->assertSessionHasErrors('booking');
        VehiclePricelist::sole()->update(['km_included_per_day' => null]);
        $this->checkout()->assertDontSee('name="mileage_formula"', false)->assertSee('nessun limite giornaliero');
        $this->assertDatabaseCount('public_bookings', 0);
        Http::assertNothingSent();
    }

    public function test_mileage_is_separate_from_plus_age_and_vehicle_rate(): void
    {
        $this->car(['driver_age_supplements' => $this->ageRules(), 'free_mileage_supplement' => ['amount_cents' => 1500, 'unit' => 'day']]);
        $plus = AmdRentOption::create(['organization_id' => 1, 'kind' => 'plus', 'name' => 'AMD Plus', 'published' => true,
            'protection_type' => 'reduction', 'price_unit' => 'multiplier', 'price_multiplier_bps' => 18800]);
        $page = $this->checkout(['return_at' => '2026-09-11T10:00', 'driver_age_band' => 'age_18_21']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, [
            'mileage_formula' => 'libera', 'extras' => [$plus->id], 'displayed_total_cents' => 21300,
        ]))->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame(8800, $booking->quote_snapshot['selected_extras'][0]['total_cents']);
        $this->assertSame(2130, $booking->online_due_cents);
    }

    public function test_mileage_delivery_retains_the_original_rate_once_and_rejects_reselection(): void
    {
        $this->car(['free_mileage_supplement' => ['amount_cents' => 1500, 'unit' => 'day']]);
        \App\Models\Location::first()->update(['lat' => 41.12, 'lng' => 16.86]);
        $delivery = \App\Models\PublicDeliveryLocation::first();
        $delivery->update(['custom_delivery_enabled' => true, 'delivery_origin_location_id' => 1, 'delivery_radius_km' => 10, 'custom_delivery_fee_cents' => 3000]);
        $this->startSession();
        $point = app(\App\Services\Geocoding\PlaceSelection::class)->issue([['label' => 'Hotel dimostrativo, Bari', 'lat' => 41.12, 'lng' => 16.86]])[0];
        $page = $this->checkout(['place_id' => $delivery->public_pickup_place_id, 'request_delivery' => 1,
            'delivery_address' => $point['label'], 'delivery_place' => $point['token']]);
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['mileage_formula' => 'libera', 'displayed_total_cents' => 37500]))->assertStatus(303);
        $case = \App\Models\AmdRentEnquiry::sole();
        $this->assertSame(38500, DeliveryQuotes::proposedTotal($case->booking_context['car'], 4000));
        $case->update(['status' => 'quoted', 'delivery_fee_cents' => 4000, 'quote_expires_at' => '2026-09-09', 'revision' => 2]);
        VehiclePricelist::sole()->update(['free_mileage_supplement' => null, 'extra_km_cents' => 90]);
        $review = $this->post(\Illuminate\Support\Facades\URL::signedRoute('public-enquiries.accept', ['reference' => $case->reference]), ['accept_quote' => 1])
            ->assertOk()->assertDontSee('name="mileage_formula"', false)->assertSee('15,00 € al giorno');
        $this->assertSame(38500, $review->viewData('car')['total_cents']);
        $this->post(route('public-cars.booking.store', 1), $this->form($review, ['mileage_formula' => 'standard']))->assertSessionHasErrors('mileage_formula');
        $this->post(route('public-cars.booking.store', 1), $this->form($review))->assertStatus(303);
        $this->assertSame(3850, PublicBooking::sole()->online_due_cents);
        $this->assertSame(30, PublicBooking::sole()->quote_snapshot['extra_km_cents']);
    }

    public function test_company_data_is_escaped_in_confirmations_and_documents(): void
    {
        $this->car();
        $page = $this->checkout();
        $name = '<script>alert(1)</script>';
        $this->post(route('public-cars.booking.store', 1), $this->form($page, ['booking_customer_type' => 'company',
            'company_name' => $name, 'vat_number' => '01234567890']))->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->get($booking->confirmationUrl())->assertOk()->assertSee($name)->assertDontSee($name, false);
        $document = view('pdfs.public-booking', ['booking' => $booking, 'car' => $booking->quote_snapshot])->render();
        $this->assertStringContainsString(e($name), $document);
        $this->assertStringNotContainsString($name, $document);
    }
}
