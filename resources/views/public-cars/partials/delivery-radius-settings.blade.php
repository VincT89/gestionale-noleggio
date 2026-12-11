<section id="delivery-radius" class="app-surface rounded border p-4 sm:p-6" aria-labelledby="radius-heading">
    <h2 id="radius-heading" class="text-xl font-semibold">Consegne in hotel o ad altri indirizzi</h2>
    <form method="get" action="{{ route('public-deliveries.index') }}#delivery-radius" class="amr-form mt-4">
        <input type="hidden" name="organization_id" value="{{ $selected->id }}">
        <label for="radius-base">Da dove calcolare il raggio?</label>
        <select id="radius-base" class="app-field" name="base" x-data @change="$el.form.requestSubmit()">
            @foreach([false, true] as $standard)
                @php $options = $bases->whereStrict('standard', $standard); @endphp
                @if($options->isNotEmpty())
                    <optgroup label="{{ $standard ? 'Punti di ritiro standard attivi' : 'Sedi del noleggiatore' }}">
                        @foreach($options as $key => $option)
                            <option value="{{ $key }}" @selected($key === $baseKey)>{{ $option['label'] }}@if(!$standard && $option['origin']->address_line) — {{ $option['origin']->address_line }}@endif</option>
                        @endforeach
                    </optgroup>
                @endif
            @endforeach
        </select>
        <noscript><button class="amr-button">Apri questa partenza</button></noscript>
        @unless($bases->contains('standard', true))<small>Per partire da Bari Aeroporto, Bari Porto o Bari Stazione, seleziona il punto in <a class="underline" href="#bari-coverage-heading">Aree di Bari servite</a> e salva le spunte.</small>@endunless
    </form>
    @php
        $service = $base['service'];
        $origin = $base['origin'];
        $fee = $service?->custom_delivery_fee_cents;
        $enabled = $service?->is_active && $service?->custom_delivery_enabled;
    @endphp
    <form method="post" action="{{ route('public-deliveries.radius') }}" class="amr-form mt-4">
        @csrf @method('PUT')
        <input type="hidden" name="organization_id" value="{{ $selected->id }}">
        <input type="hidden" name="base" value="{{ $baseKey }}">
        @if(!$base['standard'] && blank($origin->address_line))
            <label for="radius-street">Indirizzo della sede</label>
            <input id="radius-street" class="app-field" name="address_line" maxlength="191" required value="{{ old('address_line') }}">
        @endif
        @if(!$base['standard'] && blank($origin->city))
            <label for="radius-city">Città della sede</label>
            <input id="radius-city" class="app-field" name="city" maxlength="128" required value="{{ old('city') }}">
        @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <div><label class="block mb-2" for="radius-km">Raggio massimo (km)</label>
                <input class="app-field w-full" id="radius-km" type="number" step="0.01" min="0.01" max="999999.99" required name="delivery_radius_km" value="{{ old('delivery_radius_km', $service?->delivery_radius_km) }}">
            </div>
            <div><label class="block mb-2" for="radius-fee">Prezzo di consegna e ritiro (€ IVA inclusa)</label>
                <input class="app-field w-full" id="radius-fee" type="number" step="0.01" min="0" max="100000" required name="custom_delivery_fee" value="{{ old('custom_delivery_fee', $fee === null ? '' : $fee / 100) }}">
            </div>
        </div>
        <p>La distanza è calcolata in linea d’aria dalla partenza scelta. Il prezzo copre consegna e ritiro. Inserisci 0 se il servizio è gratuito.</p>
        <label for="radius-terms">Note sulla zona servita (facoltative)</label>
        <textarea id="radius-terms" class="app-field" name="delivery_area" rows="2" maxlength="500">{{ old('delivery_area', $service?->delivery_area) }}</textarea>
        @if($enabled)<p><strong>Raggio attivo</strong> per {{ $base['label'] }}.</p>@endif
        @if($base['standard'])<p>Se disattivi quest’area nelle spunte di Bari, anche il raggio da questo punto viene sospeso.</p>@endif
        <div class="flex flex-wrap gap-3">
            <button type="submit" class="amr-button">{{ $enabled ? 'Salva raggio' : 'Salva raggio e attiva il servizio' }}</button>
            <button type="submit" class="rounded border px-4 py-2" name="locate_origin" value="1">Verifica posizione di partenza</button>
            @if($enabled)<button type="submit" class="underline" name="disable" value="1" formnovalidate>Disattiva questo raggio</button>@endif
        </div>
    </form>
</section>
