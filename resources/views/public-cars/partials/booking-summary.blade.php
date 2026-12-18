@php
    $money = fn ($cents) => number_format($cents / 100, 2, ',', '.').' €';
    $liveOptions = !empty($bookingOptions['extras']);
    $selectedExtras = $car['selected_extras'] ?? [];
    $extrasTotal = \App\Services\AmdRent\BookingOptions::total($selectedExtras);
    $currentTerms = \App\Services\AmdRent\BookingPaymentPolicy::isService($car);
    $customerTotal = \App\Services\AmdRent\BookingPaymentPolicy::customerTotal($car);
    $online = isset($booking) ? $booking->online_due_cents : \App\Services\AmdRent\DeliveryQuotes::onlineDue($car);
    $schedule = isset($booking) ? $booking->payment_schedule : \App\Services\AmdRent\BookingPaymentPolicy::pickupSchedule($car, $car['days'], $online);
@endphp
<div class="amd-trip-head">
    @if(!isset($booking) && $car['has_photo'])
        <img src="{{ route($routePrefix.'.photo', ['pricelist' => $car['id'], 'v' => $car['photo_media_id'] ?? null]) }}" alt="{{ $car['photo_is_reference'] ? 'Immagine indicativa: '.$car['title'] : $car['title'] }}" width="98" height="65">
    @endif
    <div><h2 id="booking-summary-title">Il tuo noleggio</h2>
        <h3>{{ $car['title'].(!isset($booking) && !empty($car['product_name']) ? ' o similari' : '') }}</h3>
        @if(!isset($booking) && $car['has_photo'] && $car['photo_is_reference'])<small>Immagine indicativa del modello</small>@endif
    </div>
</div>
@if($currentTerms)
    @include('public-cars.partials.payment-summary')
@endif
<div class="amd-trip-info">
<dl class="amd-quote-lines">
    <div><dt>Ritiro</dt><dd>{{ \Carbon\CarbonImmutable::parse($booking->pickup_at ?? $filters['pickup_at'])->format('d/m/Y H:i') }}</dd></div>
    <div><dt>Riconsegna</dt><dd>{{ \Carbon\CarbonImmutable::parse($booking->return_at ?? $filters['return_at'])->format('d/m/Y H:i') }}</dd></div>
    <div><dt>Durata tariffata</dt><dd>{{ $car['days'] }} {{ $car['days'] === 1 ? 'giorno' : 'giorni' }}</dd></div>
</dl>
@include('public-cars.partials.selected-map-point', ['point' => $car['delivery_destination'] ?? null])
@if(!empty($car['delivery_address']))
<p class="amd-summary-label">Ritiro concordato</p><p><strong>{{ $car['delivery_address'] }}</strong></p>
@else
<div data-summary-standard-pickup @if($requestDelivery ?? false) hidden @endif><p class="amd-summary-label">Luogo di ritiro</p>
    @if(!empty($car['standard_pickup_area']))
        <p><strong>{{ $car['standard_pickup_area'] }}</strong></p>
        @unless(isset($booking))<p>Dopo il pagamento, il noleggiatore ti contatterà per concordare il punto d’incontro.</p>@endunless
    @elseif(isset($booking))<p>{{ $car['location'] }} — {{ $car['city'] }}<br>{{ $car['address'] }}</p>
    @else<p>{{ $car['city'] }}. I riferimenti della sede e del noleggiatore saranno disponibili dopo l’ordine.</p>@endif
</div>
@if(!isset($booking) && ($car['custom_delivery_enabled'] ?? false))
<div data-summary-custom-pickup @unless($requestDelivery ?? false) hidden @endunless><p class="amd-summary-label">Ritiro richiesto</p><p>{{ $car['delivery_destination']['label'] ?? '' }}</p><p>Disponibilità e appuntamenti da confermare. Consegna e ritiro inclusi.</p></div>
@endif
@endif
<p class="amd-summary-label">Luogo di riconsegna</p>
@if(!empty($car['return_address']))
<p><strong>{{ $car['return_address'] }}</strong></p>
@include('public-cars.partials.selected-map-point', ['point' => $car['return_destination'] ?? null, 'pointType' => 'return'])
@if(empty($car['delivery_request_id']))<p>Appuntamento da confermare.</p>@endif
@elseif(!empty($car['standard_pickup_area']))<p><strong>{{ $car['standard_pickup_area'] }}</strong></p>
@else<p>@if(isset($booking)){{ $car['location'] }} — {{ $car['city'] }}<br>{{ $car['address'] }}@else {{ $car['public_location'] ?? $car['city'] }}. @endif</p>@endif
@if(isset($booking))<p>Servizio erogato da <strong>{{ $car['organization'] }}</strong>.</p>@endif
</div>
@unless($currentTerms)
@if($liveOptions || $selectedExtras !== [] || isset($car['driver_age']))
    <dl class="amd-quote-lines">
        <div><dt>{{ !empty($car['delivery_fee_cents']) ? 'Tariffa auto e consegna' : 'Tariffa auto' }}</dt><dd>{{ $money($car['total_cents'] - $extrasTotal - ($car['driver_age']['total_cents'] ?? 0)) }}</dd></div>
        @if($liveOptions)
            <div data-extra-summary @if($selectedExtras === []) hidden @endif>
                <dt>Extra selezionati</dt><dd data-options-subtotal>{{ $money($extrasTotal) }}</dd>
            </div>
        @else
            @foreach($selectedExtras as $extra)
                <div><dt>{{ $extra['name'] }}</dt><dd>{{ $money($extra['total_cents']) }}</dd></div>
            @endforeach
        @endif
    </dl>
@endif
<p class="amd-total-label">{{ ($requestDelivery ?? false) && empty($car['delivery_request_id']) ? 'Totale richiesto, IVA inclusa' : 'Totale concordato, IVA inclusa' }}</p>
<strong class="amd-total" data-options-total>{{ $money($customerTotal) }}</strong><p><span data-options-daily>{{ $money($customerTotal / max(1, $car['days'])) }} al giorno in media.</span>@if(!empty($car['delivery_destination'])) Consegna e ritiro inclusi.@endif</p>
<p>{{ $car['prices_include_vat'] ? 'IVA inclusa' : 'Importo di listino, IVA da verificare' }}</p>
@include('public-cars.partials.driver-age-summary')
@include('public-cars.partials.mileage-deposit-summary', ['showDepositAmount' => isset($booking)])
@php
    $onlineMode = $currentTerms || (isset($booking) ? $booking->payment_method === 'stripe' : config('amd_rent.payment_mode') === 'stripe');
    $hasOnline = $onlineMode && $online > 0;
@endphp
@if($hasOnline || ($liveOptions && $onlineMode))
    <div data-options-online-summary @unless($hasOnline) hidden @endunless>
        <dl class="amd-quote-lines">
            @if($currentTerms)<div><dt>Noleggio e servizi presso il noleggiatore</dt><dd data-options-rental-total>{{ $money($car['total_cents']) }}</dd></div>@endif
            <div><dt>{{ $currentTerms ? 'Servizio di prenotazione online (10%)' : 'Quota online' }}{{ ($requestDelivery ?? false) ? ' prevista' : '' }}</dt><dd data-options-online>{{ $money($online) }}</dd></div>
            <div><dt>{{ $schedule['mode'] === 'periodic_30_days' ? 'Pagamenti presso il noleggiatore' : ($currentTerms ? 'Da pagare al ritiro' : 'Saldo previsto al ritiro') }}</dt><dd data-options-balance>@if($schedule['due_cents'] === null)Primo periodo al ritiro, successivi ogni 30 giorni o secondo accordi scritti.@else{{ $money($schedule['due_cents']) }}@endif</dd></div>
            @if(isset($booking))<div><dt>Versato online, al netto dei rimborsi</dt><dd>{{ $money($booking->online_paid_cents - $booking->refunded_cents) }}</dd></div>@endif
        </dl>
        @if(isset($booking))<p class="amd-booking-payment">La cauzione si gestisce a parte con il noleggiatore.</p>@endif
        @include('public-cars.partials.payment-description')
    </div>
@endif
@if(!$hasOnline || $liveOptions)
    <p class="amd-booking-payment" data-options-pickup-summary @if($hasOnline) hidden @endif>Pagamento al ritiro. Nessun addebito online.</p>
@endif
@endunless
@unless(isset($booking))
    <p class="amd-booking-payment">Per questo veicolo potrebbe essere richiesta una cauzione, da versare al noleggiatore al momento del ritiro.</p>
@endunless
@if($car['description'])<h3>Condizioni dell’offerta</h3><p class="amd-description">{{ $car['description'] }}</p>@endif
