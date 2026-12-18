@extends('layouts.public-cars')
@section('content')
@php
    $accountContact = auth('public_customer')->user();
    $contact = array_replace($accountContact?->hasVerifiedEmail() ? $accountContact->only(['first_name', 'last_name', 'email', 'phone']) : [], $contact ?? []);
    $contact = array_replace($contact, $bookingDetails ?? []);
    $inputValue = function ($field) use ($contact, $filters) { $v = old($field, $contact[$field] ?? ($filters[$field] ?? '')); return is_scalar($v) ? (string) $v : ''; };
    $fixedDelivery = !empty($car['delivery_destination']) && empty($car['delivery_request_id']);
    $requestDelivery = $fixedDelivery;
    $browseFilters = $browseFilters ?? $filters;
    $canChoosePickup = !$fixedDelivery && empty($car['delivery_request_id']) && ($car['custom_delivery_enabled'] ?? false);
    $customReturn = !empty($car['return_address']);
    $checkoutQuote = $checkoutQuote ?? $car;
    $canSelectExtras = !empty($bookingOptions['extras']) || isset($car['free_mileage_offer']);
    $onlineDue = \App\Services\AmdRent\DeliveryQuotes::onlineDue($checkoutQuote);
    $currentTerms = \App\Services\AmdRent\BookingPaymentPolicy::isService($car);
    $needsOnlinePayment = ($currentTerms || config('amd_rent.payment_mode') === 'stripe') && $onlineDue > 0;
    $legalSnapshot = $car['legal_documents'] ?? null;
    $legalVersion = $legalSnapshot['version'] ?? app(\App\Services\LegalDocuments::class)->currentBookingVersion();
@endphp
@if(!empty($deliveryRequestUrl))
    <a class="amd-back" href="{{ $deliveryRequestUrl }}">Torna alla proposta</a>
@else
    <a class="amd-back" href="{{ route($routePrefix.'.show', ['pricelist' => $car['id']] + $browseFilters) }}">Torna all’auto</a>
@endif
@section('title', $fixedDelivery ? 'Richiedi la consegna dell’auto' : 'Prenota la tua auto')
<div class="amd-page-heading">
    <h1>{{ $fixedDelivery ? 'Ricevi l’auto dove ti serve' : 'Prenota la tua auto' }}</h1>
    <p>
        @if($fixedDelivery)
            Controlla l’indirizzo scelto e invia la richiesta senza pagare. Quando il noleggiatore ti propone prezzo e appuntamenti, decidi se prenotare.
        @elseif($needsOnlinePayment && $currentTerms)
            Scegli come viaggiare e aggiungi i tuoi recapiti. Online paghi il servizio di prenotazione AMD del 10%. Nel riepilogo trovi anche la parte da pagare al noleggiatore.
        @elseif($needsOnlinePayment)
            Scegli le opzioni per il tuo viaggio. Prima di pagare puoi controllare la quota online e il saldo al ritiro.
        @else
            Personalizza il tuo noleggio e indica chi guiderà. Nel riepilogo trovi il prezzo e le condizioni per il ritiro.
        @endif
    </p>
</div>
<div class="amd-detail amd-booking-layout">
    <aside class="amd-quote" aria-labelledby="booking-summary-title">@include('public-cars.partials.booking-summary', ['car' => $checkoutQuote])</aside>
    <form method="post" action="{{ route($routePrefix.'.booking.store', $car['id']) }}" class="amd-detail-info amd-booking-form" data-booking-form aria-label="Dati per la prenotazione"
          @if($canSelectExtras) data-options-base="{{ $car['total_cents'] }}" data-options-days="{{ $car['days'] }}" data-options-deposit-bps="{{ $car['customer_deposit_bps'] }}" data-options-service="{{ $currentTerms ? '1' : '0' }}" @endif>
        @csrf
        <input type="hidden" name="checkout_token" value="{{ $checkoutToken }}">
        @if($currentTerms)<input type="hidden" name="legal_documents_version" value="{{ $legalVersion }}">@endif
        <input type="hidden" name="displayed_total_cents" value="{{ $checkoutQuote['total_cents'] }}">
        @foreach(\Illuminate\Support\Arr::only($filters, ['pickup_at', 'return_at', 'place_id', 'delivery_place', 'return_place', 'novice_driver']) as $field => $fieldValue)<input type="hidden" name="{{ $field }}" value="{{ $fieldValue }}">@endforeach
        @if($customReturn && empty($car['delivery_request_id']))<input type="hidden" name="request_custom_return" value="1">@endif
        @if($errors->any())<div class="amd-errors" role="alert" tabindex="-1" data-booking-errors><strong>Controlla i dati prima di confermare.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @if(isset($bookingOptions))
            <div class="amd-checkout-choices">
                @if($currentTerms && $canSelectExtras)
                    <a class="amd-mobile-price" href="#booking-summary-title" aria-label="Rivedi il riepilogo del prezzo" hidden>
                        <span>{{ $fixedDelivery ? 'Totale richiesto' : 'Totale IVA inclusa' }}<strong data-options-total></strong></span>
                        <span data-options-online-summary>{{ $fixedDelivery ? 'Online se confermato' : 'Ora online' }}<strong data-options-online></strong></span>
                    </a>
                @endif
                @include('public-cars.partials.booking-options')
            </div>
        @else
            @include('public-cars.partials.agreed-options', ['terms' => $car])
        @endif
        <h2>Dati del conducente</h2>
        <p>Inserisci i dati di chi guiderà e i recapiti per organizzare il ritiro. @if(!$accountContact)Puoi continuare come ospite oppure <a href="{{ $loginUrl ?? route('public-account.login') }}">accedere con il tuo profilo</a>.@endif</p>
        <div class="amd-booking-fields">
            @foreach(['first_name' => ['Nome', 'given-name', 'text', 90], 'last_name' => ['Cognome', 'family-name', 'text', 90], 'email' => ['Email', 'email', 'email', 191], 'phone' => ['Telefono', 'tel', 'tel', 32]] as $field => [$label, $autocomplete, $type, $max])
            <div class="amd-field"><label for="booking-{{ $field }}">{{ $label }}</label><input id="booking-{{ $field }}" name="{{ $field }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}" maxlength="{{ $max }}" value="{{ $inputValue($field) }}" required @if($errors->has($field)) aria-invalid="true" aria-describedby="error-{{ $field }}" @endif>@error($field)<small id="error-{{ $field }}" class="amd-field-error">{{ $message }}</small>@enderror</div>
            @endforeach
        </div>
        @include('public-cars.partials.booking-customer-fields')
        @if($fixedDelivery)
        <fieldset class="amd-delivery-request">
            <legend>{{ $customReturn ? 'I tuoi appuntamenti' : 'Consegna in hotel o a un indirizzo' }}</legend>
            <p>{{ $car['delivery_area'] }}</p>
            <input type="hidden" name="request_delivery" value="1">
            <div class="amd-field"><label for="delivery-address">Hotel e indirizzo completo di consegna</label><input id="delivery-address" name="delivery_address" minlength="8" maxlength="500" value="{{ $car['delivery_destination']['label'] }}" required readonly></div>
            @if($fixedDelivery)<p>Per cambiare il luogo di ritiro, <a href="{{ route($routePrefix.'.index') }}">avvia una nuova ricerca</a>.</p>@endif
            @if($customReturn)
                <div class="amd-field"><label for="booking-return-address">Luogo di riconsegna richiesto</label><input id="booking-return-address" name="return_address" value="{{ $car['return_address'] }}" readonly required></div>
                <p>Per cambiare il luogo di riconsegna, <a href="{{ route($routePrefix.'.show', ['pricelist' => $car['id']] + $browseFilters) }}">torna all’auto</a>.</p>
            @endif
            <div class="amd-field"><label for="delivery-notes">Indicazioni per la consegna (facoltative)</label><textarea id="delivery-notes" name="delivery_notes" rows="3" maxlength="2000">{{ $inputValue('delivery_notes') }}</textarea></div>
            <p>{{ $customReturn ? 'Il noleggiatore confermerà auto, ritiro e riconsegna nei luoghi indicati. Il prezzo comprende entrambi gli appuntamenti.' : 'Il noleggiatore confermerà auto e appuntamenti. Riconsegna presso il punto di ritiro selezionato.' }} Pagherai dopo aver visto la proposta e il totale aggiornato.</p>
        </fieldset>
        @elseif($canChoosePickup)
        <fieldset class="amd-delivery-request">
            <legend>Vuoi ricevere l’auto in hotel o a un altro indirizzo?</legend>
            <p>Indica il tuo indirizzo sulla mappa per vedere le auto disponibili in zona e il prezzo con la consegna.</p>
            <button type="button" class="amd-button amd-button-secondary" data-booking-pickup-open aria-haspopup="dialog" aria-controls="booking-pickup-dialog" hidden>Scegli il ritiro sulla mappa</button>
            <noscript><p>Attiva JavaScript per scegliere un punto sulla mappa, oppure <a href="{{ route($routePrefix.'.index', \Illuminate\Support\Arr::only($filters, ['pickup_at', 'return_at', 'driver_age_band', 'novice_driver']) + ['request_delivery' => 1]) }}">cerca un indirizzo personalizzato</a>.</p></noscript>
        </fieldset>
        @endif
        <section class="amd-special-requests" aria-labelledby="special-requests-title">
            <h3 id="special-requests-title">Hai richieste particolari?</h3>
            <div class="amd-field">
                <label for="special-requests">Note per il noleggiatore (facoltative)</label>
                <textarea id="special-requests" name="special_requests" rows="3" maxlength="2000"
                          aria-describedby="special-requests-help{{ $errors->has('special_requests') ? ' special-requests-error' : '' }}"
                          @if($errors->has('special_requests')) aria-invalid="true" @endif>{{ $inputValue('special_requests') }}</textarea>
                <small id="special-requests-help">Il noleggiatore riceverà la tua nota insieme alla prenotazione. Le richieste particolari sono soggette alla sua conferma.</small>
                @error('special_requests')<small class="amd-field-error" id="special-requests-error">{{ $message }}</small>@enderror
            </div>
        </section>
        @if(($car['driver_age_policy'] ?? null) === \App\Services\AmdRent\DriverAgePricing::CURRENT)
            <p>Se cancelli la prenotazione, AMD trattiene il 10% versato online. Se la mancata consegna è imputabile ad AMD Point, la quota viene rimborsata.</p>
            <label class="amd-booking-accept"><input type="checkbox" name="accept_driver_declaration" value="1" required><span>Confermo che i dati dichiarati per l’età e la condizione di neopatentato sono corretti. Al ritiro il noleggiatore verificherà la patente e i requisiti per il veicolo effettivamente consegnato.</span></label>
        @endif
        <div class="amd-booking-trap" aria-hidden="true"><label for="booking-website">Sito web</label><input id="booking-website" name="website" tabindex="-1" autocomplete="off"></div>
        <p class="amd-booking-help">I dati completi del conducente e i documenti saranno verificati dal noleggiatore prima della consegna.</p>
        <label class="amd-booking-accept" for="accept-privacy">
            <input id="accept-privacy" name="accept_privacy" type="checkbox" value="1" required>
            <span>Ho preso visione dell’<a href="{{ config('public_cars.privacy_url') ?: route('public-site.privacy') }}"
                target="_blank" rel="noopener noreferrer" aria-label="Informativa privacy, si apre in una nuova scheda">informativa privacy</a>.</span>
        </label>
        @if($currentTerms)
        <p>Se vuoi rinunciare al noleggio, invia la richiesta dall’area cliente almeno {{ \App\Models\PublicBooking::CANCELLATION_NOTICE_HOURS }} ore prima del ritiro.</p>
        <p><a class="amd-button amd-button-secondary" href="{{ app(\App\Services\LegalDocuments::class)->bookingUrl($legalSnapshot) }}"
              target="_blank" rel="noopener noreferrer" aria-label="Info sulle condizioni di noleggio e sull’Allegato A, nuova scheda">Info condizioni e Allegato A</a></p>
        <label class="amd-booking-accept" for="accept-conditions">
            <input id="accept-conditions" name="accept_conditions" type="checkbox" value="1" required
                   @error('accept_conditions') aria-invalid="true" aria-describedby="accept-conditions-error" @enderror>
            <span>Dichiaro di aver preso visione dei 38 articoli delle condizioni generali di noleggio e dell’Allegato A. Ne accetto il contenuto.</span>
        </label>
        @error('accept_conditions')<p id="accept-conditions-error" class="amd-field-error">{{ $message }}</p>@enderror
        @endif
        <label class="amd-booking-accept" for="accept-summary"><input id="accept-summary" name="accept_summary" type="checkbox" value="1" required><span>Ho controllato date, sede, importi e condizioni dell’offerta. Accetto la quota online e le modalità di pagamento indicate nel riepilogo. Se richiedo una consegna personalizzata, attendo prima la proposta del noleggiatore.</span></label>
        @if($currentTerms)
            <div class="amd-checkout-reminder">
                <a href="#booking-summary-title">Rivedi il riepilogo</a>
                <span>{{ $fixedDelivery ? 'Totale richiesto' : 'Totale IVA inclusa' }} <strong data-options-total>{{ number_format(\App\Services\AmdRent\BookingPaymentPolicy::customerTotal($checkoutQuote) / 100, 2, ',', '.') }} €</strong></span>
                @unless($fixedDelivery)<span data-options-online-summary @unless($needsOnlinePayment) hidden @endunless>Ora online <strong data-options-online>{{ number_format($onlineDue / 100, 2, ',', '.') }} €</strong></span>@endunless
            </div>
        @endif
        <button class="amd-button" type="submit" data-checkout-submit data-delivery-checkout-label="Richiedi disponibilità" data-standard-checkout-label="{{ $needsOnlinePayment ? 'Prosegui al pagamento' : 'Conferma prenotazione' }}">{{ $requestDelivery ? 'Richiedi disponibilità' : ($needsOnlinePayment ? 'Prosegui al pagamento' : 'Conferma prenotazione') }}</button>
        <p class="amd-booking-help">
            @if($fixedDelivery)Decidi quando ricevi la proposta con il prezzo e i luoghi di consegna e ritiro.
            @elseif($needsOnlinePayment)Il prossimo passaggio è il pagamento su Stripe. Al ritorno qui potrai verificarne l’esito.
            @else Controlliamo prezzo e disponibilità prima di confermare la prenotazione.@endif
        </p>
    </form>
</div>
@if($canChoosePickup)
    @php
        $pickupMapFilters = \Illuminate\Support\Arr::except($browseFilters, ['place_id', 'city', 'pickup_group', 'destination', 'delivery_place', 'delivery_address', 'request_custom_return', 'return_address', 'return_place', 'page']);
        $pickupMapFilters['request_delivery'] = 1;
        if (empty($pickupMapFilters['segment']) && !empty($car['segment'])) $pickupMapFilters['segment'] = $car['segment'];
        $pickupMapAddress = $inputValue('delivery_address') ?: $car['city'];
    @endphp
    <dialog id="booking-pickup-dialog" class="amd-return-map-dialog" data-booking-pickup-dialog aria-labelledby="booking-pickup-title">
        <div class="amd-return-map-heading"><div><h2 id="booking-pickup-title">Dove vuoi ricevere l’auto?</h2><p>Cerca il luogo e indica il punto preciso. Conserveremo le date e verificheremo le offerte per il nuovo ritiro.</p></div><button type="button" class="amd-button amd-button-secondary" data-booking-pickup-close autofocus>Chiudi</button></div>
        @include('public-cars.partials.pickup-map', ['filters' => $pickupMapFilters, 'value' => fn ($field) => $field === 'delivery_address' ? $pickupMapAddress : ''])
    </dialog>
@endif
@endsection
