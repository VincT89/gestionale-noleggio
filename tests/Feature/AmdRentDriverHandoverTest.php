<?php

namespace Tests\Feature;

use App\Models\{PublicBooking, RentalChecklist};
use App\Services\AmdRent\DriverHandover;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Support\PublicBookingTestCase;

class AmdRentDriverHandoverTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rental_checklists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rental_id');
            $table->string('type');
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_10_120000_add_amd_rent_handover_and_cancellation.php'))->up();
    }

    private function paidBooking(bool $novice): PublicBooking
    {
        $this->offer();
        $page = $this->get(route('public-cars.booking.create', ['pricelist' => 1]
            + $this->period(['novice_driver' => (int) $novice])))->assertOk();
        $form = $page->viewData('filters') + $this->bookingDetailsFixture() + [
            'checkout_token' => $page->viewData('checkoutToken'), 'first_name' => 'Cliente', 'last_name' => 'Prova',
            'email' => 'consegna@example.test', 'phone' => '0000000000', 'accept_summary' => 1,
            'special_requests' => 'Richiesta artificiale per la consegna',
        ];
        $this->post(route('public-cars.booking.store', 1), $form)->assertStatus(303);
        $booking = PublicBooking::sole();
        $booking->update(['payment_status' => 'paid', 'online_paid_cents' => $booking->online_due_cents]);
        return $booking;
    }

    public function test_pickup_records_the_operator_and_requires_a_new_check_after_a_vehicle_change(): void
    {
        $booking = $this->paidBooking(false);
        $rental = $booking->rental;
        $user = $this->publisher();
        $check = new RentalChecklist(['type' => 'pickup', 'rental_id' => $rental->id]);
        $guard = app(DriverHandover::class);
        $guard->verify($rental, $check, 'no', $user);
        $check->saveQuietly();
        $check->refresh();
        $this->assertSame($user->id, $check->driver_verification['operator_id']);
        $this->assertSame($rental->vehicle->plate, $check->driver_verification['plate']);
        $this->assertFalse($check->driver_verification['verified_novice']);
        $this->assertNotEmpty($check->driver_verification['verified_at']);
        $guard->verify($rental, $check);
        $this->assertFalse($check->isDirty('driver_verification'));
        $this->offer(2);
        $rental->forceFill(['vehicle_id' => 2])->saveQuietly();
        $this->expectException(ValidationException::class);
        $guard->verify($rental, $check);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incompatibleDeclarations')]
    public function test_luxury_handover_is_blocked_if_either_declaration_indicates_a_novice(bool $declared, string $verified): void
    {
        $booking = $this->paidBooking($declared);
        $rental = $booking->rental;
        DB::table('vehicle_products')->where('id', $rental->vehicle->vehicle_product_id)->update(['public_rental_category' => 'luxury']);
        $this->expectException(ValidationException::class);
        app(DriverHandover::class)->verify($rental, new RentalChecklist(['type' => 'pickup']), $verified, $this->publisher());
    }

    public static function incompatibleDeclarations(): array
    {
        return [[true, 'no'], [false, 'yes']];
    }

    public function test_customer_cancellation_preserves_the_online_payment_and_special_requests(): void
    {
        $booking = $this->paidBooking(false);
        $user = $this->publisher();
        $user->givePermissionTo(Permission::findOrCreate('rentals.cancel', 'web'));
        $url = route('rentals.cancel', $booking->rental);
        $this->actingAs($user)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('cancellation_cause');
        $this->postJson($url, ['cancellation_cause' => 'supplier'])->assertUnprocessable()->assertJsonValidationErrors('cancellation_note');
        $this->postJson($url, ['cancellation_cause' => 'customer'])->assertOk()->assertJsonPath('status', 'cancelled');
        $booking->refresh();
        $this->assertSame('customer', $booking->cancellation_details['cause']);
        $this->assertSame($user->id, $booking->cancellation_details['operator_id']);
        $this->assertSame($booking->online_due_cents, $booking->online_paid_cents);
        $this->assertEquals(0, $booking->refunded_cents);
        $this->get($booking->confirmationUrl())->assertOk()->assertSee('resta ad AMD')->assertSee('Richiesta artificiale per la consegna');
    }
}
