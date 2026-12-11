<x-app-layout>
    <x-slot name="header"><div class="flex flex-wrap justify-between items-center gap-3"><h2 class="font-semibold text-xl text-white">Luoghi di consegna</h2><a href="{{ route(auth()->user()->hasRole('admin') ? 'public-cars.preview.index' : 'public-cars.index') }}" class="rounded bg-white px-3 py-2 text-gray-900">Visualizza le auto</a></div></x-slot>
    @php
        $v = fn ($key, $default = '') => is_scalar(old($key, $default)) ? (string) old($key, $default) : '';
        $bariGroups = \App\Domain\Rentals\PublicPickupDirectory::BARI_GROUPS;
    @endphp
    <div class="max-w-5xl mx-auto space-y-6 amr era-delivery-settings">
        @if(\App\Support\EraInterface::modern(auth()->user()) && auth()->user()->can('rentals.viewAny'))
            <x-amd-rent-nav />
        @endif
        @if(session('status'))<div class="rounded border border-green-300 bg-green-50 text-green-900 p-4" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())<div role="alert" class="rounded border border-red-400 bg-red-50 text-red-900 p-4"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <section class="app-surface rounded border p-4 sm:p-6" aria-labelledby="bari-coverage-heading">
            <h1 id="bari-coverage-heading" class="text-xl font-semibold">Aree di Bari servite</h1>
            @if($organizations->count() > 1)
                <form method="get" action="{{ route('public-deliveries.index') }}" class="mt-4">
                    <label class="block mb-2" for="delivery-organization">Noleggiatore</label>
                    <select class="app-field w-full rounded border" id="delivery-organization" name="organization_id" x-data @change="$el.form.requestSubmit()">
                        @foreach($organizations as $organization)
                            <option value="{{ $organization->id }}" @selected($organization->is($selected))>{{ $organization->name }}</option>
                        @endforeach
                    </select>
                    <noscript><button class="amr-button mt-2">Apri noleggiatore</button></noscript>
                </form>
            @else<p class="mt-3">{{ $selected->name }}</p>@endif
            <form method="post" action="{{ route('public-deliveries.areas') }}" class="space-y-4 mt-5">
                @csrf @method('PUT')
                <input type="hidden" name="organization_id" value="{{ $selected->id }}">
                <input type="hidden" name="save_areas" value="1">
                @php($checkedAreas = old('save_areas') && (int) old('organization_id') === $selected->id ? (array) old('areas', []) : $activeGroups)
                <fieldset>
                    <legend class="font-semibold">Dove consegna e ritira le auto {{ $selected->name }}?</legend>
                    <div class="grid gap-3 sm:grid-cols-3 mt-3">
                        @foreach($bariGroups as $key => $area)
                            <label class="amr-check rounded border p-4 cursor-pointer" for="area-{{ $key }}">
                                <input id="area-{{ $key }}" type="checkbox" name="areas[]" value="{{ $key }}" @checked(in_array($key, $checkedAreas, true))>
                                <span class="font-semibold">{{ $area['name'] }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <p class="app-muted text-sm">Puoi selezionare anche tutte e tre le aree. Dopo il pagamento il noleggiatore contatta il cliente per concordare il punto d’incontro.</p>
                <button class="amr-button" type="submit">Salva aree servite</button>
            </form>
        </section>
        @include('public-cars.partials.delivery-radius-settings')
        <section class="app-surface rounded border p-4 sm:p-6">
            <h2 class="text-lg font-semibold">Altri luoghi del noleggiatore</h2>
            <details class="amr-disclosure mt-4" @if($errors->hasAny(['name','city','kind','address_line','country_code','confirm_delivery'])) open @endif>
                <summary>Aggiungi una sede o un altro luogo</summary>
                <form method="post" action="{{ route('public-deliveries.store') }}" class="amr-form">
                    @csrf
                    <input type="hidden" name="organization_id" value="{{ $selected->id }}">
                    <label for="delivery-name">Nome del luogo</label>
                    <input class="app-field" id="delivery-name" name="name" maxlength="191" required value="{{ $v('name') }}">
                    <label for="delivery-address">Indirizzo</label>
                    <input class="app-field" id="delivery-address" name="address_line" maxlength="191" required value="{{ $v('address_line') }}">
                    <label for="delivery-city">Città</label>
                    <input class="app-field" id="delivery-city" name="city" maxlength="128" required value="{{ $v('city') }}">
                    <label for="delivery-country">Paese (codice di due lettere)</label>
                    <input class="app-field" id="delivery-country" name="country_code" maxlength="2" pattern="[A-Z]{2}" required value="{{ $v('country_code', 'IT') }}">
                    <label for="delivery-kind">Tipo di luogo</label>
                    <select id="delivery-kind" class="app-field" name="kind">@foreach(\App\Models\PublicPickupPlace::KINDS as $key => $label)<option value="{{ $key }}" @selected($v('kind', 'location') === $key)>{{ $label }}</option>@endforeach</select>
                    <label class="amr-check"><input type="checkbox" name="confirm_delivery" value="1" required><span>Confermo che il noleggiatore serve questo luogo.</span></label>
                    <button class="amr-button">Attiva luogo di consegna</button>
                </form>
            </details>
            <div class="divide-y mt-4">@forelse($deliveries as $delivery)
                <details class="amr-disclosure">
                    <summary>
                        <span class="font-semibold break-words">{{ $delivery->place->label }}</span>
                        <span class="block text-sm app-muted">{{ $delivery->organization->name }} — {{ !$delivery->is_active ? 'Disattivato' : ($delivery->fixed_pickup_enabled ? 'Attivo nelle ricerche' : ($delivery->custom_delivery_enabled ? 'Servizio per indirizzo attivo' : 'Sede configurata')) }}</span>
                    </summary>
                <article id="delivery-{{ $delivery->id }}" class="py-4 flex flex-wrap justify-between items-center gap-4">
                    <p class="min-w-0 text-sm app-muted break-words">{{ $delivery->place->address_line }}</p>
                    <form method="post" action="{{ route('public-deliveries.update', $delivery) }}">@csrf @method('PUT')<input type="hidden" name="is_active" value="{{ $delivery->is_active ? 0 : 1 }}"><button class="rounded border px-4 py-3" type="submit">{{ $delivery->is_active ? 'Disattiva' : 'Riattiva' }}</button></form>
                </article>
                @if(auth()->user()->hasRole('admin'))
                <form class="amr-form" method="post" action="{{ route('public-deliveries.update', $delivery) }}">@csrf @method('PUT')
                    <input type="hidden" name="is_active" value="{{ $delivery->is_active ? 1 : 0 }}">
                    <label for="public-place-kind-{{ $delivery->id }}">Tipo del luogo pubblico</label>
                    <select class="app-field" id="public-place-kind-{{ $delivery->id }}" name="place_kind">@foreach(\App\Models\PublicPickupPlace::KINDS as $key => $label)<option value="{{ $key }}" @selected($delivery->place->kind === $key)>{{ $label }}</option>@endforeach</select>
                    <p>La classificazione vale per tutti i noleggiatori che servono questo stesso luogo. Verifica il punto prima di assegnarlo a un gruppo.</p>
                    <button class="amr-button">Salva tipo di luogo</button>
                </form>
                @endif
                @if($radiusBaseKeys->has($delivery->id))
                    <p class="mt-4"><a class="underline" href="{{ route('public-deliveries.index', ['organization_id' => $selected->id, 'base' => $radiusBaseKeys->get($delivery->id)]) }}#delivery-radius">Imposta il raggio da questa partenza</a></p>
                @else
                <details class="amr-disclosure"><summary>Consegne personalizzate per {{ $delivery->place->name }}</summary><form class="amr-form" method="post" action="{{ route('public-deliveries.update', $delivery) }}">@csrf @method('PUT')<input type="hidden" name="is_active" value="{{ $delivery->is_active ? 1 : 0 }}"><input type="hidden" name="custom_delivery_enabled" value="0"><label class="amr-check"><input type="checkbox" name="custom_delivery_enabled" value="1" @checked($delivery->custom_delivery_enabled)><span>Accetto richieste di consegna in hotel o ad altri indirizzi.</span></label><label for="delivery-area-{{ $delivery->id }}">Zona servita e limiti del servizio</label><textarea class="app-field" id="delivery-area-{{ $delivery->id }}" name="delivery_area" rows="3" maxlength="500">{{ $delivery->delivery_area }}</textarea><label for="delivery-origin-{{ $delivery->id }}">Sede da cui parti per la consegna</label>
<select class="app-field" id="delivery-origin-{{ $delivery->id }}" name="delivery_origin_location_id"><option value="">Seleziona una sede della tua organizzazione</option>@foreach($origins->where('organization_id', $delivery->organization_id) as $origin)<option value="{{ $origin->id }}" @selected((int) $delivery->delivery_origin_location_id === (int) $origin->id)>{{ $origin->name }} — {{ $origin->address_line }}, {{ $origin->city }}</option>@endforeach</select>
<label for="delivery-radius-{{ $delivery->id }}">Raggio massimo di consegna, in km</label><input class="app-field" id="delivery-radius-{{ $delivery->id }}" name="delivery_radius_km" type="number" min="0.01" max="999999.99" step="0.01" value="{{ $delivery->delivery_radius_km }}">
<label for="delivery-package-{{ $delivery->id }}">Prezzo complessivo di consegna e ritiro, IVA inclusa (€)</label><input class="app-field" id="delivery-package-{{ $delivery->id }}" name="custom_delivery_fee" type="number" min="0" max="100000" step="0.01" value="{{ $delivery->custom_delivery_fee_cents === null ? '' : $delivery->custom_delivery_fee_cents / 100 }}" aria-describedby="delivery-package-help-{{ $delivery->id }}">
<p id="delivery-package-help-{{ $delivery->id }}">Un unico importo per entrambi gli appuntamenti, anche in luoghi diversi. Inserisci 0 solo se offri il servizio gratuitamente. Il prezzo sarà incluso nel totale e nella tariffa media giornaliera mostrata al cliente.</p>
<p>La ricerca per indirizzo include il servizio solo quando sede, posizione, raggio e prezzo sono configurati. Entrambi i punti devono rientrare nel raggio, misurato in linea d’aria.</p>
@if($delivery->origin && $delivery->origin->lat !== null && $delivery->origin->lng !== null)<p>Posizione configurata per {{ $delivery->origin->name }}: {{ $delivery->origin->lat }}, {{ $delivery->origin->lng }}.</p>@endif
<button class="amr-button" type="submit" name="locate_origin" value="1">Cerca o aggiorna la posizione della sede</button>
<p>La ricerca usa l’indirizzo della sede su OpenStreetMap e ti chiede di confermare il risultato prima di salvare. La posizione aggiornata vale per tutti i servizi collegati alla stessa sede.</p>
<p>Riceverai auto, date, luoghi e recapiti nella richiesta. Conferma disponibilità e appuntamenti prima del pagamento del cliente.</p><button class="amr-button">Salva servizio di consegna</button></form></details>
                @endif
                </details>
            @empty<p class="py-4">Non hai ancora configurato luoghi di consegna.</p>@endforelse</div>
        </section>
    </div>
</x-app-layout>
