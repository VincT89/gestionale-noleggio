<form id="car-search" class="amd-search" method="get" action="{{ route($routePrefix.'.index') }}" aria-label="Ricerca auto disponibili">
    @if(!empty($filters['request_custom_return']))
        <input type="hidden" name="request_custom_return" value="1">
        <input type="hidden" name="return_address" value="{{ $filters['return_address'] }}">
        <input type="hidden" name="return_place" value="{{ $filters['return_place'] ?? '' }}">
    @endif
    @if($errors->any())<div class="amd-errors" role="alert"><strong>Controlla i dati della ricerca.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @unless($searched)<div class="amd-search-intro"><h2>La tua prossima partenza</h2></div>@endunless
    <div class="amd-search-primary">
        <div class="amd-field amd-place-field"><label for="pickup-place" data-search-place-label>{{ $customPickup ? 'Luogo di riconsegna (facoltativo)' : 'Luogo di ritiro' }}</label>
            <div class="amd-place-control">
            <select id="pickup-place" name="destination" data-place-select aria-describedby="place-help">
                <option value="">Scegli un’area di Bari</option>
                @foreach($destinations as $destination)<option value="{{ $destination['value'] }}" @selected(mb_strtolower($destinationValue) === mb_strtolower($destination['value']))>{{ $destination['label'] }}</option>@endforeach
                @if(!$knownDestination && $selectedPlace && $destinationValue === (string) $selectedPlace->id)<option value="{{ $selectedPlace->id }}" selected>Punto di ritiro{{ $selectedPlace->city ? ' — '.$selectedPlace->city : ' selezionato' }}</option>@endif
            </select>
            </div>
        </div>
        <div class="amd-field amd-search-pickup-field"><label for="pickup-at">Ritiro</label><input id="pickup-at" name="pickup_at" type="datetime-local" required value="{{ $value('pickup_at', now()->addDay()->setTime(10, 0)->format('Y-m-d\TH:i')) }}" min="{{ now()->format('Y-m-d\TH:i') }}" @if($errors->has('pickup_at')) aria-invalid="true" @endif></div>
        <div class="amd-field amd-search-return-field"><label for="return-at">Riconsegna</label><input id="return-at" name="return_at" type="datetime-local" required value="{{ $value('return_at', now()->addDays(4)->setTime(10, 0)->format('Y-m-d\TH:i')) }}" min="{{ now()->format('Y-m-d\TH:i') }}" @if($errors->has('return_at')) aria-invalid="true" @endif></div>
        <div class="amd-field amd-search-age-field"><label for="search-driver-age">Età del conducente</label><select id="search-driver-age" name="driver_age_band" required aria-describedby="search-driver-age-help"><option value="">Scegli la fascia di età</option>@foreach(\App\Services\AmdRent\DriverAgePricing::BANDS as $band => $label)<option value="{{ $band }}" @selected($value('driver_age_band') === $band)>{{ $label }}</option>@endforeach</select></div>
        <button class="amd-button amd-search-submit" type="submit" data-search-submit>Cerca auto</button>
    </div>
    <div class="amd-search-guidance">
        <small id="place-help">{{ $customPickup ? 'Puoi scegliere ora oppure dopo aver trovato l’auto.' : 'Scegli un’area di Bari oppure cerca per indirizzo.' }}</small>
        <small id="search-driver-age-help">Alla data del ritiro: minimo 21 anni, 24 per Luxury. Gli eventuali supplementi sono inclusi nel prezzo.</small>
    </div>
    <div class="amd-search-delivery">
        <label class="amd-search-delivery-choice" for="search-request-delivery"><input id="search-request-delivery" type="checkbox" name="request_delivery" value="1" data-search-delivery @checked($customPickup)><span>Voglio ritirare l’auto ad un indirizzo personalizzato</span></label>
        <div class="amd-field amd-search-delivery-address" data-search-delivery-field>
            <label for="search-delivery-address">Indirizzo, hotel o B&B</label>
            <input id="search-delivery-address" name="delivery_address" type="text" minlength="3" maxlength="500" value="{{ $value('delivery_address') }}" aria-describedby="search-delivery-help search-delivery-privacy" data-search-delivery-address @if($customPickup) required @endif>
            <small id="search-delivery-help">Il nome dell’hotel o del B&B e la città, oppure l’indirizzo completo.</small>
            <small id="search-delivery-privacy">Per trovare il luogo usiamo OpenStreetMap. <a href="{{ route('public-site.privacy') }}#servizi-esterni" target="_blank" rel="noopener noreferrer">Come usiamo l’indirizzo (nuova scheda)</a>.</small>
        </div>
    </div>
    <div class="amd-search-foot">
        <p class="amd-search-note">Date e orari italiani.</p>
        @unless($searched)<p class="amd-search-note"><strong>Servizio di prenotazione: 10% aggiuntivo online.</strong> Il noleggio si paga presso il noleggiatore.</p>@endunless
    </div>
</form>
