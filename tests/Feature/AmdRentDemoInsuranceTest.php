<?php

namespace Tests\Feature;

use App\Models\AmdRentOption;
use App\Services\AmdRent\DemoFleet;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\Support\PublicBookingTestCase;

class AmdRentDemoInsuranceTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Schema::table('vehicles', fn (Blueprint $table) => $table->text('notes')->nullable());
        Schema::table('vehicle_pricelists', fn (Blueprint $table) => $table->string('notes')->nullable());
        DB::table('organizations')->where('id', 2)->update(['name' => 'DEMO AMD Rent']);
        $this->offer(1, 2, price: ['driver_age_supplements' => [
            '_public_age_policy' => \App\Services\AmdRent\DriverAgePricing::CURRENT,
            'age_18_21' => ['amount_cents' => 1000, 'unit' => 'day'],
            'age_22_26' => ['amount_cents' => 0, 'unit' => 'rental'],
            'age_27_plus' => ['amount_cents' => 0, 'unit' => 'rental'],
        ]], vehicle: ['make' => 'Fiat', 'model' => 'Panda dimostrativa', 'notes' => DemoFleet::marker(2, 'vehicle', 10)]);
        $this->offer(2);
        DB::table('vehicle_assignments')->insert(['vehicle_id' => 1, 'renter_org_id' => 2, 'start_at' => '2026-01-01']);
    }

    public function test_inventory_is_read_only_and_apply_is_idempotent_without_changing_originals(): void
    {
        $vehicle = DB::table('vehicles')->where('id', 2)->first();
        $price = DB::table('vehicle_pricelists')->where('id', 2)->first();
        $this->artisan('amd-rent:demo-insurance')->expectsOutputToContain('Solo lettura')->assertSuccessful();
        $this->assertDatabaseCount('amd_rent_options', 0);
        $this->seedProtections();
        $this->assertDatabaseCount('amd_rent_options', 4);
        $plus = AmdRentOption::where('kind', 'plus')->sole();
        $plus->update(['description' => 'Modifica manuale da conservare', 'published' => false]);
        $this->seedProtections();
        $this->assertDatabaseCount('amd_rent_options', 4);
        $this->assertSame('Modifica manuale da conservare', $plus->fresh()->description);
        $this->assertFalse($plus->fresh()->published);
        $this->assertEquals($vehicle, DB::table('vehicles')->where('id', 2)->first());
        $this->assertEquals($price, DB::table('vehicle_pricelists')->where('id', 2)->first());
    }

    public function test_command_refuses_real_or_mixed_fleets_and_requires_an_explicit_target(): void
    {
        $this->artisan('amd-rent:demo-insurance', ['--apply' => true])->assertFailed();
        $this->artisan('amd-rent:demo-insurance', ['renter' => '1', '--apply' => true])->assertFailed();
        $this->offer(3, 2);
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--apply' => true])->assertFailed();
        $this->assertDatabaseCount('amd_rent_options', 0);
    }

    public function test_demo_details_show_real_options_markup_without_enabling_checkout(): void
    {
        $this->seedProtections();
        $filters = array_replace($this->demoPeriod(), ['driver_age_band' => 'age_18_21']);
        $page = $this->get(route('public-cars.show', ['pricelist' => 1] + $filters))->assertOk()->assertSee('AMD Standard')
            ->assertSee('AMD Plus')->assertSee('+88,00 € per il noleggio')->assertSee('1.500,00 €')
            ->assertSee('166,67 €')->assertSee('Franchigia azzerata')->assertSee('Catene da neve — demo')->assertSee('Seggiolino — demo')
            ->assertDontSee('Prenota questa auto');
        $this->assertSame(1, $page->viewData('car')['days']);
        $this->assertSame(10000, $page->viewData('car')['vehicle_rental_total_cents']);
        $this->assertSame(11000, $page->viewData('car')['total_cents']);
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $catalog = collect($page->viewData('bookingOptions')['extras'])->keyBy('id');
        $plus = AmdRentOption::where('kind', 'plus')->sole();
        $chains = AmdRentOption::where('name', 'Catene da neve — demo')->sole();
        $seat = AmdRentOption::where('name', 'Seggiolino — demo')->sole();
        foreach ([$plus->id => 8800, $chains->id => 1000, $seat->id => 500] as $id => $expectedCents) {
            $input = $document->getElementById('booking-extra-'.$id);
            $this->assertNotNull($input);
            $this->assertFalse($input->hasAttribute('disabled'));
            $this->assertFalse($input->hasAttribute('checked'));
            $this->assertSame($expectedCents, $catalog[$id]['total_cents']);
            $this->assertSame((string) $expectedCents, $input->getAttribute('data-extra-price'));
        }
        $this->assertSame(0, (new \DOMXPath($document))->query('//form[translate(@method,"POST","post")="post"]//*[@data-extra-price]')->length);
        $this->get(route('public-cars.booking.create', ['pricelist' => 1] + $filters))
            ->assertRedirect()->assertSessionHasErrors('booking');
        $this->assertDatabaseCount('public_bookings', 0);
        $this->assertDatabaseCount('amd_rent_enquiries', 0);
        $this->assertDatabaseCount('rentals', 0);
    }

    public function test_real_vehicle_details_keep_the_existing_booking_flow(): void
    {
        $this->seedProtections();
        $this->get(route('public-cars.show', ['pricelist' => 2] + $this->demoPeriod()))->assertOk()
            ->assertSee('Prenota questa auto')->assertDontSee('Anteprima delle protezioni');
        $this->get(route('public-cars.booking.create', ['pricelist' => 2] + $this->demoPeriod()))->assertOk()
            ->assertSee('AMD Standard')->assertDontSee('AMD Plus');
    }

    protected function seedProtections(): void
    {
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--min-cars' => '1', '--apply' => true])->assertSuccessful();
    }

    public function test_demo_fleet_is_completed_once_and_every_demo_vehicle_is_visible(): void
    {
        $product = \App\Models\VehicleProduct::create(['name' => 'Citycar dimostrativa', 'public_rental_category' => 'standard']);
        DB::table('vehicles')->where('id', 1)->update(['vehicle_product_id' => $product->id]);
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--apply' => true])->assertSuccessful();
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('vehicles', 4);
        $this->assertDatabaseCount('vehicle_pricelists', 4);
        $this->assertDatabaseCount('amd_rent_options', 4);
        $this->get(route('public-cars.index', $this->demoPeriod()))->assertOk()
            ->assertViewHas('results', fn ($cars) => collect($cars->items())->where('is_demo', true)->count() === 3);
    }

    protected function demoPeriod(): array
    {
        return $this->period(['return_at' => '2026-09-11T10:00']);
    }

    protected function demoDetail(): \Illuminate\Testing\TestResponse
    {
        return $this->get(route('public-cars.show', ['pricelist' => 1] + $this->demoPeriod()));
    }

    public function test_fifty_existing_demo_cars_receive_the_new_settings_without_creating_more_cars(): void
    {
        for ($id = 3; $id <= 51; $id++) {
            $this->offer($id, 2, vehicle: ['notes' => DemoFleet::marker(2, 'vehicle', $id + 100)]);
        }
        $pricesBefore = DB::table('vehicle_pricelists')->orderBy('id')->get(['id', 'base_daily_cents', 'km_included_per_day', 'extra_km_cents', 'deposit_cents'])->toJson();
        $this->seedProtections();
        $this->assertDatabaseCount('vehicles', 51);
        $this->assertDatabaseCount('vehicle_pricelists', 51);
        $this->assertSame(50, \App\Models\VehiclePricelist::where('renter_org_id', 2)->whereNotNull('driver_age_supplements')->count());
        $this->assertSame($pricesBefore, DB::table('vehicle_pricelists')->orderBy('id')->get(['id', 'base_daily_cents', 'km_included_per_day', 'extra_km_cents', 'deposit_cents'])->toJson());
        $this->get(route('public-cars.show', array_replace(['pricelist' => 1] + $this->demoPeriod(), ['driver_age_band' => 'age_18_21'])))->assertOk()
            ->assertSee('1.500,00 €')->assertSee('Franchigia azzerata')->assertSee('10,00 €')->assertSee('Catene da neve — demo')->assertSee('Seggiolino — demo');
    }

    public function test_earlier_untouched_demo_standard_receives_kasko_once(): void
    {
        foreach (['standard' => ['rca' => 150000], 'plus' => ['rca' => 50000]] as $kind => $coverage) {
            AmdRentOption::create(['organization_id' => 2, 'kind' => $kind, 'name' => $kind, 'published' => true,
                'coverage' => $coverage, 'description' => 'Esempio dimostrativo di coperture e franchigie. Non è un’offerta assicurativa.']);
        }
        $this->seedProtections();
        $standard = AmdRentOption::where('kind', 'standard')->sole();
        $plus = AmdRentOption::where('kind', 'plus')->sole();
        $this->assertSame(['rca' => 150000, 'kasko' => null], $standard->coverage);
        $this->assertNull($standard->franchise_multipliers);
        $this->assertSame(['rca' => 50000], $plus->coverage);
        $this->seedProtections();
        $this->assertSame(2, $standard->fresh()->revision);
        $this->assertSame(1, $plus->fresh()->revision);
    }

    public function test_manual_settings_and_later_disabled_supplements_are_preserved(): void
    {
        $price = \App\Models\VehiclePricelist::findOrFail(1);
        $rules = ['18_21' => ['amount_cents' => 2750, 'unit' => 'rental']];
        $price->update(['driver_age_supplements' => $rules]);
        DB::table('vehicles')->where('id', 1)->update(['insurance_kasko_cents' => 0]);
        $this->seedProtections();
        $this->assertSame($rules, $price->fresh()->driver_age_supplements);
        $this->assertSame(0, (int) DB::table('vehicles')->where('id', 1)->value('insurance_kasko_cents'));
        $price->update(['driver_age_supplements' => null]);
        $service = AmdRentOption::where('name', 'Seggiolino — demo')->sole();
        $service->update(['is_available' => false, 'price_cents' => 735]);
        $this->seedProtections();
        $this->assertNull($price->fresh()->driver_age_supplements);
        $this->assertFalse($service->fresh()->is_available);
        $this->assertSame(735, $service->fresh()->price_cents);
        $this->assertDatabaseCount('amd_rent_options', 4);
    }

    public function test_new_demo_age_settings_use_current_explicit_brackets(): void
    {
        $price = \App\Models\VehiclePricelist::findOrFail(1);
        $price->update(['driver_age_supplements' => null, 'version' => 1]);
        $this->seedProtections();
        $settings = $price->fresh()->driver_age_supplements;
        $this->assertSame(\App\Services\AmdRent\DriverAgePricing::CURRENT, $settings['_public_age_policy']);
        $this->assertSame(['amount_cents' => 1000, 'unit' => 'day'], $settings['age_18_21']);
        $this->assertSame(['amount_cents' => 0, 'unit' => 'rental'], $settings['age_22_26']);
        $this->assertSame(['amount_cents' => 0, 'unit' => 'rental'], $settings['age_27_plus']);
        $this->assertArrayNotHasKey('18_21', $settings);
        $this->assertArrayNotHasKey('over_21', $settings);
    }

    public function test_new_copies_use_new_age_examples_without_converting_the_source_or_guessing_its_category(): void
    {
        $price = \App\Models\VehiclePricelist::findOrFail(1);
        $legacy = ['18_21' => ['amount_cents' => 2750, 'unit' => 'rental']];
        $price->update(['driver_age_supplements' => $legacy]);
        $price->vehicle->product->update(['public_rental_category' => null]);
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--apply' => true])->assertSuccessful();
        $this->assertSame($legacy, $price->fresh()->driver_age_supplements);
        $copies = \App\Models\VehiclePricelist::where('renter_org_id', 2)->whereKeyNot(1)->with('vehicle.product')->get();
        $this->assertCount(2, $copies);
        foreach ($copies as $copy) {
            $this->assertSame(\App\Services\AmdRent\DriverAgePricing::CURRENT, $copy->driver_age_supplements['_public_age_policy']);
            $this->assertArrayNotHasKey('18_21', $copy->driver_age_supplements);
            $this->assertNull($copy->vehicle->product->public_rental_category);
        }
    }

    public function test_missing_checkout_migration_stops_before_any_data_is_written(): void
    {
        (require database_path('migrations/2026_11_26_120000_add_public_checkout_settings.php'))->down();
        $this->artisan('amd-rent:demo-insurance', ['renter' => '2', '--apply' => true])->assertFailed();
        $this->assertDatabaseCount('amd_rent_options', 0);
        $this->assertDatabaseCount('vehicles', 2);
    }
}
