<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireModernEra;
use App\Models\AmdRentEnquiry;
use App\Support\EraInterface;
use Illuminate\Support\Facades\{DB, Route};
use Tests\Support\PublicBookingTestCase;

class EraInterfaceTest extends PublicBookingTestCase
{
    public function test_presentations_and_compiled_components_do_not_leak_between_roles(): void
    {
        $admin = $this->publisher();
        $renter = $this->publisher(2, 'renter');

        foreach ([$admin, $renter, $admin, $renter] as $user) {
            $this->actingAs($user);
            $modern = $user->hasRole('admin');
            $html = $this->view('dashboard');
            $html->assertSee('data-era-interface="'.($modern ? 'modern' : 'classic').'"', false)
                ->assertDontSee('amd-rent-favicon-');
            if ($modern) {
                $html->assertSee('Pratiche e richieste')->assertDontSee('era-classic/app-6If3uo48.css');
            } else {
                $html->assertSee('era-classic/app-6If3uo48.css')
                    ->assertDontSee('Pratiche e richieste')->assertSee('Luoghi serviti AMD Rent')
                    ->assertDontSee('Impostazioni AMD Rent')->assertSee('Stampa checklist vuota');
            }
        }
    }

    public function test_renter_switch_is_reversible_and_never_promotes_other_roles(): void
    {
        $admin = $this->publisher();
        $renter = $this->publisher(2, 'renter');
        $viewer = $this->publisher(3, 'viewer');

        $this->actingAs($renter);
        $this->view('dashboard')->assertSee('data-era-interface="classic"', false);
        config(['era.modern_for_renters' => true]);
        $this->view('dashboard')->assertSee('data-era-interface="modern"', false)
            ->assertSee('Prenotazioni e pagamenti')->assertSee('Pratiche e richieste')
            ->assertDontSee('Segmenti della flotta')->assertDontSee('Impostazioni AMD Rent')
            ->assertDontSee('era-classic/app-6If3uo48.css');
        $this->get(route('public-deliveries.index'))->assertOk()->assertSee('Gestione AMD Rent')
            ->assertDontSee('Protezione ed extra')->assertDontSee('Impostazioni AMD Rent');
        $this->get(route('public-cars.index'))->assertOk()->assertDontSee('data-era-interface=', false);

        $this->flushSession();
        $this->actingAs($admin)->get(route('amd-rent.settings'))->assertOk()->assertSee('Impostazioni AMD Rent');
        $this->flushSession();
        $this->actingAs($viewer)->get(route('amd-rent.index'))->assertForbidden();
        $this->view('dashboard')->assertSee('data-era-interface="classic"', false);
        $this->flushSession();
        $this->actingAs($renter)->get(route('amd-rent.index'))->assertOk();
        config(['era.modern_for_renters' => false]);
        $this->get(route('amd-rent.index'))->assertForbidden();
        $this->view('dashboard')->assertSee('data-era-interface="classic"', false)->assertDontSee('Pratiche e richieste');
        $this->flushSession();
        $this->actingAs($admin)->get(route('amd-rent.settings'))->assertOk()->assertSee('data-era-interface="modern"', false);
    }

    public function test_modern_renter_cannot_enter_administrative_routes_even_with_a_broad_permission(): void
    {
        config(['era.modern_for_renters' => true]);
        $renter = $this->publisher(2, 'renter');
        DB::table('permissions')->insert(['id' => 70, 'name' => 'manage.renters']);
        DB::table('role_has_permissions')->insert(['role_id' => 2, 'permission_id' => 70]);
        $this->actingAs($renter);

        foreach (['amd-rent.settings', 'amd-rent.options.index', 'fleet-products.index', 'public-cars.preview.index'] as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->post(route('fleet-products.store'), ['name' => 'Non consentito'])->assertForbidden();
        $this->put(route('amd-rent.settings.save'), ['commission_percent' => 0])->assertForbidden();
    }

    public function test_classic_management_routes_remain_admin_only_except_owned_delivery_settings(): void
    {
        $renter = $this->publisher(2, 'renter');
        DB::table('permissions')->insert(['id' => 70, 'name' => 'manage.renters']);
        DB::table('role_has_permissions')->insert(['role_id' => 2, 'permission_id' => 70]);
        $this->actingAs($renter);
        $case = AmdRentEnquiry::create(['reference' => 'LT-ROLLOUT-TEST', 'type' => 'long_term', 'organization_id' => 2,
            'customer_name' => 'Cliente dimostrativo', 'email' => 'rollout@example.test', 'phone' => '0000000000',
            'vehicle_request' => 'Auto dimostrativa', 'duration_months' => 12, 'annual_km' => 10000]);
        foreach (['amd-rent.index', 'amd-rent.settings', 'amd-rent.enquiries.index', 'amd-rent.enquiries.create',
            'public-bookings.index', 'fleet-products.index', 'public-cars.preview.index'] as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->get(route('amd-rent.enquiries.show', $case))->assertForbidden();
        $this->put(route('amd-rent.enquiries.update', $case), ['revision' => 1, 'status' => 'working'])->assertForbidden();
        $this->get(route('public-offers.index'))->assertRedirect(route('public-deliveries.index'));
        $this->get(route('public-deliveries.index'))->assertOk()->assertSee('data-era-interface="classic"', false)
            ->assertDontSee('Pratiche e richieste')->assertDontSee('Impostazioni AMD Rent');
        $this->post(route('public-deliveries.store'), [])->assertSessionHasErrors('organization_id');
        $this->post(route('fleet-products.store'), ['name' => 'Tipo non autorizzato'])->assertForbidden();
        $this->assertSame('new', $case->fresh()->status);

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName() ?? '';
            if ((str_starts_with($name, 'amd-rent.') && $name !== 'amd-rent.stripe.webhook')
                || str_starts_with($name, 'fleet-products.')
                || str_starts_with($name, 'public-cars.preview.') || $name === 'public-bookings.index') {
                $this->assertContains(RequireModernEra::class, $route->gatherMiddleware(), $name);
            }
        }
    }

    public function test_admin_keeps_new_management_screens(): void
    {
        $this->actingAs($this->publisher());
        foreach (['amd-rent.index', 'amd-rent.settings', 'amd-rent.enquiries.index', 'public-bookings.index',
            'fleet-products.index', 'public-deliveries.index'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('data-era-interface="modern"', false);
        }
    }

    public function test_authenticated_guard_and_role_changes_are_checked_on_every_request(): void
    {
        $admin = $this->publisher();
        $renter = $this->publisher(2, 'renter');
        foreach ([$admin, $renter, $admin] as $user) {
            $this->flushSession();
            $this->actingAs($user);
            $this->get(route('amd-rent.index'))->assertStatus($user->hasRole('admin') ? 200 : 403);
            $this->assertSame(!$user->hasRole('admin'), EraInterface::classic());
        }
    }

    public function test_public_site_is_unchanged_with_a_renter_session(): void
    {
        $this->actingAs($this->publisher(2, 'renter'));
        $this->get(route('public-cars.index'))->assertOk()
            ->assertDontSee('data-era-interface="classic"', false)->assertDontSee('era-classic/app-6If3uo48.css');
        $this->assertFalse(EraInterface::classic());
    }

    public function test_livewire_requests_keep_classic_views_and_shared_payment_protection(): void
    {
        $renter = $this->publisher(2, 'renter');
        $this->actingAs($renter);
        $request = request();
        $request->setRouteResolver(fn () => (new \Illuminate\Routing\Route('POST', 'livewire/update', fn () => null))->name('livewire.update'));
        $this->assertStringContainsString('era-classic', view('livewire.vehicles.form')->getPath());
        // These views deliberately stay shared so old presentation cannot remove
        // Stripe safeguards or the agreed return address.
        foreach (['pages.rentals.partials.actions', 'pages.rentals.partials.payment-history', 'pages.rentals.partials.tab-data'] as $name) {
            $this->assertStringNotContainsString('era-classic', view($name)->getPath());
        }
    }
}
