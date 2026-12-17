@php
    $estimated = ($requestDelivery ?? false) && empty($car['delivery_request_id']);
    $periodic = $schedule['mode'] === 'periodic_30_days';
    $mileageAmount = $car['mileage_selection']['total_cents'] ?? 0;
    $ageAmount = $car['driver_age']['total_cents'] ?? 0;
    $hasChoice = isset($bookingOptions) && isset($car['mileage_selection']);
    $itemizedExtras = $liveOptions ? $bookingOptions['extras'] : $selectedExtras;
    $selectedIds = array_column($selectedExtras, 'id');
    $deliveryPricing = $car['delivery_pricing'] ?? null;
    $separateDelivery = $deliveryPricing ? $car['delivery_fee_cents'] : 0;
@endphp
<div class="amd-price-ticket">
    <div class="amd-price-head" role="status" aria-atomic="true">
        <span>{{ $estimated ? 'Totale richiesto' : 'Totale' }} <small>IVA inclusa</small></span>
        <strong data-options-total>{{ $money($customerTotal) }}</strong>
        @if($car['days'] > 1)<small data-options-daily>{{ $money($customerTotal / $car['days']) }} al giorno in media.</small>@endif
    </div>
    <div class="amd-price-payments">
        <div class="amd-price-pay amd-price-now" data-options-online-summary @if(!$online) hidden @endif>
            <div><b>{{ isset($booking) ? 'Quota online' : ($estimated ? 'Online se accetti la proposta' : 'Paghi ora online') }}</b><strong data-options-online>{{ $money($online) }}</strong></div>
            <small>Servizio di prenotazione AMD (10% aggiuntivo)</small>
            @if(isset($booking))
                <div class="amd-price-paid"><span>Versato online, al netto dei rimborsi</span><b>{{ $money($booking->online_paid_cents - $booking->refunded_cents) }}</b></div>
            @endif
        </div>
        <div class="amd-price-pay">
            @if($periodic)
                <div><b>Al noleggiatore</b><strong data-options-rental-total>{{ $money($car['total_cents']) }}</strong></div>
                <small>Primo periodo al ritiro, successivi ogni 30 giorni o secondo accordi scritti.</small>
            @else
                <div><b>{{ isset($booking) ? 'Da pagare al ritiro' : ($estimated ? 'Al ritiro, se confermato' : 'Paghi al ritiro') }}</b><strong data-options-balance>{{ $money($schedule['due_cents']) }}</strong></div>
                <small>Noleggio e servizi al noleggiatore</small>
            @endif
        </div>
    </div>
    <details class="amd-price-breakdown">
        <summary>Dettaglio del prezzo</summary>
        <dl>
            <div><dt>{{ !$deliveryPricing && !empty($car['delivery_fee_cents']) ? 'Tariffa auto e consegna' : 'Tariffa auto' }}</dt><dd>{{ $money($car['total_cents'] - $extrasTotal - $ageAmount - $mileageAmount - $separateDelivery) }}</dd></div>
            @if($deliveryPricing)
                <div>
                    <dt>{{ $deliveryPricing['standard_return'] ? 'Consegna a indirizzo' : 'Consegna e ritiro a indirizzo' }}<br>
                        <small>@include('public-cars.partials.delivery-price-breakdown', ['pricing' => $deliveryPricing])</small>
                    </dt>
                    <dd>{{ $money($separateDelivery) }}</dd>
                </div>
            @endif
            @if($ageAmount)<div><dt>Supplemento per età</dt><dd>{{ $money($ageAmount) }}</dd></div>@endif
            @if($hasChoice || $mileageAmount)
                <div data-mileage-row @unless($mileageAmount) hidden @endunless><dt>Formula Libera</dt><dd data-mileage-amount>{{ $money($mileageAmount) }}</dd></div>
            @endif
            @foreach($itemizedExtras as $extra)
                <div data-option-row="{{ $extra['id'] }}" @unless(in_array($extra['id'], $selectedIds, true)) hidden @endunless><dt>{{ $extra['name'] }}</dt><dd>{{ $money($extra['total_cents']) }}</dd></div>
            @endforeach
            <div><dt>Servizio AMD (10%)</dt><dd data-options-online>{{ $money($online) }}</dd></div>
        </dl>
        <p>AMD incassa e fattura separatamente il servizio di prenotazione. Il 10% si aggiunge al prezzo del noleggio e dei servizi scelti.</p>
        @if(!$deliveryPricing && !empty($car['delivery_destination']))<p>Consegna e ritiro inclusi.</p>@endif
    </details>
</div>
@if(isset($booking))
    <div class="amd-price-deposit"><span><b>Cauzione in sede</b><small>Esclusa dal totale</small></span><strong>{{ $money($car['deposit_cents']) }}</strong></div>
@endif
<div class="amd-trip-terms">
    @if(isset($car['driver_age']))<span>Età al ritiro · {{ $car['driver_age']['label'] }}</span>@endif
    <span data-mileage-description>{{ \App\Services\AmdRent\MileageTerms::description($car) }}</span>
    <span>Chilometri extra · {{ $money($car['extra_km_cents']) }}/km al rientro</span>
</div>
