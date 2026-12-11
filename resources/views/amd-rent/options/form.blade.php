@php
    $kind = $option->kind;
    $label = \App\Models\AmdRentOption::KINDS[$kind];
    $isStandard = $kind === 'standard';
    $isPlus = $kind === 'plus';
    $isService = $kind === 'service';
    $hasSubmission = session()->hasOldInput('scope');
    $targetGroups = collect($targets)->groupBy(fn ($text, $key) => explode(':', $key, 2)[0], preserveKeys: true);
    $currentCoverage = $option->coverage ?? [];
    $franchiseMultipliers = $option->franchise_multipliers ?? [];
    $multiplierScale = \App\Models\AmdRentOption::MULTIPLIER_SCALE;
    $maxMultiplier = \App\Models\AmdRentOption::MAX_MULTIPLIER;
    $value = function (string $field, mixed $fallback = null) {
        $input = old($field, $fallback);
        return is_scalar($input) ? $input : $fallback;
    };
@endphp

<x-app-layout>
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-white">{{ $option->exists ? 'Modifica' : 'Aggiungi' }} {{ $label }} — {{ $organization->name }}</h1>
    </x-slot>

    <div class="amr">
        <x-amd-rent-nav />
        @include('amd-rent.feedback')
        <a class="amr-link" href="{{ route('amd-rent.options.index', ['organization_id' => $organization->id]).'#options-'.$kind }}">Torna alla configurazione del noleggiatore</a>

        <form method="post" class="amr-form amr-option-form" data-kind="{{ $kind }}"
              action="{{ $option->exists ? route('amd-rent.options.update', $option) : route('amd-rent.options.store', [$organization, $kind]) }}">
            @csrf
            @if($option->exists)
                @method('PUT')
                <input type="hidden" name="revision" value="{{ $value('revision', $option->revision) }}">
            @endif

            <section class="amr-panel app-surface amr-option-section amr-option-identity" aria-labelledby="option-target-heading">
                <h2 id="option-target-heading">{{ $isService ? 'Servizio e destinatari' : 'A quali auto si applica?' }}</h2>
                @if($isService)
                    <div>
                        <label for="option-name">Nome del servizio</label>
                        <input class="app-field" id="option-name" name="name" maxlength="100" value="{{ $value('name', $option->name) }}" required>
                    </div>
                @endif
                <div>
                    <label for="option-scope">Destinatari</label>
                    <select class="app-field" id="option-scope" name="scope" required>
                        <option value="all" @selected($value('scope', $option->scopeKey()) === 'all')>{{ $targets['all'] }}</option>
                        @foreach(['product' => 'Gruppi di auto', 'vehicle' => 'Singole auto'] as $type => $groupName)
                            @if($targetGroups->has($type))
                                <optgroup label="{{ $groupName }}">
                                    @foreach($targetGroups[$type] as $scope => $target)
                                        <option value="{{ $scope }}" @selected($value('scope', $option->scopeKey()) === $scope)>{{ $target }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        @endforeach
                    </select>
                </div>
                @if($isStandard)
                    <p class="app-muted">La protezione standard è inclusa nel prezzo del noleggio.</p>
                @elseif($isPlus)
                    <div>
                        <label for="option-type">Tipo di protezione</label>
                        <select class="app-field" id="option-type" name="protection_type">
                            <option value="">Da definire</option>
                            <option value="reduction" @selected($value('protection_type', $option->protection_type) === 'reduction')>Riduzione delle franchigie nel contratto di noleggio</option>
                        </select>
                        <p class="app-muted">AMD Plus riduce la responsabilità economica del cliente alle condizioni del contratto di noleggio.</p>
                        @if($option->protection_type === 'policy')<p class="amr-notice">Per rendere disponibile questa configurazione nelle nuove prenotazioni, seleziona la riduzione delle franchigie e verifica le condizioni.</p>@endif
                    </div>
                @endif
            </section>

            @unless($isService)
                @include('amd-rent.options.coverage-fields')
            @endunless

            @unless($isStandard)
                <section class="amr-panel app-surface amr-option-section" aria-labelledby="option-price-heading">
                    <h2 id="option-price-heading">{{ $isPlus ? 'Prezzo di AMD Plus' : 'Prezzo del servizio' }}</h2>
                    <div class="amr-grid">
                        <div>
                            <label for="option-unit">Modalità di prezzo</label>
                            <select class="app-field" id="option-unit" name="price_unit">
                                <option value="">Da definire</option>
                                <option value="rental" @selected($value('price_unit', $option->price_unit) === 'rental')>Per l’intero noleggio</option>
                                <option value="day" @selected($value('price_unit', $option->price_unit) === 'day')>Per giorno tariffato</option>
                                @if($isPlus)
                                    <option value="multiplier" @selected($value('price_unit', $option->price_unit) === 'multiplier')>Moltiplicatore della tariffa auto</option>
                                @endif
                            </select>
                        </div>
                        <div data-price-field="amount">
                            <label for="option-price">Importo IVA inclusa (€)</label>
                            <input class="app-field" id="option-price" type="number" name="price" min="0" max="100000" step="0.01"
                                   value="{{ $value('price', !$hasSubmission && $option->price_cents !== null ? $option->price_cents / 100 : '') }}">
                        </div>
                        @if($isPlus)
                            <div data-price-field="multiplier">
                                <label for="option-price-multiplier">Moltiplicatore tariffa auto</label>
                                <input class="app-field" id="option-price-multiplier" type="number" name="price_multiplier"
                                       min="1" max="{{ $maxMultiplier }}" step="0.0001" aria-describedby="option-price-multiplier-help"
                                       value="{{ $value('price_multiplier', !$hasSubmission && $option->price_multiplier_bps !== null ? $option->price_multiplier_bps / $multiplierScale : '') }}">
                                <p class="app-muted" id="option-price-multiplier-help">Con ×1,88 una tariffa auto di 100 € diventa 188 €. Il supplemento Plus è di 88 €.</p>
                            </div>
                        @endif
                    </div>
                    <div>
                        <input type="hidden" name="commissionable" value="0">
                        <label class="amr-check"><input name="commissionable" type="checkbox" value="1" @checked($value('commissionable', $option->commissionable))><span>Includi nella base per la commissione AMD Rent</span></label>
                        <p class="app-muted">Questa spunta riguarda la commissione del noleggiatore. Il servizio di prenotazione online del 10% si calcola sul noleggio e sui servizi selezionati.</p>
                    </div>
                    @if($isService)
                        <div>
                            <input type="hidden" name="covers_second_driver" value="0">
                            <label class="amr-check"><input name="covers_second_driver" type="checkbox" value="1" @checked($value('covers_second_driver', $option->covers_second_driver))><span>Il servizio comprende già il supplemento per la seconda guida.</span></label>
                        </div>
                    @endif
                </section>
            @endunless

            <section class="amr-panel app-surface amr-option-section" aria-labelledby="option-terms-heading">
                <h2 id="option-terms-heading">Condizioni visibili al cliente</h2>
                @if($isPlus)
                    <p class="app-muted">Per pubblicare AMD Plus, compila sia «Cosa comprende» sia «Esclusioni e limiti».</p>
                @endif
                <div class="amr-grid">
                    <div>
                        <label for="option-description">{{ $isService ? 'Descrizione del servizio' : 'Cosa comprende' }}</label>
                        <textarea class="app-field" id="option-description" name="description" rows="3" maxlength="2400">{{ $value('description', $option->description) }}</textarea>
                    </div>
                    <div>
                        <label for="option-exclusions">{{ $isService ? 'Condizioni del servizio' : 'Esclusioni e limiti' }}</label>
                        <textarea class="app-field" id="option-exclusions" name="exclusions" rows="3" maxlength="2400">{{ $value('exclusions', $option->exclusions) }}</textarea>
                    </div>
                </div>
            </section>

            <section class="amr-panel app-surface amr-option-section" aria-labelledby="option-publish-heading">
                <h2 id="option-publish-heading">Pubblicazione</h2>
                @if($isService)
                    <div>
                        <input type="hidden" name="is_available" value="0">
                        <label class="amr-check"><input type="checkbox" name="is_available" value="1" @checked($value('is_available', $option->is_available ?? true))><span>Disponibile per le nuove prenotazioni</span></label>
                        <p class="app-muted">Per sospendere temporaneamente il servizio, togli la spunta e salva.</p>
                    </div>
                @endif
                <div class="amr-option-submit">
                    <div>
                        <label for="option-published">Stato</label>
                        <select class="app-field" id="option-published" name="published">
                            <option value="0" @selected(!$value('published', $option->published))>Bozza</option>
                            <option value="1" @selected((bool) $value('published', $option->published))>Pubblicata su AMD Rent</option>
                        </select>
                    </div>
                    <button class="amr-button" type="submit">Salva configurazione</button>
                </div>
            </section>
        </form>
    </div>

    @include('amd-rent.options.franchise-preview-script')
</x-app-layout>
