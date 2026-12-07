@extends('layouts.public-cars')
@section('title', $car ? $car['title'] : 'Disponibilità aggiornata')
@section('content')
@php
    $money = fn($cents) => number_format($cents / 100, 2, ',', '.').' €';
    $customPickup = !empty($filters['request_delivery']);
    $customReturn = $customPickup && !empty($filters['request_custom_return']);
    $demoOptions = !empty($car['is_demo']) && isset($bookingOptions);
@endphp
<a class="amd-back" href="{{ route($routePrefix.'.index', $filters) }}">Torna ai risultati</a>
@if(!$car)
    <div class="amd-empty">
        <h1>La disponibilità è cambiata</h1>
        <p>Questa auto non è disponibile per le date o per entrambi i luoghi scelti. Cerca un’altra proposta compatibile: conserveremo date e indirizzi.</p>
        <a class="amd-button" href="{{ route($routePrefix.'.index', $filters) }}">Cerca altre auto</a>
        @if($customReturn)
            <p><a class="amd-button amd-button-secondary" href="{{ route($routePrefix.'.show', ['pricelist' => request()->route('pricelist')] + \Illuminate\Support\Arr::except($filters, ['request_custom_return', 'return_address', 'return_place', 'place_id', 'city', 'pickup_group', 'page'])) }}">Cambia luogo di riconsegna</a></p>
        @endif
    </div>
@else
    <div class="amd-page-heading"><h1>{{ $car['title'] }}</h1><p>{{ $customPickup ? 'Ritiro richiesto: '.$filters['delivery_address'] : 'Ritiro: '.$car['city'] }}</p></div>
    @if($errors->any())<div class="amd-errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="amd-detail" @if($demoOptions) data-options-layout @endif>
        <section class="amd-detail-info" aria-label="Dettagli dell’auto">
            @if(empty($filters['driver_age_band']))
                <form method="get" action="{{ route($routePrefix.'.show', $car['id']) }}" class="amd-age-choice">
                    @foreach($filters as $field => $fieldValue) @if($field !== 'driver_age_band' && is_scalar($fieldValue))<input type="hidden" name="{{ $field }}" value="{{ $fieldValue }}">@endif @endforeach
                    <div class="amd-field"><label for="detail-driver-age">Età del conducente alla data del ritiro</label><select id="detail-driver-age" name="driver_age_band" required><option value="">Scegli la fascia di età</option>@foreach(\App\Services\AmdRent\DriverAgePricing::BANDS as $band => $label)<option value="{{ $band }}">{{ $label }}</option>@endforeach</select></div>
                    <button class="amd-button amd-button-secondary" type="submit">Mostra il prezzo per questa età</button>
                </form>
            @endif
            @if($car['has_photo'])
                <figure class="amd-detail-figure">
                    <img class="amd-detail-photo" src="{{ route($routePrefix.'.photo', $car['id']) }}" alt="{{ $car['photo_is_reference'] ? 'Immagine indicativa: '.$car['title'] : $car['title'] }}" width="720" height="480">
                    @if($car['photo_is_reference'])<figcaption>Immagine indicativa del modello. Colore e allestimento possono variare.</figcaption>@endif
                    <button class="amd-button amd-button-secondary amd-photo-open" type="button" data-photo-open aria-haspopup="dialog" aria-controls="car-photo-dialog" hidden>Guarda la foto</button>
                </figure>
                <dialog id="car-photo-dialog" class="amd-photo-dialog" data-photo-dialog aria-label="Foto di {{ $car['title'] }}">
                    <button class="amd-button amd-button-secondary" type="button" data-photo-close autofocus>Chiudi foto</button>
                    <figure><img src="{{ route($routePrefix.'.photo', $car['id']) }}" alt="{{ $car['title'] }}" loading="lazy" width="720" height="480"><figcaption>{{ $car['photo_is_reference'] ? 'Immagine indicativa del modello. Colore e allestimento possono variare.' : $car['title'] }}</figcaption></figure>
                </dialog>
            @endif
            <h2>Caratteristiche</h2><dl class="amd-specs amd-specs-detail">
                @if($car['segment'])<div><dt>Tipo di veicolo</dt><dd>{{ $car['segment'] }}</dd></div>@endif
                @if($car['seats'])<div><dt>Posti</dt><dd>{{ $car['seats'] }}</dd></div>@endif
                @if($car['transmission'])<div><dt>Cambio</dt><dd>{{ $car['transmission'] }}</dd></div>@endif
                @if($car['fuel'])<div><dt>Alimentazione</dt><dd>{{ $car['fuel'] }}</dd></div>@endif
                @if($car['year'])<div><dt>Anno</dt><dd>{{ $car['year'] }}</dd></div>@endif
            </dl>
            @if($customPickup)<h2>Ritiro richiesto</h2><p>{{ $filters['delivery_address'] }}</p><p>{{ !empty($car['is_demo']) ? 'Punto selezionato per la simulazione. Nessuna consegna reale viene richiesta.' : 'Consegna e ritiro sono inclusi nel totale. Invia la richiesta completa per confermare la disponibilità.' }}</p>@endif
            @include('public-cars.partials.selected-map-point', ['point' => $car['delivery_destination'] ?? null])
            <h2>{{ $customPickup ? 'Luogo di riconsegna' : 'Luoghi del noleggio' }}</h2>
            @if($customReturn)<p><strong>{{ $filters['return_address'] }}</strong><br>Da confermare dal noleggiatore.</p>
                @include('public-cars.partials.selected-map-point', ['point' => $returnPoint ?? null, 'pointType' => 'return'])
            @elseif($customPickup && empty($filters['place_id']) && empty($filters['pickup_group']))<p>{{ !empty($car['is_demo']) ? 'La demo permette di esplorare la ricerca senza confermare appuntamenti.' : 'Scegli un punto servito oppure indica un altro luogo nel riepilogo del noleggio.' }}</p>
            @else<p>@unless($customPickup)Ritiro: @endunless<strong>{{ $car['city'] }}</strong>. I riferimenti della sede e del noleggiatore saranno disponibili dopo l’ordine.</p>@endif
            @unless($customPickup)<p>Riconsegna nello stesso punto di ritiro.</p>@endunless
            @if($car['description'])<h2>Informazioni sull’offerta</h2><p class="amd-description">{{ $car['description'] }}</p>@endif
            @if($demoOptions)
                <p>Prova AMD Plus, seggiolino e catene da neve: il totale della simulazione si aggiorna mentre scegli. Importi e condizioni dimostrativi; prenotazioni e pagamenti restano disabilitati.</p>
                <div data-options-base="{{ $car['total_cents'] }}" data-options-days="{{ $car['days'] }}"
                     data-options-deposit-bps="{{ $car['customer_deposit_bps'] ?? 0 }}" data-options-preview="1"
                     data-options-service="{{ \App\Services\AmdRent\BookingPaymentPolicy::isService($car) ? '1' : '0' }}">
                    @include('public-cars.partials.booking-options', ['readonlyOptions' => false, 'demoOptionsPreview' => true])
                    <div class="amd-extras-total" role="status">
                        <p>Totale simulazione <strong data-options-total>{{ $money(\App\Services\AmdRent\BookingPaymentPolicy::customerTotal($car)) }}</strong></p>
                        <p>Servizio di prenotazione (10%) <strong data-options-online>{{ $money(\App\Services\AmdRent\BookingPaymentPolicy::onlineDue($car)) }}</strong>
                            · Noleggio e servizi <strong data-options-rental-total>{{ $money($car['total_cents']) }}</strong></p>
                    </div>
                </div>
            @endif
        </section>
        <aside class="amd-quote" aria-labelledby="quote-title"><h2 id="quote-title">Il tuo noleggio</h2>
            <dl class="amd-quote-lines"><div><dt>Ritiro</dt><dd>{{ \Carbon\CarbonImmutable::parse($filters['pickup_at'])->format('d/m/Y H:i') }}</dd></div><div><dt>Riconsegna</dt><dd>{{ \Carbon\CarbonImmutable::parse($filters['return_at'])->format('d/m/Y H:i') }}</dd></div><div><dt>Durata tariffata</dt><dd>{{ $car['days'] }} {{ $car['days'] === 1 ? 'giorno' : 'giorni' }}</dd></div></dl>
            @include('public-cars.partials.driver-age-summary')
            <p @if($demoOptions) data-options-daily @endif>{{ $money(\App\Services\AmdRent\BookingPaymentPolicy::customerTotal($car) / max(1, $car['days'])) }} al giorno in media</p><p class="amd-total-label">{{ !empty($car['driver_age_required']) ? 'Prezzo di partenza: scegli l’età per il totale' : 'Totale, servizio di prenotazione incluso'.($customPickup ? ', consegna e ritiro inclusi' : '') }}</p><strong class="amd-total" @if($demoOptions) data-options-total @endif>{{ $money(\App\Services\AmdRent\BookingPaymentPolicy::customerTotal($car)) }}</strong><p>{{ $car['prices_include_vat'] ? 'IVA inclusa' : 'Importo di listino, IVA da verificare' }}</p>
            @if($demoOptions)
                @php
                    $demoOnline = \App\Services\AmdRent\BookingPaymentPolicy::onlineDue($car);
                    $demoBalance = \App\Services\AmdRent\BookingPaymentPolicy::pickupDue($car, $demoOnline);
                @endphp
                <dl class="amd-quote-lines">
                    <div hidden data-extra-summary><dt>Protezioni ed extra scelti</dt><dd data-options-subtotal>0,00 €</dd></div>
                    <div><dt>Noleggio e servizi</dt><dd data-options-rental-total>{{ $money($car['total_cents']) }}</dd></div>
                    <div><dt>Servizio di prenotazione (10%)</dt><dd data-options-online>{{ $money($demoOnline) }}</dd></div>
                    <div><dt>Presso il noleggiatore</dt><dd data-options-balance>@if($demoBalance === null)Primo periodo al ritiro, successivi ogni 30 giorni o secondo accordi scritti.@else{{ $money($demoBalance) }}@endif</dd></div>
                </dl>
            @endif
            @include('public-cars.partials.mileage-deposit-summary')
            @include('public-cars.partials.payment-description')
            @if(isset($filters['budget']) && \App\Services\AmdRent\BookingPaymentPolicy::customerTotal($car) > round((float)$filters['budget'] * 100))<p class="amd-errors" role="status">Il prezzo aggiornato supera il budget indicato. Puoi modificare la ricerca.</p>@endif
            <p class="amd-availability">{{ !empty($car['is_demo']) ? 'Disponibilità dimostrativa per il periodo selezionato.' : ($customPickup ? 'Richiedi conferma per auto e appuntamenti.' : 'Disponibile per il periodo selezionato.') }}</p>
            @if(!empty($car['is_demo']))
                <p class="amd-account-notice">Auto dimostrativa. Copertura e prezzi sono una simulazione; prenotazioni, richieste e pagamenti sono disabilitati.</p>
            @elseif($customPickup)
                <form class="amd-return-choice" method="get" action="{{ route($routePrefix.'.booking.create', ['pricelist' => $car['id']]) }}" data-return-choice>
                    @foreach(\Illuminate\Support\Arr::except($filters, ['place_id', 'city', 'pickup_group', 'request_custom_return', 'return_address', 'return_place']) as $key => $fieldValue)<input type="hidden" name="{{ $key }}" value="{{ $fieldValue }}">@endforeach
                    <div class="amd-field" data-return-standard><label for="return-place">Dove riconsegni l’auto?</label><select id="return-place" name="place_id" aria-describedby="return-place-help"><option value="">Scegli un punto di riconsegna</option>@foreach($returnPlaces as $place)<option value="{{ $place->id }}" @selected((string) ($filters['place_id'] ?? (!empty($filters['pickup_group']) ? $car['place_id'] : '')) === (string) $place->id)>{{ $place->public_label }}</option>@endforeach</select><small id="return-place-help">Scegli un punto servito oppure indica un indirizzo sulla mappa.</small></div>
                    <label class="amd-booking-accept amd-return-toggle" for="request-custom-return"><input id="request-custom-return" name="request_custom_return" type="checkbox" value="1" data-custom-return-toggle aria-controls="custom-return-field" @checked($customReturn)><span>Voglio riconsegnare l’auto in un altro luogo</span></label>
                    <div class="amd-field amd-custom-return-field" id="custom-return-field" data-custom-return-field>
                        <label for="return-address">Luogo di riconsegna personalizzato</label>
                        <input id="return-address" name="return_address" type="text" value="{{ $customReturn ? $filters['return_address'] : '' }}" placeholder="Scegli un punto sulla mappa" readonly aria-describedby="return-address-help" data-custom-return-address>
                        <input name="return_place" type="hidden" value="{{ $customReturn ? ($filters['return_place'] ?? '') : '' }}" data-custom-return-place>
                        <button class="amd-button amd-button-secondary" type="button" data-return-map-open aria-haspopup="dialog" aria-controls="return-map-dialog" hidden>{{ $customReturn ? 'Modifica il punto sulla mappa' : 'Scegli il punto sulla mappa' }}</button>
                        <small id="return-address-help">Cerca un aeroporto, un hotel o un indirizzo e segna il punto esatto. Verificheremo che anche la riconsegna rientri nella zona servita.</small>
                        <small data-return-choice-status role="status" aria-live="polite"></small>
                        <noscript><p>Attiva JavaScript per scegliere sulla mappa, oppure usa un punto di riconsegna dall’elenco.</p></noscript>
                    </div>
                    <button class="amd-button" type="submit" data-return-submit>Continua con i tuoi dati</button>
                </form>
            @else
                <a class="amd-button" href="{{ route($routePrefix.'.booking.create', ['pricelist' => $car['id']] + $filters) }}">Prenota questa auto</a>
            @endif
            @if(!empty($car['is_demo']))
                <small>La consegna sulla mappa è gratuita nella simulazione, dove abilitata.</small>
            @elseif($customPickup)
                <small>Invii prima la richiesta completa. Pagherai soltanto dopo la conferma di disponibilità.</small>
            @elseif(!$preview)
                <small>@if($car['customer_deposit_bps'] === 0) Pagamento al ritiro. Nessun addebito online. @else Versi online il 10% aggiuntivo per il servizio di prenotazione. Il noleggio si paga presso il noleggiatore, secondo le condizioni indicate. @endif</small>
            @endif
        </aside>
    </div>
    @if($customPickup)
        <dialog id="return-map-dialog" class="amd-return-map-dialog" data-return-map-dialog data-confirmed-point="{{ json_encode($returnPoint ?? null) }}" aria-labelledby="return-map-title">
            <div class="amd-return-map-heading"><div><h2 id="return-map-title">Dove riconsegni l’auto?</h2><p>Un aeroporto, il tuo hotel, un altro indirizzo. Scegli il punto in cui incontrare il noleggiatore.</p></div><button type="button" class="amd-button amd-button-secondary" data-return-map-close autofocus>Chiudi</button></div>
            <p class="amd-return-map-feedback" data-return-map-feedback role="status" aria-live="polite"></p>
            @include('public-cars.partials.pickup-map', ['mapPurpose' => 'return', 'mapCenter' => $car['delivery_destination'] ?? null])
        </dialog>
    @endif
@endif
@endsection
