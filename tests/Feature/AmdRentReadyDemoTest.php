<?php

namespace Tests\Feature;

use App\Domain\Rentals\PublicPickupDirectory;
use App\Models\{AmdRentOption, Organization, PublicDeliveryLocation, VehiclePricelist};
use App\Services\AmdRent\{DemoFleet, DemoReadyFleet, DriverAgePricing};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Tests\Support\PublicBookingTestCase;

class AmdRentReadyDemoTest extends PublicBookingTestCase
{
    private const NAME = 'DEMO Pronta Test';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('vat', 32)->nullable()->unique();
            $table->string('legal_name')->nullable();
        });
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('color')->nullable();
            $table->integer('mileage_current')->nullable();
            $table->text('notes')->nullable();
            $table->unique('plate');
            $table->unique('vin');
        });
        Schema::table('vehicle_pricelists', function (Blueprint $table) {
            $table->text('notes')->nullable();
            $table->integer('second_driver_daily_cents')->nullable();
            $table->integer('extra_km_cents')->nullable()->change();
            $table->integer('deposit_cents')->nullable()->change();
            $table->unique(['vehicle_id', 'renter_org_id', 'active_flag']);
        });
        Schema::table('locations', function (Blueprint $table) {
            $table->text('notes')->nullable();
            $table->string('province')->nullable();
            $table->string('postal_code')->nullable();
        });
        Schema::table('vehicle_assignments', function (Blueprint $table) {
            $table->text('notes')->nullable();
            $table->integer('mileage_start')->nullable();
        });
        config()->set('public_car_images', []);
        config()->set('public_cars.per_page', 60);
    }

    protected function tearDown(): void
    {
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        parent::tearDown();
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['organizations', 'users', 'locations', 'vehicles', 'vehicle_products', 'vehicle_pricelists',
            'vehicle_pricelist_seasons', 'vehicle_pricelist_tiers', 'vehicle_assignments', 'vehicle_states',
            'vehicle_blocks', 'customers', 'rentals', 'public_bookings', 'amd_rent_enquiries',
            'amd_rent_options', 'amd_rent_settings', 'public_rental_offers', 'public_delivery_locations',
            'public_pickup_places', 'media'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        return $rows;
    }

    private function arguments(array $extra = []): array
    {
        return ['renter' => [self::NAME], '--ready' => true] + $extra;
    }

    private function prepare(): Organization
    {
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        $this->assertSame([], $plan['errors']);
        $this->artisan('amd-rent:demo-fleet', $this->arguments([
            '--apply' => true, '--confirm' => $plan['fingerprint'],
        ]))->assertSuccessful();
        return Organization::where('name', self::NAME)->sole();
    }

    private function filters(string $band = 'age_27_plus'): array
    {
        return $this->period(['destination' => 'group:bari-port', 'driver_age_band' => $band]);
    }

    public function test_preview_does_not_create_the_profile_or_any_related_data_and_apply_requires_confirmation(): void
    {
        $before = $this->snapshot();
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        $this->assertSame([], $plan['errors']);
        $this->assertFalse($plan['already_prepared']);
        $this->assertNull($plan['renter']['id']);
        $this->assertSame(self::NAME, $plan['renter']['name']);
        $this->assertArrayHasKey('defaults', $plan);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $plan['fingerprint']);
        $this->artisan('amd-rent:demo-fleet', $this->arguments())->assertSuccessful();
        $this->artisan('amd-rent:demo-fleet', $this->arguments(['--apply' => true]))->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_ready_demo_has_ten_cars_per_explicit_category_complete_prices_and_three_bari_groups(): void
    {
        $demo = $this->prepare();
        $directory = getenv('ADM_ERA_DEMO_PREVIEW_DIR');
        if ($directory && ($resolved = realpath($directory)) && dirname($resolved) === realpath(sys_get_temp_dir())
            && str_starts_with(basename($resolved), 'amd-demo-ready-')) {
            file_put_contents($resolved.DIRECTORY_SEPARATOR.'search.html', $this->get(route('public-cars.index'))->assertOk()->getContent());
        }
        $this->assertSame('renter', $demo->type);
        $this->assertTrue($demo->is_active);
        $prices = VehiclePricelist::where('renter_org_id', $demo->id)->with('vehicle.product')->get();
        $this->assertCount(30, $prices);
        $this->assertDatabaseCount('vehicles', 30);
        $this->assertDatabaseCount('vehicle_products', 3);
        $this->assertDatabaseCount('amd_rent_options', 4);
        $groups = $prices->groupBy(fn ($price) => $price->vehicle->product->public_rental_category);
        $this->assertEqualsCanonicalizing(['standard', 'suv', 'luxury'], $groups->keys()->all());
        foreach (['standard', 'suv', 'luxury'] as $category) {
            $this->assertCount(10, $groups[$category]);
            $this->assertCount(1, $groups[$category]->pluck('vehicle.vehicle_product_id')->unique());
        }
        $this->assertCount(30, $prices->pluck('vehicle_id')->unique());
        $this->assertCount(30, $prices->pluck('vehicle.plate')->unique());
        foreach ($prices as $price) {
            $this->assertSame('active', $price->status);
            $this->assertTrue($price->active_flag);
            $this->assertSame('EUR', $price->currency);
            $this->assertGreaterThan(0, $price->base_daily_cents);
            $this->assertTrue(in_array($price->km_included_per_day, [100, null], true));
            $this->assertNotNull($price->extra_km_cents);
            $this->assertSame(DriverAgePricing::CURRENT, $price->driver_age_supplements['_public_age_policy']);
            $this->assertArrayNotHasKey('18_21', $price->driver_age_supplements);
            $this->assertArrayNotHasKey('over_21', $price->driver_age_supplements);
            $this->assertNull($price->vehicle->vin);
            $this->assertTrue($price->vehicle->is_active);
            $this->assertStringStartsWith(DemoFleet::marker($demo->id, 'vehicle', ''), $price->vehicle->notes);
        }
        $deliveries = PublicDeliveryLocation::where('organization_id', $demo->id)->with('place')->get();
        $this->assertCount(3, $deliveries);
        $this->assertEqualsCanonicalizing(array_keys(PublicPickupDirectory::BARI_GROUPS),
            $deliveries->map(fn ($delivery) => PublicPickupDirectory::groupForPlace($delivery->place))->all());
        foreach ($deliveries as $delivery) $this->assertTrue($delivery->is_active);
        foreach (array_keys(PublicPickupDirectory::BARI_GROUPS) as $group) {
            $this->get(route('public-cars.index', $this->period(['destination' => 'group:'.$group])))
                ->assertOk()->assertViewHas('results', fn ($cars) => $cars->total() === 30 && $cars->count() === 30
                    && collect($cars->items())->every(fn ($car) => $car['is_demo']));
        }
    }

    public function test_luxury_is_excluded_for_novices_in_all_three_age_bands(): void
    {
        $this->prepare();
        foreach (array_keys(\App\Services\AmdRent\DriverAgePricing::BANDS) as $band) {
            $page = $this->get(route('public-cars.index', array_replace($this->filters($band), ['novice_driver' => 1])))->assertOk();
            $this->assertSame(20, $page->viewData('results')->total());
            $categories = collect($page->viewData('results')->items())->groupBy('rental_category');
            $this->assertEqualsCanonicalizing(['standard', 'suv'], $categories->keys()->all());
            $this->assertCount(10, $categories['standard']);
            $this->assertCount(10, $categories['suv']);
        }
        $this->get(route('public-cars.index', $this->filters()))->assertOk()
            ->assertViewHas('results', fn ($cars) => $cars->total() === 30 && $cars->count() === 30);
    }

    public function test_repeated_application_preserves_manual_names_prices_and_disabled_plus(): void
    {
        $demo = $this->prepare();
        $price = VehiclePricelist::where('renter_org_id', $demo->id)->firstOrFail();
        $price->update(['name' => 'Listino modificato manualmente', 'base_daily_cents' => 12345]);
        AmdRentOption::where('organization_id', $demo->id)->where('kind', 'plus')->sole()
            ->update(['name' => 'Protezione rinominata', 'published' => false, 'is_available' => false]);
        AmdRentOption::where('organization_id', $demo->id)->where('kind', 'service')->firstOrFail()
            ->update(['name' => 'Accessorio rinominato', 'price_cents' => 777, 'is_available' => false]);
        $before = $this->snapshot();
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        $this->assertSame([], $plan['errors']);
        $this->assertTrue($plan['already_prepared']);
        $this->artisan('amd-rent:demo-fleet', $this->arguments())->assertSuccessful();
        $this->artisan('amd-rent:demo-fleet', $this->arguments([
            '--apply' => true, '--confirm' => $plan['fingerprint'],
        ]))->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_changed_profile_invalidates_the_previously_reviewed_fingerprint_without_writes(): void
    {
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        DB::table('organizations')->insert(['name' => self::NAME, 'type' => 'renter', 'is_active' => true]);
        $before = $this->snapshot();
        $this->artisan('amd-rent:demo-fleet', $this->arguments([
            '--apply' => true, '--confirm' => $plan['fingerprint'],
        ]))->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_manual_price_change_invalidates_the_fingerprint_of_an_already_prepared_demo(): void
    {
        $demo = $this->prepare();
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        $this->assertTrue($plan['already_prepared']);
        VehiclePricelist::where('renter_org_id', $demo->id)->firstOrFail()
            ->update(['base_daily_cents' => 13579]);
        $before = $this->snapshot();
        $this->artisan('amd-rent:demo-fleet', $this->arguments([
            '--apply' => true, '--confirm' => $plan['fingerprint'],
        ]))->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_real_profiles_and_mixed_demo_profiles_are_refused(): void
    {
        $before = $this->snapshot();
        $this->artisan('amd-rent:demo-fleet', ['renter' => ['Noleggiatore di prova'], '--ready' => true])->assertFailed();
        $this->assertSame($before, $this->snapshot());
        DB::table('organizations')->insert(['id' => 4, 'name' => self::NAME, 'type' => 'renter', 'is_active' => true]);
        DB::table('locations')->insert(['id' => 4, 'organization_id' => 4, 'name' => 'Sede artificiale preesistente', 'city' => 'Bari']);
        $this->offer(1, 4, vehicle: ['notes' => 'Auto operativa da conservare']);
        $before = $this->snapshot();
        $this->artisan('amd-rent:demo-fleet', $this->arguments())->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_existing_copied_demo_is_not_reclassified_or_adopted_as_a_ready_profile(): void
    {
        DB::table('organizations')->insert(['id' => 4, 'name' => self::NAME, 'type' => 'renter', 'is_active' => true]);
        DB::table('locations')->insert(['id' => 4, 'organization_id' => 4, 'name' => 'Sede artificiale preesistente', 'city' => 'Bari']);
        $this->offer(1, 4, vehicle: ['notes' => DemoFleet::marker(4, 'vehicle', 99)]);
        $before = $this->snapshot();
        $this->artisan('amd-rent:demo-fleet', $this->arguments())->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_operational_assignment_blocks_an_otherwise_empty_demo_profile(): void
    {
        DB::table('organizations')->insert(['id' => 4, 'name' => self::NAME, 'type' => 'renter', 'is_active' => true]);
        $this->offer(1, 1, vehicle: ['notes' => 'Auto operativa del proprietario originale']);
        DB::table('vehicle_assignments')->insert(['vehicle_id' => 1, 'renter_org_id' => 4,
            'start_at' => '2026-09-01 09:00:00', 'status' => 'active', 'notes' => 'Assegnazione operativa da conservare']);
        foreach (['vehicles' => 'admin_organization_id', 'vehicle_pricelists' => 'renter_org_id',
            'locations' => 'organization_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, 4)->count());
        }
        $before = $this->snapshot();
        $plan = app(DemoReadyFleet::class)->preview(self::NAME);
        $this->assertNotEmpty($plan['errors']);
        $this->assertFalse($plan['already_prepared']);
        $this->artisan('amd-rent:demo-fleet', $this->arguments([
            '--apply' => true, '--confirm' => $plan['fingerprint'],
        ]))->assertFailed();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, DB::table('vehicles')->where('id', 1)->value('admin_organization_id'));
        $this->assertDatabaseCount('vehicle_assignments', 1);
    }

    public function test_demo_shows_the_protections_and_extra_services_but_cannot_be_booked(): void
    {
        $demo = $this->prepare();
        $price = VehiclePricelist::where('renter_org_id', $demo->id)->firstOrFail();
        $filters = $this->period(['pickup_group' => 'bari-port']);
        $this->get(route('public-cars.show', ['pricelist' => $price->id] + $filters))->assertOk()
            ->assertSee('AMD Standard')->assertSee('AMD Plus')->assertSee('2.600 km mensili')
            ->assertDontSee('Prenota questa auto');
        $this->get(route('public-cars.booking.create', ['pricelist' => $price->id] + $filters))
            ->assertRedirect()->assertSessionHasErrors('booking');
        foreach (['customers', 'rentals', 'public_bookings', 'amd_rent_enquiries', 'media', 'users'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(2, AmdRentOption::where('organization_id', $demo->id)->where('kind', 'service')->count());
    }

    public function test_the_new_artificial_demo_does_not_copy_or_change_existing_operational_data(): void
    {
        $this->offer(1, 2, vehicle: ['notes' => 'Dati originali riservati']);
        DB::table('customers')->insert(['organization_id' => 2, 'name' => 'Cliente originale artificiale']);
        DB::table('rentals')->insert(['organization_id' => 2, 'vehicle_id' => 1, 'status' => 'reserved']);
        $before = $this->snapshot();
        $this->prepare();
        foreach ($before as $table => $rows) {
            foreach ($rows as $row) {
                $this->assertSame($row, (array) DB::table($table)->where('id', $row['id'])->first(), $table);
            }
        }
        foreach (['users', 'customers', 'rentals', 'public_bookings', 'amd_rent_enquiries', 'media',
            'vehicle_pricelist_seasons', 'vehicle_pricelist_tiers', 'public_rental_offers'] as $table) {
            $this->assertDatabaseCount($table, count($before[$table]));
        }
    }
}
