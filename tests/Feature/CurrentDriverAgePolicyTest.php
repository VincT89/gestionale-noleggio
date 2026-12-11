<?php

namespace Tests\Feature;

use App\Http\Requests\PublicBookingRequest;
use App\Livewire\Vehicles\Pricing;
use App\Models\{AmdRentEnquiry, Vehicle, VehiclePricelist, VehicleProduct};
use App\Services\AmdRent\DriverAgePricing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Crypt, DB, Schema, Validator};
use Livewire\Livewire;
use Tests\Support\PublicBookingTestCase;

class CurrentDriverAgePolicyTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!Schema::hasColumn('vehicle_products', 'public_rental_category')) {
            (require database_path('migrations/2026_12_04_120000_add_public_rental_category_to_vehicle_products_table.php'))->up();
        }
    }

    private function pricelist(?string $category = 'standard', array $supplements = []): VehiclePricelist
    {
        $product = VehicleProduct::create(['name' => 'Segmento di prova', 'public_rental_category' => $category]);
        $this->offer(price: ['driver_age_supplements' => $supplements], vehicle: ['vehicle_product_id' => $product->id]);

        return VehiclePricelist::findOrFail(1);
    }

    public function test_birthdays_at_pickup_define_current_and_historical_tariff_bands(): void
    {
        foreach ([['2009-09-11', 16, null], ['2008-09-10', 18, 'age_18_21'], ['2005-09-10', 21, 'age_18_21'],
            ['2004-09-10', 22, 'age_22_26'], ['2000-09-10', 26, 'age_22_26'], ['1999-09-10', 27, 'age_27_plus']] as [$birthdate, $age, $band]) {
            $this->assertSame($age, DriverAgePricing::ageAtPickup($birthdate, '2026-09-10T10:00'));
            $this->assertSame($band, DriverAgePricing::bandForAge($age));
        }
        $this->assertSame('age_24_plus', DriverAgePricing::bandForAge(24, DriverAgePricing::PREVIOUS));
        $this->assertSame('18_21', DriverAgePricing::bandForAge(18, DriverAgePricing::LEGACY));
    }

    public function test_the_declaration_controls_luxury_on_search_detail_and_direct_checkout(): void
    {
        $price = $this->pricelist('luxury');
        $this->assertSame('novice_luxury', DriverAgePricing::eligibility($price, true)['reason']);
        $this->assertFalse(DriverAgePricing::eligibility($price, null)['eligible']);
        foreach (array_keys(DriverAgePricing::BANDS) as $band) {
            $novice = $this->period(['driver_age_band' => $band, 'novice_driver' => 1]);
            $this->get(route('public-cars.index', $novice))->assertOk()->assertViewHas('results', fn ($cars) => $cars->total() === 0);
            foreach (['public-cars.show', 'public-cars.booking.create'] as $entry) {
                $this->get(route($entry, ['pricelist' => $price->id] + $novice))->assertOk()->assertViewMissing('checkoutToken')
                    ->assertSee('La disponibilità è cambiata');
            }
            $eligible = $this->period(['driver_age_band' => $band, 'novice_driver' => 0]);
            $this->get(route('public-cars.booking.create', ['pricelist' => $price->id] + $eligible))->assertOk()->assertViewHas('checkoutToken');
        }
        $missing = $this->period();
        unset($missing['novice_driver']);
        $this->get(route('public-cars.index', $missing))->assertSessionHasErrors('novice_driver');
    }

    public function test_unclassified_segment_has_no_assumed_age_or_booking_eligibility(): void
    {
        $price = $this->pricelist(null);
        $this->assertSame(['eligible' => false, 'reason' => 'category_missing'], DriverAgePricing::eligibility($price));
    }

    public function test_legacy_supplements_need_explicit_admin_review_for_new_bookings(): void
    {
        $price = $this->pricelist(supplements: ['over_21' => ['amount_cents' => 999, 'unit' => 'day']]);
        $this->assertTrue(DriverAgePricing::requiresTariffReview($price));
        $this->assertSame('age_pricing_review', DriverAgePricing::eligibility($price, false)['reason']);
    }

    public function test_only_the_new_confirmed_band_is_charged_and_legacy_rules_remain_untouched(): void
    {
        $settings = ['18_21' => ['amount_cents' => 9000, 'unit' => 'day'],
            'age_18_21' => ['amount_cents' => 1250, 'unit' => 'day'], '_public_age_policy' => DriverAgePricing::CURRENT];
        $price = $this->pricelist(supplements: $settings);
        $car = app(DriverAgePricing::class)->apply(['total_cents' => 10000, 'days' => 3], $price, 'age_18_21', true);
        $this->assertSame(13750, $car['total_cents']);
        $this->assertSame(3750, $car['driver_age']['total_cents']);
        $this->assertSame(10000, $car['vehicle_rental_total_cents']);
        $this->assertSame(DriverAgePricing::CURRENT, $car['driver_age_policy']);
        $this->assertSame($settings, $price->fresh()->driver_age_supplements);
    }

    public function test_admin_can_explicitly_confirm_no_new_age_supplement_without_deleting_old_rules(): void
    {
        $settings = ['over_21' => ['amount_cents' => 500, 'unit' => 'rental'], '_public_age_policy' => DriverAgePricing::CURRENT];
        $price = $this->pricelist(supplements: $settings);
        $this->assertFalse(DriverAgePricing::requiresTariffReview($price));
        $car = app(DriverAgePricing::class)->apply(['total_cents' => 10000, 'days' => 3], $price, 'age_27_plus', false);
        $this->assertSame(0, $car['driver_age']['total_cents']);
        $this->assertSame(10000, $car['total_cents']);
    }

    public function test_explicit_legacy_delivery_keeps_its_age_price_and_labels(): void
    {
        $price = $this->pricelist(null, ['18_21' => ['amount_cents' => 500, 'unit' => 'day']]);
        $car = app(DriverAgePricing::class)->apply(['total_cents' => 10000, 'days' => 3, 'driver_age_policy' => DriverAgePricing::LEGACY], $price, '18_21');
        $this->assertSame(11500, $car['total_cents']);
        $this->assertSame('Da 18 a 21 anni compresi', $car['driver_age']['label']);
        $current = ['total_cents' => 20000, 'minimum_driver_age' => 24, 'rental_category' => 'luxury', 'driver_age' => ['total_cents' => 0]];
        $kept = DriverAgePricing::retainAgreed($current, $car);
        $this->assertSame(DriverAgePricing::LEGACY, $kept['driver_age_policy']);
        $this->assertArrayNotHasKey('minimum_driver_age', $kept);
    }

    private function ageValidator(string $birthdate, string $band, ?string $token = null)
    {
        $data = $this->period() + $this->bookingDetailsFixture();
        $data = array_replace($data, ['first_name' => 'Cliente', 'last_name' => 'Di Prova', 'email' => 'eta@example.test',
            'phone' => '+390800000000', 'birthdate' => $birthdate, 'driver_age_band' => $band,
            'checkout_token' => $token ?? 'not-a-server-checkout', 'accept_summary' => 1]);
        $request = PublicBookingRequest::create(route('public-cars.booking.store', 1), 'POST', $data);
        $request->setContainer($this->app)->setRedirector($this->app['redirect']);
        $request->setLaravelSession($this->app['session.store']);
        $route = clone $this->app['router']->getRoutes()->getByName('public-cars.booking.store');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $validator = Validator::make($request->all(), $request->rules(), $request->messages());
        $request->withValidator($validator);

        return $validator;
    }

    public function test_birthdate_checks_tariff_and_allows_luxury_below_twenty_four(): void
    {
        $this->pricelist('luxury');
        $this->assertTrue($this->ageValidator('2004-01-01', 'age_27_plus')->errors()->has('driver_age_band'));
        $this->assertFalse($this->ageValidator('2004-01-01', 'age_22_26')->fails());
        $this->assertFalse($this->ageValidator('2002-09-10', 'age_22_26')->fails());
    }

    public function test_new_checkout_cannot_inject_a_legacy_age_band_or_book_under_eighteen(): void
    {
        $this->pricelist();
        $this->assertTrue($this->ageValidator('2008-09-10', '18_21')->errors()->has('driver_age_band'));
        $this->assertTrue($this->ageValidator('2008-09-11', 'age_18_21')->errors()->has('birthdate'));
    }

    public function test_only_a_valid_server_checkout_for_a_legacy_delivery_can_use_old_bands(): void
    {
        $this->pricelist(null);
        $case = AmdRentEnquiry::create(['reference' => 'ETA-LEGACY', 'type' => 'delivery', 'customer_name' => 'Cliente di prova',
            'email' => 'eta@example.test', 'phone' => '+390800000000',
            'booking_context' => ['pricelist' => 1, 'car' => ['driver_age' => ['band' => '18_21']]]]);
        $this->app['session.store']->put('public_booking_checkouts.age-test-nonce', ['issued' => true]);
        $token = Crypt::encryptString(json_encode(['source' => 'pricelist', 'pricelist' => 1, 'preview' => false,
            'nonce' => 'age-test-nonce', 'delivery_request_id' => $case->id], JSON_THROW_ON_ERROR));
        $this->assertFalse($this->ageValidator('2008-09-10', '18_21', $token)->fails());
        $case->update(['booking_context' => ['pricelist' => 1, 'car' => ['driver_age_policy' => DriverAgePricing::CURRENT]]]);
        $this->assertTrue($this->ageValidator('2008-09-10', '18_21', $token)->errors()->has('driver_age_band'));
    }

    public function test_admin_sets_category_and_invalid_values_are_rejected_without_guessing(): void
    {
        $this->actingAs($this->publisher());
        $this->post(route('fleet-products.store'), ['name' => 'Panda', 'public_rental_category' => 'standard'])->assertRedirect();
        $product = VehicleProduct::sole();
        $this->assertSame('standard', $product->public_rental_category);
        $this->get(route('fleet-products.edit', $product))->assertOk()->assertSee('Categoria per le prenotazioni AMD Rent');
        $this->put(route('fleet-products.update', $product), ['name' => 'Panda', 'public_rental_category' => 'invented'])->assertSessionHasErrors('public_rental_category');
        $this->assertSame('standard', $product->fresh()->public_rental_category);
        $this->actingAs($this->publisher(2, 'renter'))->put(route('fleet-products.update', $product), ['name' => 'Panda', 'public_rental_category' => 'luxury'])->assertRedirect();
        $this->assertSame('standard', $product->fresh()->public_rental_category);
    }

    public function test_previous_delivery_uses_its_agreed_minimum_and_missing_terms_require_verification(): void
    {
        $this->pricelist('luxury');
        $case = AmdRentEnquiry::create(['reference' => 'ETA-CURRENT', 'type' => 'delivery', 'customer_name' => 'Cliente di prova',
            'email' => 'eta@example.test', 'phone' => '+390800000000', 'booking_context' => ['pricelist' => 1,
                'car' => ['driver_age_policy' => DriverAgePricing::PREVIOUS, 'minimum_driver_age' => 21]]]);
        $this->app['session.store']->put('public_booking_checkouts.age-current-nonce', ['issued' => true]);
        $token = Crypt::encryptString(json_encode(['source' => 'pricelist', 'pricelist' => 1, 'preview' => false,
            'nonce' => 'age-current-nonce', 'delivery_request_id' => $case->id], JSON_THROW_ON_ERROR));
        $this->assertFalse($this->ageValidator('2005-09-10', 'age_21', $token)->fails());
        $case->update(['booking_context' => ['pricelist' => 1, 'car' => ['driver_age_policy' => DriverAgePricing::PREVIOUS]]]);
        $this->assertTrue($this->ageValidator('2005-09-10', 'age_21', $token)->errors()->has('birthdate'));
    }

    public function test_admin_reviews_new_bands_on_a_draft_while_preserving_the_historical_rules(): void
    {
        $this->preparePricing();
        $legacy = ['18_21' => ['amount_cents' => 500, 'unit' => 'day']];
        $this->pricelist(supplements: $legacy);
        $this->actingAs($this->publisher());
        Livewire::test(Pricing::class, ['vehicle' => Vehicle::first()])->call('duplicateActiveToDraft')
            ->assertSee('Controlla i supplementi delle nuove fasce')
            ->set('driver_age_rules.age_18_21.enabled', true)->set('driver_age_rules.age_18_21.amount', '12.50')
            ->set('driver_age_rules.age_18_21.unit', 'day')->call('saveDraft')->assertHasNoErrors();
        $rules = VehiclePricelist::where('status', 'draft')->sole()->driver_age_supplements;
        $this->assertSame($legacy['18_21'], $rules['18_21']);
        $this->assertSame(['amount_cents' => 1250, 'unit' => 'day'], $rules['age_18_21']);
        $this->assertSame(DriverAgePricing::CURRENT, $rules['_public_age_policy']);
    }

    private function preparePricing(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', static fn ($value, ...$choices) => (($index = array_search($value, $choices, true)) === false ? 0 : $index + 1));
        DB::connection()->getPdo()->sqliteCreateFunction('IF', static fn ($condition, $yes, $no) => $condition ? $yes : $no);
        Schema::table('vehicle_pricelists', function (Blueprint $table) {
            $table->string('notes')->nullable(); $table->unsignedInteger('second_driver_daily_cents')->nullable();
        });
    }
}
