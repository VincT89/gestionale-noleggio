<x-app-layout>
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-white">Protezione ed extra</h1>
    </x-slot>

    <div class="amr">
        <x-amd-rent-nav />
        @include('amd-rent.feedback')

        <form class="amr-panel app-surface amr-filter" method="get" action="{{ route('amd-rent.options.index') }}">
            <div>
                <label for="option-organization">Noleggiatore</label>
                <select class="app-field" id="option-organization" name="organization_id" required>
                    <option value="">Scegli il noleggiatore</option>
                    @foreach($organizations as $renter)
                        <option value="{{ $renter->id }}" @selected($organization?->id === $renter->id)>{{ $renter->name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="amr-button">Apri configurazione</button>
        </form>

        @if($organization)
            <div class="amr-options-heading">
                <h2>{{ $organization->name }}</h2>
                <p class="app-muted">Per Standard e Plus vale prima la configurazione della singola auto, poi quella del gruppo, infine quella del noleggiatore.</p>
            </div>

            @foreach(\App\Models\AmdRentOption::KINDS as $kind => $label)
                @php
                    $items = $optionsByKind[$kind];
                    $description = match ($kind) {
                        'standard' => 'Inclusa nel noleggio. Scegli le coperture di base. Gli importi delle franchigie arrivano dalle schede delle auto.',
                        'plus' => 'Riduce automaticamente le franchigie delle coperture Standard. Qui imposti il prezzo del supplemento.',
                        'service' => 'Accessori e servizi che il cliente può aggiungere, come seggiolino o seconda guida.',
                    };
                @endphp
                <section id="options-{{ $kind }}" class="amr-panel app-surface amr-option-group" data-kind="{{ $kind }}" aria-labelledby="heading-{{ $kind }}">
                    <div class="amr-option-group-head">
                        <div>
                            <h3 id="heading-{{ $kind }}">{{ $kind === 'service' ? 'Servizi extra' : $label }}</h3>
                            <p class="app-muted">{{ $description }}</p>
                        </div>
                        <a class="amr-button" href="{{ route('amd-rent.options.create', [$organization, $kind]) }}">Aggiungi {{ $label }}</a>
                    </div>
                    @forelse($items as $option)
                        @php
                            $state = !$option->published ? 'Bozza' : ($kind === 'service' && !($option->is_available ?? true) ? 'Sospeso' : 'Pubblicata');
                        @endphp
                        <div class="amr-option-record">
                            <div>
                                <a class="amr-link font-semibold" href="{{ route('amd-rent.options.edit', $option) }}">{{ $option->name }}</a>
                                <div class="app-muted">
                                    @if($option->vehicle_id)
                                        {{ $option->vehicle ? trim($option->vehicle->make.' '.$option->vehicle->model).' — '.$option->vehicle->plate : 'Veicolo non disponibile' }}
                                    @elseif($option->vehicle_product_id)
                                        {{ $option->product ? 'Gruppo '.$option->product->name : 'Gruppo non disponibile' }}
                                    @else
                                        Tutte le auto del noleggiatore
                                    @endif
                                </div>
                            </div>
                            <span class="amr-option-cost">
                                @if($kind === 'standard')
                                    Inclusa nel noleggio
                                @elseif($option->price_unit === 'multiplier' && $option->price_multiplier_bps !== null)
                                    Tariffa auto ×{{ rtrim(rtrim(number_format($option->price_multiplier_bps / \App\Models\AmdRentOption::MULTIPLIER_SCALE, 4, ',', ''), '0'), ',') }}
                                @elseif(in_array($option->price_unit, ['day', 'rental'], true) && $option->price_cents !== null)
                                    {{ number_format($option->price_cents / 100, 2, ',', '.') }} € {{ $option->price_unit === 'day' ? 'al giorno' : 'a noleggio' }}
                                @else
                                    Prezzo da definire
                                @endif
                            </span>
                            <span class="amr-option-state" data-published="{{ $state === 'Pubblicata' ? 'yes' : 'no' }}">{{ $state }}</span>
                        </div>
                    @empty
                        <p class="amr-option-empty app-muted">Nessuna configurazione per questa voce.</p>
                    @endforelse
                    @if($items->hasPages())
                        {{ $items->links() }}
                    @endif
                </section>
            @endforeach
        @endif
    </div>
</x-app-layout>
