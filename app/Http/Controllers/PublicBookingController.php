<?php

namespace App\Http\Controllers;

use App\Domain\Rentals\{PublicBookingService, PublicVehicleSearch};
use App\Http\Requests\{PublicBookingRequest, PublicCarSearchRequest};
use App\Models\{PublicBooking, VehiclePricelist};
use App\Services\AmdRent\{BookingOptions, DriverAgePricing, MileageTerms, PublicBookingNavigation};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, Gate};
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class PublicBookingController extends Controller
{
    private function scope(Request $request, bool $preview): Builder
    {
        if (!$preview) return VehiclePricelist::forPublicRental();
        Gate::authorize('vehicle_pricing.update');
        abort_unless($request->user()?->is_active && $request->user()?->organization?->is_active, 403);
        return VehiclePricelist::forPublicRental()->when(!$request->user()->hasRole('admin'),
            fn ($q) => $q->where('renter_org_id', $request->user()->organization_id));
    }

    public function create(PublicCarSearchRequest $request, PublicVehicleSearch $search, BookingOptions $options, int $pricelist)
    {
        $preview = $request->routeIs('public-cars.preview.*');
        $scope = $this->scope($request, $preview)->whereKey($pricelist);
        abort_unless((clone $scope)->exists(), 404);
        $browseFilters = $request->validated();
        $period = array_filter($request->safe()->only(['pickup_at', 'return_at', 'place_id', 'driver_age_band', 'novice_driver']), fn ($value) => $value !== null);
        $filters = $period + $request->safe()->only(['city', 'pickup_group', 'request_delivery', 'delivery_address', 'delivery_place', 'request_custom_return', 'return_address', 'return_place']);
        $customReturn = !empty($filters['request_custom_return']);
        // Both requested points must belong to the same configured service area.
        $car = $search->search($scope, $customReturn ? Arr::except($filters, ['place_id']) : $filters)->first();
        $prefix = $preview ? 'public-cars.preview' : 'public-cars';
        if (!empty($car['is_demo'])) {
            return redirect()->route($prefix.'.show', ['pricelist' => $pricelist] + $browseFilters)
                ->withErrors(['booking' => 'Auto dimostrativa: puoi esplorare prezzi e disponibilità, senza effettuare prenotazioni.']);
        }
        if (!empty($filters['request_delivery']) && !$customReturn && empty($period['place_id']) && empty($filters['pickup_group'])) {
            return redirect()->route($prefix.'.show', ['pricelist' => $pricelist] + $browseFilters)
                ->withErrors(['place_id' => 'Scegli dove riconsegnare l’auto prima di continuare.']);
        }
        if (!$car) {
            $segment = (clone $scope)->with('vehicle.product')->first()?->vehicle?->product?->name;
            if ($segment) $browseFilters['segment'] = $segment;
            return $this->page('public-cars.show', ['car' => null, 'filters' => $browseFilters, 'preview' => $preview, 'routePrefix' => $prefix]);
        }
        if (!empty($car['driver_age_required'])) {
            return redirect()->route($prefix.'.show', ['pricelist' => $pricelist] + $browseFilters)
                ->withErrors(['driver_age_band' => 'Scegli la fascia di età al ritiro per conoscere il prezzo completo.']);
        }

        // Resolve the actual service point without narrowing the original search links.
        if ($customReturn || !empty($filters['city']) || !empty($filters['pickup_group'])) $filters['place_id'] = $period['place_id'] = $car['place_id'];
        if ($customReturn) {
            $car['return_address'] = $filters['return_address'];
            $car['return_destination'] = app(\App\Services\Geocoding\PlaceSelection::class)
                ->resolve($filters['return_place'], $filters['return_address'], 'public-return');
        }

        $catalog = $options->catalog($car);
        $previousChoices = array_filter((array) $request->old('extras', []), fn ($id) => is_scalar($id) && ctype_digit((string) $id));
        $selected = $options->selected($catalog, array_map('intval', $previousChoices));
        $checkoutQuote = BookingOptions::withAgreedOptions($car, $catalog + ['selected_extras' => $selected]);
        if (isset($car['free_mileage_offer'])) {
            $checkoutQuote = MileageTerms::select($checkoutQuote, $request->old('mileage_formula') === 'libera' ? 'libera' : 'standard');
        }
        $intent = ['nonce' => (string) Str::uuid(), 'source' => 'pricelist', 'pricelist' => $pricelist, 'period' => $period, 'preview' => $preview,
            'fingerprint' => PublicBookingService::fingerprint($car), 'options_fingerprint' => $options->fingerprint($catalog),
            'expires_at' => now()->addMinutes(30)->timestamp];
        $intent['legal_documents_version'] = app(\App\Services\LegalDocuments::class)->currentBookingVersion();
        if (!empty($car['delivery_destination'])) $intent['delivery_destination'] = $car['delivery_destination'];
        $intent['excluded_offers'] = $request->validated('exclude', '');
        if ($customReturn) {
            $intent['return_address'] = $car['return_address'];
            $intent['return_destination'] = $car['return_destination'];
        }
        $known = $request->session()->get('public_booking_checkouts', []);
        $known[$intent['nonce']] = ['browse_filters' => $browseFilters];
        $request->session()->put('public_booking_checkouts', array_slice($known, -20, null, true));
        return $this->page('public-cars.booking', [
            'car' => $car, 'filters' => $filters, 'browseFilters' => $browseFilters, 'preview' => $preview, 'routePrefix' => $prefix,
            'bookingOptions' => $catalog, 'checkoutQuote' => $checkoutQuote,
            'loginUrl' => !$preview ? app(PublicBookingNavigation::class)->loginUrl($request,
                route($prefix.'.booking.create', ['pricelist' => $pricelist] + $browseFilters)) : route('public-account.login'),
            'checkoutToken' => Crypt::encryptString(json_encode($intent, JSON_THROW_ON_ERROR)),
        ]);
    }

    public function store(PublicBookingRequest $request, PublicBookingService $service, PublicVehicleSearch $search, int $pricelist)
    {
        try {
            return $this->submitBooking($request, $service, $search, $pricelist);
        } catch (ValidationException $exception) {
            // Quote/payment checks run after FormRequest validation. An image request can
            // overwrite the session's previous URL, so always return to the booking flow.
            throw $exception->redirectTo($request->getRedirectUrl());
        }
    }

    private function submitBooking(PublicBookingRequest $request, PublicBookingService $service, PublicVehicleSearch $search, int $pricelist)
    {
        $preview = $request->routeIs('public-cars.preview.*');
        $scope = $this->scope($request, $preview)->whereKey($pricelist);
        abort_unless((clone $scope)->exists(), 404);
        try {
            $intent = json_decode(Crypt::decryptString($request->validated('checkout_token')), true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $exception) {
            throw ValidationException::withMessages(['checkout_token' => 'Il riepilogo non è valido. Riaprilo e riprova.']);
        }
        // MySQL reorders JSON object keys in saved delivery proposals. Compare the same
        // fields and types without treating their storage order as a changed period.
        $periodFields = ['pickup_at', 'return_at', 'place_id'];
        foreach (['driver_age_band', 'novice_driver'] as $field) {
            if (isset($intent['period'][$field])) $periodFields[] = $field;
        }
        $submittedPeriod = array_filter($request->safe()->only($periodFields), fn ($value) => $value !== null);
        $issuedPeriod = $intent['period'] ?? [];
        ksort($submittedPeriod);
        if (is_array($issuedPeriod)) ksort($issuedPeriod);
        if (($intent['source'] ?? null) !== 'pricelist' || ($intent['pricelist'] ?? null) !== $pricelist || ($intent['preview'] ?? null) !== $preview
            || !$request->session()->get('public_booking_checkouts.'.($intent['nonce'] ?? 'missing'))
            || $issuedPeriod !== $submittedPeriod) {
            throw ValidationException::withMessages(['checkout_token' => 'La sessione, il luogo o le date sono cambiati. Riapri il riepilogo e riprova.']);
        }
        $contact = $request->safe()->only(['first_name', 'last_name', 'email', 'phone']);
        $intent['accept_conditions'] = $request->boolean('accept_conditions');
        $issuedVersion = $intent['legal_documents_version'] ?? null;
        $deliveryCheckout = !empty($intent['delivery_request_id']);
        /** Agreed deliveries retain their document version; historical deliveries without a version stay unchanged. */
        if ((!$deliveryCheckout || $issuedVersion !== null)
            && ($request->input('legal_documents_version') !== $issuedVersion || !$intent['accept_conditions']
                || (!$deliveryCheckout && $issuedVersion !== app(\App\Services\LegalDocuments::class)->currentBookingVersion()))) {
            throw ValidationException::withMessages(['accept_conditions' => 'Le condizioni sono state aggiornate. Riapri la prenotazione, leggile e accettale prima di continuare.']);
        }
        $intent['booking_details'] = $request->safe()->only(['booking_customer_type', 'company_name', 'tax_code', 'vat_number',
            'billing_address', 'billing_city', 'billing_postal_code', 'billing_country', 'sdi_code', 'pec', 'driver_age_band', 'birthdate', 'novice_driver', 'special_requests']);
        if ($request->boolean('accept_driver_declaration')) {
            $intent['booking_details']['driver_declaration'] = ['version' => \App\Services\AmdRent\DriverAgePricing::CURRENT, 'accepted_at' => now()->toIso8601String()];
        }
        $intent['booking_details']['driver_age_at_pickup'] = \App\Services\AmdRent\DriverAgePricing::ageAtPickup(
            $request->validated('birthdate'), $request->validated('pickup_at'));
        $intent['booking_details']['privacy'] = ['version' => config('public_privacy.updated_at'),
            'url' => config('public_cars.privacy_url') ?: route('public-site.privacy'), 'accepted_at' => now()->toIso8601String()];
        $extraIds = array_map('intval', $request->validated('extras', []));
        if ($deliveryCheckout && $request->has('mileage_formula')) {
            throw ValidationException::withMessages(['mileage_formula' => 'La formula chilometrica è già fissata nella proposta di consegna.']);
        }
        $intent['mileage_formula'] = $request->validated('mileage_formula');
        if (!empty($intent['delivery_request_id']) && $extraIds !== []) {
            throw ValidationException::withMessages(['extras' => 'Gli extra fanno parte della proposta di consegna concordata. Torna alla proposta per controllarli.']);
        }
        $intent['extras'] = $extraIds;
        $amount = $request->validated('displayed_total_cents');
        $intent['displayed_total_cents'] = $amount === null ? null : (int) $amount;
        if (empty($intent['delivery_request_id'])) {
            $submittedReturn = $request->boolean('request_custom_return') ? $request->validated('return_address') : null;
            if (($intent['return_address'] ?? null) !== $submittedReturn) {
                throw ValidationException::withMessages(['return_address' => 'Il luogo di riconsegna è cambiato. Torna all’auto e riapri il riepilogo.']);
            }
            $submittedPoint = $submittedReturn ? app(\App\Services\Geocoding\PlaceSelection::class)
                ->resolve($request->validated('return_place'), $submittedReturn, 'public-return') : null;
            if (($intent['return_destination'] ?? null) != $submittedPoint) {
                throw ValidationException::withMessages(['return_place' => 'Il punto di riconsegna è cambiato. Torna all’auto e riapri il riepilogo.']);
            }
        }
        if (!empty($intent['delivery_destination']) && empty($intent['delivery_request_id'])
            && (!$request->boolean('request_delivery') || $request->input('delivery_address') !== $intent['delivery_destination']['label'])) {
            throw ValidationException::withMessages(['delivery_address' => 'Il luogo di ritiro è cambiato. Torna alla ricerca e conferma la nuova posizione.']);
        }
        if ($request->boolean('request_delivery') && empty($intent['delivery_request_id'])) {
            return app(PublicEnquiryController::class)->delivery($request, $intent, $contact, $search);
        }
        $booking = $service->reserve($intent, $contact);
        if ($booking->payment_method === 'stripe') {
            try { $url = app(\App\Services\AmdRent\BookingPayments::class)->checkout($booking); }
            catch (\Throwable $e) {
                $retry = !empty($booking->quote_snapshot['delivery_request_id'])
                    ? 'Torna alla richiesta di consegna per riprovare'
                    : 'Torna alla ricerca per riprovare';
                return redirect()->to($booking->confirmationUrl(), 303)->with('payment_error', $booking->fresh()->payment_status === 'failed'
                    ? 'Stripe non ha potuto aprire il pagamento. '.$retry.'.'
                    : 'Il pagamento è in attesa di conferma. Verifica l’esito da questa pagina prima di riprovare.');
            }
            if ($url) return redirect()->away($url, 303);
        }
        return redirect()->to($booking->confirmationUrl(), 303);
    }

    public function confirmation(string $reference)
    {
        $booking = PublicBooking::with('rental')->where('reference', $reference)->firstOrFail();
        $quote = $booking->quote_snapshot;
        $filters = [];
        if ($booking->pickup_at->isFuture() && isset(DriverAgePricing::BANDS[$quote['driver_age']['band'] ?? ''])
            && is_bool($quote['novice_driver'] ?? null)) {
            $filters = array_filter([
                'pickup_at' => $booking->pickup_at->format('Y-m-d\TH:i'), 'return_at' => $booking->return_at->format('Y-m-d\TH:i'),
                'place_id' => $quote['place_id'] ?? null, 'driver_age_band' => $quote['driver_age']['band'],
                'novice_driver' => (int) $quote['novice_driver'],
            ], fn ($value) => $value !== null);
        }
        $deliveryRequest = in_array($booking->payment_status, ['failed', 'expired'], true)
            ? \App\Models\AmdRentEnquiry::where('type', 'delivery')->where('organization_id', $booking->organization_id)
                ->find($booking->quote_snapshot['delivery_request_id'] ?? null)
            : null;
        return $this->page('public-cars.booking-confirmation', [
            'booking' => $booking, 'car' => $quote, 'deliveryRequest' => $deliveryRequest, 'filters' => $filters,
            'preview' => false, 'routePrefix' => 'public-cars',
        ]);
    }

    public function legacyConfirmation(string $reference)
    {
        $booking = PublicBooking::where('reference', $reference)->firstOrFail();

        return redirect()->to($booking->confirmationUrl())
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function legacyPdf(Request $request, string $reference)
    {
        $booking = PublicBooking::where('reference', $reference)->firstOrFail();

        return redirect()->to($booking->pdfUrl($request->boolean('download')))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function pdf(string $reference)
    {
        $booking = PublicBooking::with('rental')->where('reference', $reference)->firstOrFail();
        $pdf = app('dompdf.wrapper')->loadView('pdfs.public-booking', ['booking' => $booking, 'car' => $booking->quote_snapshot])
            ->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $filename = 'Prenotazione-'.$booking->reference.'.pdf';
        $response = request()->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
        return $response
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    private function page(string $view, array $data)
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function index(Request $request)
    {
        Gate::authorize('rentals.viewAny');
        \App\Support\AmdRentAccess::check($request->user());
        abort_unless($request->user()?->is_active && $request->user()?->organization?->is_active, 403);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'payment' => ['nullable', \Illuminate\Validation\Rule::in(['pending', 'paid', 'expired', 'failed', 'review', 'refunded', 'pickup'])],
            'cancellation' => ['sometimes', 'boolean'],
        ]);
        $query = PublicBooking::with(['rental.vehicle', 'organization'])
            ->when(!$request->user()->hasRole('admin'), fn ($q) => $q->where('organization_id', $request->user()->organization_id));
        if (!empty($filters['payment'])) $query->where('payment_status', $filters['payment']);
        if (!empty($filters['cancellation'])) $query->awaitingCancellation();
        if (!empty($filters['q'])) {
            $query->where(fn ($q) => $q->where('reference', 'like', '%'.$filters['q'].'%')
                ->orWhere('email', 'like', '%'.$filters['q'].'%')->orWhere('last_name', 'like', '%'.$filters['q'].'%'));
        }
        return response()->view('public-cars.bookings-manage', ['bookings' => $query->latest()->paginate(20)->withQueryString(), 'filters' => $filters])
            ->header('Cache-Control', 'private, no-store');
    }
}
