<?php

namespace Tests\Feature;

use App\Domain\Fees\AdminFeeResolver;
use App\Models\{AmdRentEnquiry, AmdRentOption, Customer, Location, PublicBooking, PublicDeliveryLocation, Vehicle, VehicleProduct};
use App\Services\AmdRent\{BookingPayments, DeliveryQuotes};
use App\Services\Contracts\GenerateRentalContract;
use App\Services\Geocoding\PlaceSelection;
use Illuminate\Support\Facades\{DB, Http, Storage, URL, View};
use Illuminate\Testing\TestResponse;
use Tests\Support\PublicBookingTestCase;

class AmdRentOptionsTest extends PublicBookingTestCase
{
    public function test_a_renter_cannot_access_or_publish_platform_options(): void
    {
        $this->actingAs($this->publisher(2, 'renter'));
        $this->get(route('amd-rent.options.index'))->assertForbidden();
        $this->get(route('amd-rent.options.create', [2, 'standard']))->assertForbidden();
        $this->post(route('amd-rent.options.store', [2, 'plus']), ['scope' => 'all'])->assertForbidden();
        $this->assertDatabaseCount('amd_rent_options', 0);
    }

    public function test_admin_can_prepare_and_publish_plus_for_the_correct_renter_and_group(): void
    {
        $product = VehicleProduct::create(['name' => 'Panda dimostrativa', 'public_rental_category' => 'standard']);
        $this->offer(1, 2, vehicle: ['vehicle_product_id' => $product->id]);
        $this->offer(2, 3);
        $store = route('amd-rent.options.store', [2, 'plus']);
        $this->actingAs($this->publisher());
        $this->get(route('amd-rent.options.create', [2, 'plus']))->assertOk()
            ->assertSee('Panda dimostrativa')->assertDontSee('TESTPLATE2')
            ->assertSee('value="multiplier" selected', false)->assertSee('value="1.88"', false)
            ->assertDontSee('name="description"', false)->assertDontSee('name="exclusions"', false);
        $this->post($store, ['scope' => 'vehicle:2'])->assertSessionHasErrors('scope');
        $this->post($store, ['scope' => 'product:'.$product->id, 'description' => 'Testo da un vecchio modulo',
            'exclusions' => 'Esclusioni da un vecchio modulo'])->assertRedirect()->assertSessionHasNoErrors();
        $draft = AmdRentOption::sole();
        $this->assertFalse($draft->published);
        $this->assertNull($draft->price_cents);
        $this->assertNull($draft->description);
        $this->assertNull($draft->exclusions);
        $legacyTerms = ['description' => 'Condizioni dimostrative storiche', 'exclusions' => 'Esclusioni dimostrative storiche'];
        $draft->update($legacyTerms);
        $edit = route('amd-rent.options.edit', $draft);
        $update = route('amd-rent.options.update', $draft);
        $this->get($edit)->assertOk()->assertSee('Bozza')
            ->assertSee('value="multiplier" selected', false)->assertSee('value="1.88"', false)
            ->assertDontSee($legacyTerms['description'])->assertDontSee($legacyTerms['exclusions']);

        $fields = ['scope' => 'product:'.$product->id, 'revision' => 1, 'published' => 1];
        $this->put($update, $fields)->assertSessionHasErrors(['protection_type', 'price', 'price_unit']);
        $this->put($update, $fields + ['protection_type' => 'policy'])
            ->assertSessionHasErrors('protection_type');
        $configuration = $fields + ['protection_type' => 'reduction', 'price' => '10.50', 'price_unit' => 'day', 'depositable' => 1];
        $this->put($update, $configuration)->assertRedirect()->assertSessionHasNoErrors();
        $draft->refresh();
        $this->assertTrue($draft->published);
        $this->assertSame(1050, $draft->price_cents);
        $this->assertSame($legacyTerms, $draft->only(['description', 'exclusions']));
        $this->assertArrayNotHasKey('rca', $draft->coverage ?? []);
        $this->get($edit)->assertOk()->assertSee('value="day" selected', false)->assertSee('value="10.5"', false)
            ->assertDontSee('value="multiplier" selected', false);
        $this->put($update, $configuration)->assertConflict();
        $this->post($store, ['scope' => 'product:'.$product->id])->assertSessionHasErrors('scope');
    }

    public function test_plus_multiplier_field_is_prefilled_without_overriding_saved_prices(): void
    {
        $draft = $this->option('plus', ['published' => false]);
        $edit = route('amd-rent.options.edit', $draft);
        $this->actingAs($this->publisher());

        foreach ([
            ['multiplier', null, null, '1.88'],
            ['day', 1050, null, '1.88'],
            ['multiplier', null, 22500, '2.25'],
        ] as [$unit, $price, $multiplier, $expected]) {
            $draft->update(['price_unit' => $unit, 'price_cents' => $price, 'price_multiplier_bps' => $multiplier]);
            $page = $this->get($edit)->assertOk()->assertSee('value="'.$unit.'" selected', false);
            $document = new \DOMDocument();
            $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $this->assertSame($expected, $document->getElementById('option-price-multiplier')?->getAttribute('value'));
        }
    }

    public function test_renter_configuration_lists_each_kind_with_its_own_pages(): void
    {
        $this->actingAs($this->publisher());
        $this->option('standard');
        $this->option('plus');
        foreach (range(1, 11) as $number) {
            $this->option('service', ['name' => sprintf('Servizio prova %02d', $number)]);
        }
        $this->option('service', ['organization_id' => 2, 'name' => 'Seggiolino esclusivo della seconda agenzia']);
        $url = route('amd-rent.options.index', ['organization_id' => 1]);
        $this->get($url)->assertOk()->assertSeeInOrder(['Aggiungi Protezione standard', 'Aggiungi AMD Plus', 'Aggiungi Servizio extra'])
            ->assertSee('Servizio prova 01')->assertDontSee('Servizio prova 11')->assertDontSee('Seggiolino esclusivo della seconda agenzia')
            ->assertSee('service_page=2');
        $this->get($url.'&service_page=2')->assertOk()->assertSee('Servizio prova 11')->assertDontSee('Servizio prova 01')
            ->assertSee('Inclusa nel noleggio');
    }

    public function test_specific_terms_links_are_retired_for_new_offers_and_edits(): void
    {
        $this->offer();
        $oldLink = 'https://example.test/condizioni-specifiche';
        $option = $this->option('service', ['name' => 'Seggiolino', 'terms_url' => $oldLink, 'exclusions' => 'Limiti del servizio di prova']);
        $this->option('standard', ['terms_url' => $oldLink, 'description' => 'Descrizione della protezione standard di prova']);

        $this->actingAs($this->publisher());
        $this->get(route('amd-rent.options.edit', $option))->assertOk()->assertDontSee('name="terms_url"', false);
        $checkout = $this->checkout()->assertOk()->assertSee('Seggiolino')->assertDontSee($oldLink)
            ->assertSee('Limiti del servizio di prova')->assertSee('Descrizione della protezione standard di prova');
        $catalog = $checkout->viewData('bookingOptions');
        $this->assertNull($catalog['standard_protection']['terms_url']);
        $this->assertNull($catalog['extras'][0]['terms_url']);
        $this->put(route('amd-rent.options.update', $option), ['scope' => 'all', 'revision' => $option->fresh()->revision,
            'name' => 'Seggiolino', 'terms_url' => 'https://example.test/nuovo'])->assertSessionHasNoErrors();
        $this->assertSame($oldLink, $option->fresh()->terms_url);
    }

    public function test_protection_preview_contains_only_the_renters_eligible_vehicles_and_their_franchises(): void
    {
        $group = VehicleProduct::create(['name' => 'Gruppo prova anteprima']);
        $member = ['vehicle_product_id' => $group->id];
        $this->offer(1, 2, vehicle: $member + ['insurance_rca_cents' => 50000, 'insurance_furto_cents' => 0]);
        $this->offer(2, 2, price: ['status' => 'draft'], vehicle: $member + ['insurance_rca_cents' => 75000]);
        $this->offer(3, 3, vehicle: $member + ['insurance_rca_cents' => 100000]);
        $this->offer(4, 2, vehicle: $member + ['is_active' => false]);

        $this->actingAs($this->publisher());
        $form = $this->get(route('amd-rent.options.create', [2, 'standard']))->assertOk()
            ->assertSee('Veicolo di anteprima')->assertDontSee('TESTPLATE3')->assertDontSee('TESTPLATE4')
            ->assertDontSee('PRIVATE-VIN-1');
        $vehicles = $form->viewData('previewVehicles');
        $this->assertSame(['1', '2'], array_column($vehicles, 'id'));
        $this->assertSame('product:'.$group->id, $vehicles[0]['group']);
        $this->assertSame(['rca' => '50000', 'kasko' => null, 'furto_incendio' => '0', 'cristalli' => null], $vehicles[0]['franchises']);
        $this->assertSame(['rca' => '75000', 'kasko' => null, 'furto_incendio' => null, 'cristalli' => null], $vehicles[1]['franchises']);
    }

    public function test_checkout_resolves_the_actual_vehicles_franchise_group_and_supplier(): void
    {
        $product = VehicleProduct::create(['name' => 'Panda dimostrativa', 'public_rental_category' => 'standard']);
        $this->offer(1, vehicle: ['vehicle_product_id' => $product->id, 'insurance_kasko_cents' => 130000]);
        $this->offer(2, 2, vehicle: ['vehicle_product_id' => $product->id, 'insurance_kasko_cents' => 100000]);
        DB::table('vehicle_assignments')->insert(['vehicle_id' => 2, 'renter_org_id' => 2, 'start_at' => '2026-01-01']);
        $this->option('standard', ['coverage' => ['kasko' => null]]);
        $this->option('plus', ['published' => false, 'description' => 'Condizioni in bozza']);
        $one = $this->option('service', ['name' => 'Servizio per tutto il gruppo', 'vehicle_product_id' => $product->id]);
        $two = $this->option('service', ['name' => 'Servizio riservato al veicolo due', 'organization_id' => 2, 'vehicle_id' => 2]);
        $first = $this->checkout()->assertSee('1.300,00 €')->assertSee($one->name)
            ->assertDontSee($two->name)->assertDontSee('Condizioni in bozza');
        $this->assertSame([$one->id], array_column($first->viewData('bookingOptions')['extras'], 'id'));
        $document = new \DOMDocument();
        $document->loadHTML($first->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertFalse($document->getElementById('booking-extra-'.$one->id)->hasAttribute('checked'));

        $this->checkout(2)->assertSee($two->name)->assertDontSee($one->name)->assertDontSee('1.300,00 €');
        $this->post(route('public-cars.booking.store', 1), $this->form($first) + ['extras' => [$two->id], 'displayed_total_cents' => 31000])
            ->assertSessionHasErrors('extras');
        $this->assertDatabaseCount('public_bookings', 0);
    }

    public function test_admin_can_configure_plus_pricing_while_deductibles_follow_the_selected_vehicle(): void
    {
        $this->offer(vehicle: [
            'insurance_rca_cents' => 50000, 'insurance_kasko_cents' => 100000,
            'insurance_furto_cents' => 350000, 'insurance_cristalli_cents' => 10000,
        ]);
        $this->actingAs($this->publisher());
        $standard = ['scope' => 'all', 'published' => 1, 'coverage' => [
            'kasko' => ['included' => 1], 'furto_incendio' => ['included' => 1], 'cristalli' => ['included' => 1],
        ]];
        $standardStore = route('amd-rent.options.store', [1, 'standard']);
        $this->post($standardStore, $standard)->assertRedirect()->assertSessionHasNoErrors();

        $plus = ['scope' => 'all', 'published' => 1, 'price_unit' => 'multiplier', 'protection_type' => 'reduction'];
        $plusStore = route('amd-rent.options.store', [1, 'plus']);
        $this->post($plusStore, $plus)->assertSessionHasErrors('price_multiplier');
        $this->post($plusStore, $plus + ['price_multiplier' => '0.88'])->assertSessionHasErrors('price_multiplier');
        $this->post($plusStore, $plus + ['price_multiplier' => '1.88'])->assertRedirect()->assertSessionHasNoErrors();

        $this->get(route('amd-rent.options.index', ['organization_id' => 1]))->assertOk()->assertSee('Tariffa auto ×1,88');
        $option = AmdRentOption::where('kind', 'plus')->sole();
        $option->update(['description' => 'Protezione dimostrativa storica', 'exclusions' => 'Condizioni di collaudo storiche']);
        $page = $this->checkout(filters: ['return_at' => '2026-09-11T10:00'])
            ->assertSee('+88,00 € per il noleggio')->assertSee('188,00 €')
            ->assertSee('3.500,00 €')->assertSee('1.500,00 €')->assertSee('333,33 €')
            ->assertDontSee('Protezione dimostrativa storica')->assertDontSee('Condizioni di collaudo storiche');
        $this->post(route('public-cars.booking.store', 1), $this->form($page) + [
            'extras' => [$option->id], 'displayed_total_cents' => 18800,
        ])->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame(18800, $booking->total_cents);
        $coverage = $booking->quote_snapshot['standard_protection']['coverage'];
        $this->assertSame(50000, $coverage['rca']['franchise_cents']);
        $this->assertSame(100000, $coverage['kasko']['franchise_cents']);
        $this->assertSame(350000, $coverage['furto_incendio']['franchise_cents']);
        $this->assertSame(10000, $coverage['cristalli']['franchise_cents']);
        $this->assertSame('1500.00', $booking->rental->coverage->franchise_furto_incendio);
        $this->assertSame('166.67', $booking->rental->coverage->franchise_rca);
        $this->assertSame('333.33', $booking->rental->coverage->franchise_kasko);
        $this->assertSame('33.33', $booking->rental->coverage->franchise_cristalli);
        $this->assertSame(8800, $booking->quote_snapshot['selected_extras'][0]['total_cents']);
        $this->assertNull($booking->quote_snapshot['selected_extras'][0]['description']);
        $this->assertNull($booking->quote_snapshot['selected_extras'][0]['exclusions']);
    }

    public function test_plus_uses_each_vehicles_standard_deductibles_and_skips_unavailable_reductions(): void
    {
        $product = VehicleProduct::create(['name' => 'Gruppo per collaudo', 'public_rental_category' => 'standard']);
        $member = ['vehicle_product_id' => $product->id];
        $this->offer(1, price: ['base_daily_cents' => 12001],
            vehicle: $member + ['insurance_rca_cents' => 60000, 'insurance_furto_cents' => 125000, 'insurance_kasko_cents' => 75000]);
        $this->offer(2, vehicle: $member + ['insurance_rca_cents' => 65001]);
        $this->offer(3, vehicle: $member + ['insurance_rca_cents' => 0, 'insurance_furto_cents' => 0]);
        $this->option('standard', $member + ['coverage' => ['furto_incendio' => 250000], 'franchise_multipliers' => ['rca' => 30000]]);
        $plus = $this->option('plus', $member + ['price_unit' => 'multiplier', 'price_multiplier_bps' => 18800, 'price_cents' => null,
            'coverage' => ['rca' => null, 'furto_incendio' => 50000, 'kasko' => 0], 'franchise_multipliers' => ['rca' => 10000]]);

        $first = $this->checkout(filters: ['return_at' => '2026-09-11T10:00'])
            ->assertSee('225,62 €')->assertSee('1.250,00 €')->assertSee('Franchigia azzerata');
        $catalog = $first->viewData('bookingOptions');
        $this->assertSame(60000, $catalog['standard_protection']['coverage']['rca']['franchise_cents']);
        $this->assertSame(125000, $catalog['standard_protection']['coverage']['furto_incendio']['franchise_cents']);
        $reductions = $catalog['extras'][0]['coverage'];
        $this->assertSame(20000, $reductions['rca']['franchise_cents']);
        $this->assertSame(0, $reductions['furto_incendio']['franchise_cents']);
        $this->assertArrayNotHasKey('kasko', $reductions);

        $second = $this->checkout(2, ['return_at' => '2026-09-11T10:00']);
        $second->assertSee('franchigia da verificare')->assertSee('Con AMD Plus');
        $secondReductions = $second->viewData('bookingOptions')['extras'][0]['coverage'];
        $this->assertSame(21667, $secondReductions['rca']['franchise_cents']);
        $this->assertArrayNotHasKey('furto_incendio', $secondReductions);

        $third = $this->checkout(3, ['return_at' => '2026-09-11T10:00']);
        $this->assertSame([], $third->viewData('bookingOptions')['extras']);

        $plus->update(['coverage' => ['assistenza' => null]]);
        $withAssistance = $this->checkout(3, ['return_at' => '2026-09-11T10:00']);
        $assistance = $withAssistance->viewData('bookingOptions')['extras'][0]['coverage'];
        $this->assertSame(['assistenza'], array_keys($assistance));
        $this->assertTrue($assistance['assistenza']['included']);
        $this->assertNull($assistance['assistenza']['franchise_cents']);
    }

    public function test_invalidated_prices_and_unreviewed_totals_are_stopped_before_creating_a_booking(): void
    {
        $this->offer();
        $extra = $this->option('service', ['name' => 'Accessorio dimostrativo']);
        $form = $this->form($this->checkout());
        $extra->update(['price_cents' => 2000]);
        $target = route('public-cars.booking.store', 1);
        $first = $this->post($target, $form + ['extras' => [$extra->id], 'displayed_total_cents' => 31000])->assertSessionHasErrors('extras');
        $this->assertDatabaseCount('rentals', 0);
        $refreshed = $this->get($first->headers->get('Location'))->assertOk();
        $this->assertSame(32000, $refreshed->viewData('checkoutQuote')['total_cents']);
        $second = $this->post($target, $this->form($refreshed) + ['extras' => [$extra->id], 'displayed_total_cents' => 30000])
            ->assertSessionHasErrors('extras');
        $this->assertDatabaseCount('rentals', 0);

        $reviewed = $this->get($second->headers->get('Location'))->assertOk();
        $this->post($target, $this->form($reviewed) + ['extras' => [$extra->id], 'displayed_total_cents' => 32000])->assertStatus(303);
        $this->assertSame(32000, PublicBooking::sole()->total_cents);
    }

    public function test_a_preexisting_separate_policy_is_not_offered_or_accepted_in_new_bookings(): void
    {
        $this->offer(vehicle: ['insurance_kasko_cents' => 125000]);
        $this->option('standard', ['coverage' => ['kasko' => null]]);
        $plus = $this->option('plus', ['protection_type' => 'policy', 'provider' => 'Fornitore di collaudo',
            'terms_url' => 'https://example.test/condizioni', 'coverage' => []]);
        $checkout = $this->checkout()->assertDontSee('Fornitore di collaudo')->assertDontSee('https://example.test/condizioni');
        $this->assertSame([], $checkout->viewData('bookingOptions')['extras']);
        $this->post(route('public-cars.booking.store', 1), $this->form($checkout) + ['extras' => [$plus->id], 'displayed_total_cents' => 31000])
            ->assertSessionHasErrors('extras');
        $this->assertDatabaseCount('public_bookings', 0);
    }

    public function test_payment_confirmation_and_contract_keep_frozen_amounts_and_coverages(): void
    {
        (require database_path('migrations/2025_11_08_192103_create_rental_charges_table.php'))->up();
        (require database_path('migrations/2026_09_09_140000_add_payment_reference_and_request_key_to_rental_charges.php'))->up();
        (require database_path('migrations/2026_01_15_102406_add_second_driver_daily_cents_to_vehicle_pricelists.php'))->up();
        $this->offer(price: ['second_driver_daily_cents' => 900], vehicle: ['insurance_kasko_cents' => 125000]);
        $this->option('standard', ['coverage' => ['kasko' => null]]);
        $plus = $this->option('plus', ['price_cents' => 1000, 'price_unit' => 'day', 'depositable' => true, 'coverage' => ['kasko' => 0]]);
        $driver = $this->option('service', ['name' => 'Seconda guida dimostrativa', 'price_cents' => 2500,
            'commissionable' => true, 'covers_second_driver' => true]);
        [$checkoutSession, $getSession] = $this->fakeStripe();

        $form = $this->form($this->checkout()->assertSee('Con AMD Plus')->assertSee('416,67 €'));
        $data = $form + ['extras' => [$plus->id, $driver->id], 'displayed_total_cents' => 35500];
        $this->post(route('public-cars.booking.store', 1), $data)->assertStatus(303)->assertRedirect($checkoutSession);
        $booking = PublicBooking::sole();
        $this->assertSame(35500, $booking->total_cents);
        $this->assertSame(3550, $booking->online_due_cents);
        $this->assertSame(39050, $booking->customer_total_cents);
        Http::assertSent(fn ($request) => $request['line_items'][0]['price_data']['unit_amount'] === 3550);
        app(BookingPayments::class)->settle($getSession($booking) + ['payment_status' => 'paid', 'status' => 'complete']);
        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame(35500, $booking->pickup_due_cents);
        $this->assertDatabaseCount('rental_charges', 0);
        $this->assertEquals(0, $booking->rental->fresh()->admin_fee_collected_amount);
        $fee = app(AdminFeeResolver::class)->calculateForRental($booking->rental);
        $this->assertEquals(325, $fee['commissionable_total']);
        $this->assertEquals(48.75, $fee['amount']);
        $this->assertSame('416.67', $booking->rental->coverage->franchise_kasko);
        $this->assertSame(0, $booking->rental->contractSnapshot->pricing_snapshot['second_driver_daily_cents']);

        $plus->update(['published' => false, 'price_cents' => 4000]);
        Vehicle::findOrFail(1)->update(['insurance_kasko_cents' => 180000]);
        $this->get($booking->confirmationUrl())->assertOk()->assertSee('355,00 €')->assertSee('Seconda guida dimostrativa')
            ->assertSee('416,67 €')->assertSee('1.250,00 €')->assertDontSee('1.800,00 €');
        $this->get($booking->pdfUrl())->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertContract($booking);
    }

    public function test_selected_options_follow_a_delivery_proposal_with_a_revised_delivery_fee(): void
    {
        $this->offer(vehicle: ['insurance_rca_cents' => 50000]);
        Location::findOrFail(1)->update(['lat' => 41.12, 'lng' => 16.86]);
        $service = PublicDeliveryLocation::firstOrFail();
        $service->update(['custom_delivery_enabled' => true, 'delivery_origin_location_id' => 1,
            'delivery_radius_km' => 10, 'custom_delivery_fee_cents' => 3000]);
        $extra = $this->option('service', ['name' => 'Seggiolino dimostrativo', 'price_cents' => 1800]);
        $this->option('standard', ['coverage' => ['rca' => null], 'franchise_multipliers' => ['rca' => 30000]]);
        $plus = $this->option('plus', ['price_cents' => null, 'price_unit' => 'multiplier', 'price_multiplier_bps' => 18800,
            'coverage' => ['rca' => null], 'franchise_multipliers' => ['rca' => 10000]]);
        $this->startSession();
        $point = app(PlaceSelection::class)->issue([['label' => 'Hotel dimostrativo, Bari', 'lat' => 41.12, 'lng' => 16.86]])[0];
        $checkout = $this->checkout(filters: ['place_id' => $service->public_pickup_place_id, 'request_delivery' => 1,
            'delivery_address' => $point['label'], 'delivery_place' => $point['token']]);
        $this->post(route('public-cars.booking.store', 1), $this->form($checkout) + [
            'extras' => [$extra->id, $plus->id], 'displayed_total_cents' => 61200,
        ])->assertStatus(303);
        $case = AmdRentEnquiry::sole();
        $this->assertSame(61200, $case->booking_context['car']['total_cents']);
        /** Riproduce un preventivo già aperto quando i testi AMD Plus facevano parte del riepilogo. */
        $context = $case->booking_context;
        $plusIndex = array_search($plus->id, array_column($context['car']['selected_extras'], 'id'), true);
        $context['car']['selected_extras'][$plusIndex]['description'] = 'Condizioni AMD Plus già mostrate';
        $context['car']['selected_extras'][$plusIndex]['exclusions'] = 'Esclusioni AMD Plus già mostrate';
        $case->update(['booking_context' => $context]);
        $extra->update(['price_cents' => 2500, 'published' => false]);
        $plus->update(['price_multiplier_bps' => 20000]);
        Vehicle::findOrFail(1)->update(['insurance_rca_cents' => 90000]);

        $this->actingAs($this->publisher());
        $this->get(route('amd-rent.enquiries.show', $case))->assertOk()->assertSee('Seggiolino dimostrativo');
        $this->put(route('amd-rent.enquiries.update', $case), ['revision' => 1, 'status' => 'quoted', 'delivery_fee' => 40,
            'quote_valid_until' => '2026-09-09'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($case->publicUrl())->assertOk()->assertSee('684,20 €');
        DB::table('vehicle_pricelists')->where('id', 1)->update(['base_daily_cents' => 11000]);
        $review = $this->post(URL::signedRoute('public-enquiries.accept', ['reference' => $case->reference]), ['accept_quote' => 1])
            ->assertOk()->assertSee('Seggiolino dimostrativo')->assertDontSee('name="extras[]"', false)
            ->assertSee('Condizioni AMD Plus già mostrate')->assertSee('Esclusioni AMD Plus già mostrate');
        $this->assertSame(67840, $review->viewData('car')['total_cents']);
        $form = $this->form($review);
        $this->post(route('public-cars.booking.store', 1), $form + ['extras' => [$extra->id]])->assertSessionHasErrors('extras');
        $this->post(route('public-cars.booking.store', 1), $form)->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame(67840, $booking->total_cents);
        $accepted = array_column($booking->quote_snapshot['selected_extras'], null, 'id');
        $this->assertSame(1800, $accepted[$extra->id]['total_cents']);
        $this->assertSame(29040, $accepted[$plus->id]['total_cents']);
        $this->assertSame(18800, $accepted[$plus->id]['price_multiplier_bps']);
        $this->assertSame('Condizioni AMD Plus già mostrate', $accepted[$plus->id]['description']);
        $this->assertSame('Esclusioni AMD Plus già mostrate', $accepted[$plus->id]['exclusions']);
        $this->assertSame(50000, $booking->quote_snapshot['standard_protection']['coverage']['rca']['franchise_cents']);
        $this->assertSame(16667, $accepted[$plus->id]['coverage']['rca']['franchise_cents']);
    }

    public function test_additional_driver_daily_supplement_is_capped_without_shortening_the_rental(): void
    {
        $this->offer();
        $driver = $this->option('service', ['name' => 'Secondo conducente per tutto il noleggio',
            'price_unit' => 'day', 'price_cents' => 900, 'covers_second_driver' => true]);
        $page = $this->checkout(filters: ['return_at' => '2026-10-15T10:00']);
        $extra = $page->viewData('bookingOptions')['extras'][0];
        $this->assertSame(35, $page->viewData('car')['days']);
        $this->assertSame(10, $extra['billed_days']);
        $this->assertSame(9000, $extra['total_cents']);
        $this->post(route('public-cars.booking.store', 1), $this->form($page) + [
            'extras' => [$driver->id], 'displayed_total_cents' => 359000,
        ])->assertStatus(303);
        $booking = PublicBooking::sole();
        $this->assertSame(359000, $booking->total_cents);
        $this->assertSame(35900, $booking->online_due_cents);
        $this->assertSame(10, $booking->quote_snapshot['selected_extras'][0]['billed_days']);
        $this->assertSame(35, $booking->quote_snapshot['days']);
        $this->assertNull($booking->pickup_due_cents);
    }

    private function option(string $kind, array $fields = []): AmdRentOption
    {
        $defaults = ['organization_id' => 1, 'kind' => $kind, 'name' => AmdRentOption::KINDS[$kind], 'published' => true];
        if ($kind !== 'standard') {
            $defaults += ['price_unit' => 'rental', 'price_cents' => 1000];
        }
        if ($kind === 'plus') {
            $defaults += ['protection_type' => 'reduction', 'description' => 'Protezione dimostrativa', 'exclusions' => 'Condizioni di prova',
                'coverage' => ['rca' => 0]];
        }

        return AmdRentOption::create($fields + $defaults);
    }

    private function checkout(int $pricelist = 1, array $filters = []): TestResponse
    {
        return $this->get(route('public-cars.booking.create', ['pricelist' => $pricelist] + $this->period($filters)))->assertOk();
    }

    private function form(TestResponse $page): array
    {
        return $page->viewData('filters') + [
            'checkout_token' => $page->viewData('checkoutToken'),
            'first_name' => 'Cliente', 'last_name' => 'Di prova', 'email' => 'cliente@example.test',
            'phone' => '+390800000000', ...$this->bookingDetailsFixture(), 'accept_summary' => 1,
        ];
    }

    private function fakeStripe(): array
    {
        config(['amd_rent.payment_mode' => 'stripe', 'amd_rent.stripe_secret' => 'sk_test_fixture',
            'amd_rent.stripe_webhook_secret' => 'whsec_fixture', 'amd_rent.stripe_live' => false]);
        $checkoutUrl = 'https://checkout.stripe.com/c/pay/cs_test_options';
        $session = fn (PublicBooking $booking) => [
            'id' => 'cs_test_options', 'client_reference_id' => $booking->reference,
            'metadata' => ['booking_reference' => $booking->reference], 'livemode' => false, 'mode' => 'payment',
            'currency' => 'eur', 'amount_total' => $booking->online_due_cents, 'url' => $checkoutUrl,
        ];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/checkout/sessions' => fn ($request) => Http::response(
            $session(PublicBooking::where('reference', $request['client_reference_id'])->firstOrFail()) + ['payment_status' => 'unpaid', 'status' => 'open']
        )]);

        return [$checkoutUrl, $session];
    }

    private function assertContract(PublicBooking $booking): void
    {
        (require database_path('migrations/2026_09_09_160000_create_rental_extensions_table.php'))->up();
        (require database_path('migrations/2026_01_09_184526_add_second_driver_and_final_amount_override_to_rentals_table.php'))->up();
        $disk = Storage::fake('amd-rent-options-test');
        config(['filesystems.default' => 'amd-rent-options-test',
            'filesystems.disks.amd-rent-options-test' => ['driver' => 'local', 'root' => $disk->path('')]]);
        $second = Customer::create(['name' => 'Secondo conducente di prova', 'organization_id' => $booking->organization_id]);
        $booking->rental->update(['second_driver_id' => $second->id]);
        $captured = [];
        View::composer('contracts.rental', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $pdf = app(GenerateRentalContract::class)->handle($booking->rental, forceUnsigned: true);
        $this->assertFileExists($pdf->getPath());
        $this->assertLessThan(10 * 1024 * 1024, filesize($pdf->getPath()));
        $logo = base64_decode(explode(',', $captured['logos']['era'], 2)[1]);
        $this->assertLessThanOrEqual(600, max(array_slice(getimagesizefromstring($logo), 0, 2)));
        $this->assertSame(\App\Services\AmdRent\MileageTerms::CURRENT, $captured['pricing']['mileage_policy']);
        $this->assertNull($captured['pricing']['included_km_total']);
        $this->assertStringContainsString('Compreso negli extra prenotati: importo nel riepilogo costi.',
            view('contracts.rental', $captured)->render());
        $directory = getenv('ADM_ERA_LEGAL_PREVIEW_DIR');
        if ($directory && ($resolved = realpath($directory)) && dirname($resolved) === realpath(sys_get_temp_dir())
            && str_starts_with(basename($resolved), 'amd-legal-qa-')) {
            copy($pdf->getPath(), $resolved.DIRECTORY_SEPARATOR.'booked-contract.pdf');
        }
        $this->assertEquals(416.67, $captured['franchigie']['kasko']);
        $this->assertSame(35500, $captured['pricing_totals']['computed_total_cents']);
        $this->assertSame(0, $captured['pricing_totals']['second_driver_cents']);
    }
}
