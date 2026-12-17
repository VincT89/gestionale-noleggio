<?php

namespace App\Domain\Rentals;

use App\Models\{Customer, PublicBooking, PublicRentalOffer, Rental, RentalContractSnapshot, VehicleAssignment, VehiclePricelist};
use App\Services\AmdRent\BookingOptions;
use App\Services\Rentals\RentalNumberAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Support\{Arr, Str};
use Illuminate\Validation\ValidationException;

class PublicBookingService
{
    public function __construct(private PublicVehicleSearch $search, private RentalNumberAllocator $numbers, private ReservationTransaction $transaction, private BookingOptions $options) {}

    public static function fingerprint(array $car): string
    {
        $fields = ['id', 'vehicle_id', 'supplier_id', 'title', 'organization', 'location', 'city', 'address', 'description', 'total_cents',
            'days', 'deposit_cents', 'km_per_day', 'extra_km_cents', 'prices_include_vat', 'place_id', 'pickup_location_id',
            'custom_delivery_enabled', 'delivery_request_id', 'delivery_fee_cents', 'commission_bps', 'customer_deposit_bps', 'delivery_commission_bps', 'delivery_address', 'delivery_revision', 'return_address',
            'customer_payment_policy', 'mileage_policy', 'monthly_km_limit', 'driver_age_policy', 'minimum_driver_age', 'rental_category', 'novice_driver'];
        $values = array_intersect_key($car, array_flip($fields));
        // Invalidate checkouts issued before inclusive delivery pricing and the single commission.
        $values['pricing_version'] = 'segments-inclusive-v1';
        // Coordinates stay bound to the accepted quote, independent of JSON key
        // order or numeric types used by the database. Keep legacy quotes valid.
        if (!empty($car['return_destination'])) {
            $values['return_destination'] = array_map(fn ($key) => number_format((float) $car['return_destination'][$key], 7, '.', ''), ['lat', 'lng']);
        }
        foreach (['standard_protection', 'selected_extras', 'driver_age', 'free_mileage_offer', 'mileage_selection', 'delivery_pricing'] as $field) {
            if (isset($car[$field])) {
                $values[$field] = Arr::sortRecursive($car[$field]);
            }
        }
        return hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function reserve(array $intent, array $contact): PublicBooking
    {
        $hash = hash('sha256', $intent['nonce']);
        if ($existing = PublicBooking::where('request_hash', $hash)->first()) return $existing;
        $stripe = config('amd_rent.payment_mode') === 'stripe';
        $candidate = VehiclePricelist::forPublicRental()->findOrFail($intent['pricelist']);

        return $this->transaction->run($candidate->renter_org_id, [$candidate->vehicle_id], function () use ($candidate, $intent, $contact, $hash, $stripe) {
            if ($existing = PublicBooking::where('request_hash', $hash)->lockForUpdate()->first()) return $existing;
            $pricelist = VehiclePricelist::forPublicRental()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if ($pricelist->vehicle_id !== $candidate->vehicle_id || $pricelist->renter_org_id !== $candidate->renter_org_id) {
                throw ValidationException::withMessages(['booking' => 'L’offerta è cambiata. Riapri il riepilogo prima di confermare.']);
            }
            $searchPeriod = $intent['period'];
            if (!empty($intent['delivery_destination'])) $searchPeriod += ['request_delivery' => 1, 'delivery_point' => $intent['delivery_destination']];
            $deliveryRequest = null;
            if (!empty($intent['delivery_request_id'])) {
                [$deliveryRequest, $attempts] = app(\App\Services\AmdRent\DeliveryBookingRecovery::class)->lockRequest($intent['delivery_request_id']);
                if ($deliveryRequest->public_booking_id) return $deliveryRequest->booking;
                $searchPeriod['approved_delivery_fee_cents'] = $deliveryRequest->delivery_fee_cents;
                $searchPeriod['agreed_quote'] = $deliveryRequest->booking_context['car'];
                if (!empty($deliveryRequest->booking_context['return_destination'])) {
                    $searchPeriod['return_point'] = $deliveryRequest->booking_context['return_destination'];
                    $searchPeriod['request_custom_return'] = 1;
                }
            }
            $car = $this->search->search(VehiclePricelist::forPublicRental()->whereKey($pricelist->id), $searchPeriod)->first();
            if ($car && $deliveryRequest) $car = app(\App\Services\AmdRent\DeliveryQuotes::class)->apply($car, $deliveryRequest, $attempts);
            $this->assertQuote($intent, $car);
            /** A previous quote without age pricing records the selected band after its original price is verified. */
            if (!isset($car['driver_age']) && isset($intent['booking_details']['driver_age_band'])) {
                $car = app(\App\Services\AmdRent\DriverAgePricing::class)->apply($car, $pricelist, $intent['booking_details']['driver_age_band'], $car['novice_driver'] ?? null);
            }
            if (!$deliveryRequest) {
                $car = $this->options->apply($car, $intent);
            }
            if (\App\Services\AmdRent\BookingPaymentPolicy::isService($car) && !$stripe) {
                throw ValidationException::withMessages(['booking' => 'Il pagamento online non è disponibile al momento. Riprova prima di confermare la prenotazione.']);
            }
            $agreedLegal = $deliveryRequest?->booking_context['car']['legal_documents'] ?? null;
            if ($agreedLegal) {
                $car['legal_documents'] = $agreedLegal;
            } elseif (\App\Services\AmdRent\BookingPaymentPolicy::isService($car)) {
                $documents = app(\App\Services\LegalDocuments::class);
                if (($intent['legal_documents_version'] ?? null) !== $documents->currentBookingVersion()
                    || empty($intent['accept_conditions'])) {
                    throw ValidationException::withMessages(['accept_conditions' => 'Leggi e accetta le condizioni di noleggio aggiornate prima di confermare.']);
                }
                $car['legal_documents'] = $documents->bookingSnapshot();
            }
            $channel = $stripe ? 'amd_rent' : null;
            $onlineDue = $stripe ? \App\Services\AmdRent\DeliveryQuotes::onlineDue($car) : 0;
            if ($stripe && $onlineDue > 0 && $onlineDue < 50) throw ValidationException::withMessages(['booking' => 'L’importo online è inferiore al minimo supportato. Contatta AMD Rent.']);
            $stripe = $stripe && $onlineDue > 0;
            if ($stripe) app(\App\Services\AmdRent\StripeCheckout::class)->requireReady();

            // An unauthenticated visitor cannot claim or overwrite an existing customer by email.
            $customer = Customer::create($contact + [
                'organization_id' => $pricelist->renter_org_id, 'name' => trim($contact['first_name'].' '.$contact['last_name']),
                'birthdate' => $intent['booking_details']['birthdate'] ?? null,
            ]);
            $start = CarbonImmutable::parse($intent['period']['pickup_at'], config('app.timezone'));
            $end = CarbonImmutable::parse($intent['period']['return_at'], config('app.timezone'));
            $assignment = VehicleAssignment::where('vehicle_id', $pricelist->vehicle_id)->where('renter_org_id', $pricelist->renter_org_id)
                ->whereIn('status', ['active', 'scheduled'])->where('start_at', '<=', $start)
                ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>', $start))->latest('start_at')->first();
            $rental = $this->numbers->allocateAndCreate($pricelist->renter_org_id, null, fn (int $number) => Rental::create([
                'number_id' => $number, 'organization_id' => $pricelist->renter_org_id, 'vehicle_id' => $pricelist->vehicle_id,
                'assignment_id' => $assignment?->id, 'customer_id' => $customer->id,
                'pickup_location_id' => $car['pickup_location_id'],
                'return_location_id' => empty($car['return_address']) ? $car['pickup_location_id'] : null,
                'planned_pickup_at' => $start, 'planned_return_at' => $end, 'status' => 'reserved',
                'amount' => number_format($car['total_cents'] / 100, 2, '.', ''),
                'final_amount_override' => number_format($car['total_cents'] / 100, 2, '.', ''),
                'booking_channel' => $channel,
                'notes' => ($stripe ? 'Prenotazione AMD Rent: quota online a AMD Rent, saldo al ritiro. ' : 'Prenotazione dal sito. Pagamento al ritiro. ')
                    .(!empty($car['delivery_address']) ? 'Consegna concordata: '.$car['delivery_address'].'. ' : '')
                    .(!empty($car['return_address']) ? 'Riconsegna concordata: '.$car['return_address'].'. Associare il luogo gestionale verificato prima della comunicazione CARGOS. ' : '')
                    .'Completare i dati del conducente e il contratto prima della consegna.',
            ]));
            $car['booking_details'] = $intent['booking_details'] ?? [];
            $agreedOptions = Arr::only($car, ['standard_protection', 'selected_extras', 'driver_age', 'booking_details', 'mileage_selection']);
            if (isset($agreedOptions['standard_protection'])) {
                $rental->coverage()->create(BookingOptions::rentalCoverage($agreedOptions));
            }
            // Reuse ERA's existing freeze-once pricing snapshot for the future contract too.
            RentalContractSnapshot::create([
                'rental_id' => $rental->id, 'created_by_user_id' => null,
                'pricing_snapshot' => [
                    'pricelist_id' => $pricelist->id, 'currency' => 'EUR', 'days' => $car['days'],
                    'tariff_total_cents' => $car['total_cents'], 'tariff_override_cents' => $car['total_cents'],
                    'km_daily_limit' => $car['km_per_day'], 'extra_km_cents' => $car['extra_km_cents'],
                    'deposit_cents' => $car['deposit_cents'],
                    'second_driver_daily_cents' => BookingOptions::hasSecondDriver($agreedOptions) ? 0 : (int) ($pricelist->second_driver_daily_cents ?? 0),
                    'second_driver_pricing_policy' => \App\Services\AmdRent\BookingPaymentPolicy::isService($car)
                        ? \App\Services\AmdRent\AdditionalDriverPricing::CURRENT : null,
                    'mileage_policy' => $car['mileage_policy'] ?? null,
                    'monthly_km_limit' => $car['monthly_km_limit'] ?? null,
                ] + ($agreedOptions ? ['amd_rent_options' => $agreedOptions] : [])
                  + (!empty($car['legal_documents']) ? ['legal_documents' => app(\App\Services\LegalDocuments::class)->contractSnapshot($car['legal_documents'])] : [])
                  + (!empty($car['return_address']) ? ['return_address' => $car['return_address']] : [])
                  + (!empty($car['return_destination']) ? ['return_destination' => $car['return_destination']] : []),
            ]);
            // Compatibility with existing booking foreign keys. Search never reads or creates offers;
            // historical records stay untouched and the accepted pricelist lives in the snapshots.
            $record = PublicRentalOffer::firstOrCreate([
                'vehicle_id' => $pricelist->vehicle_id, 'organization_id' => $pricelist->renter_org_id,
            ], [
                'location_id' => $car['pickup_location_id'], 'pricelist_id' => $pricelist->id,
                'prices_include_vat' => true, 'is_published' => false,
            ]);
            $booking = PublicBooking::create($contact + [
                'reference' => 'AMD-'.Str::upper(Str::random(12)), 'request_hash' => $hash,
                'rental_id' => $rental->id, 'organization_id' => $pricelist->renter_org_id, 'public_rental_offer_id' => $record->id,
                'pickup_at' => $start, 'return_at' => $end, 'total_cents' => $car['total_cents'],
                'deposit_cents' => $car['deposit_cents'], 'payment_method' => $stripe ? 'stripe' : 'pay_at_pickup',
                'payment_status' => $stripe ? 'pending' : 'pickup', 'online_due_cents' => $onlineDue,
                'payment_expires_at' => $stripe ? now()->addMinutes(35) : null,
                'delivery_fee_cents' => $car['delivery_fee_cents'] ?? 0, 'delivery_commission_bps' => $car['delivery_commission_bps'] ?? null,
                'quote_snapshot' => $car + ['pricelist_id' => $pricelist->id,
                    'supplier_contacts' => \App\Services\AmdRent\SupplierContacts::forOrganization($pricelist->renter)], 'accepted_at' => now(),
            ]);
            if ($deliveryRequest) $deliveryRequest->update(['public_booking_id' => $booking->id, 'status' => 'converted', 'revision' => $deliveryRequest->revision + 1]);
            return $booking;
        });
    }

    public function assertQuote(array $intent, ?array $car): void
    {
        if (!$car) throw ValidationException::withMessages(['booking' => 'L’auto non è più disponibile per questo periodo. Scegli un’altra auto o modifica le date.']);
        if (!empty($car['is_demo'])) throw ValidationException::withMessages(['booking' => 'Auto dimostrativa: prenotazioni, richieste di consegna e pagamenti non sono disponibili.']);
        if (!empty($car['driver_age_required'])) throw ValidationException::withMessages(['driver_age_band' => 'Indica la fascia di età del conducente e controlla il prezzo aggiornato.']);
        if ($intent['expires_at'] < now()->timestamp || !hash_equals($intent['fingerprint'], self::fingerprint($car))) {
            throw ValidationException::withMessages(['booking' => 'Il riepilogo è scaduto o le condizioni sono cambiate. Controlla il riepilogo aggiornato e conferma nuovamente.']);
        }
    }
}
