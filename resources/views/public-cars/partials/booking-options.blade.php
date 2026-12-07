@php
    $standard = $bookingOptions['standard_protection'];
    $selectedIds = array_column($checkoutQuote['selected_extras'] ?? [], 'id');
    $money = fn (int $cents) => number_format($cents / 100, 2, ',', '.').' €';
@endphp

<section class="amd-booking-options" aria-labelledby="booking-options-title">
    <h2 id="booking-options-title">Protezione ed extra</h2>
    <div class="amd-option-panel amd-protection-panel amd-protection-standard">
        <div class="amd-protection-heading">
            @include('public-cars.partials.protection-artwork', ['protectionVariant' => 'standard'])
            <div class="amd-protection-heading-copy">
                <h3 class="amd-protection-badge">AMD Standard</h3>
                <p class="amd-option-price">Inclusa nel prezzo</p>
            </div>
        </div>
        @include('public-cars.partials.option-coverage', ['entries' => $standard['coverage']])
        @include('public-cars.partials.option-terms', ['option' => $standard])
    </div>

    @if($bookingOptions['extras'] !== [])
        @foreach(['plus' => 'Protezione aggiuntiva', 'service' => 'Accessori e servizi aggiuntivi'] as $extraKind => $groupLabel)
        @php $groupExtras = array_filter($bookingOptions['extras'], fn ($entry) => $entry['kind'] === $extraKind); @endphp
        @if($groupExtras !== [])
        <fieldset class="amd-options-list">
            <legend>{{ $groupLabel }}</legend>
            @foreach($groupExtras as $extra)
                <div @class(['amd-option-panel', 'amd-protection-panel amd-protection-plus' => $extraKind === 'plus'])>
                    @if($extraKind === 'plus')
                        <div class="amd-protection-heading">
                            @include('public-cars.partials.protection-artwork', ['protectionVariant' => 'plus'])
                            <div class="amd-protection-heading-copy">
                                <h3 class="amd-protection-badge">{{ $extra['name'] }}</h3>
                                @include('public-cars.partials.option-price', ['priceId' => 'booking-extra-price-'.$extra['id']])
                            </div>
                        </div>
                    @endif
                    <label class="amd-option-choice" for="booking-extra-{{ $extra['id'] }}">
                        <input id="booking-extra-{{ $extra['id'] }}" type="checkbox" name="extras[]" value="{{ $extra['id'] }}"
                               data-extra-price="{{ $extra['total_cents'] }}" data-extra-depositable="{{ $extra['depositable'] ? '1' : '0' }}"
                               @if($extraKind === 'plus') aria-describedby="booking-extra-price-{{ $extra['id'] }}" @endif
                               @checked(in_array($extra['id'], $selectedIds, true)) @disabled($readonlyOptions ?? false)>
                        <span>
                            <strong>{{ $extraKind === 'plus' ? 'Aggiungi '.$extra['name'] : $extra['name'] }}</strong>
                            @if($extraKind !== 'plus')
                                @include('public-cars.partials.option-price', ['priceId' => null])
                            @endif
                        </span>
                    </label>
                    @if($extra['price_unit'] === 'multiplier')
                        <p>Tariffa auto con AMD Plus <strong>{{ $money(($car['vehicle_rental_total_cents'] ?? $car['rental_total_cents'] ?? $car['total_cents']) + $extra['total_cents']) }}</strong> per il periodo.</p>
                    @endif
                    @if($extra['protection_type'] === 'reduction')
                        <table class="amd-coverage-comparison">
                            <thead><tr><th scope="col">Copertura</th><th scope="col">Standard</th><th scope="col">Con AMD Plus</th></tr></thead>
                            <tbody>
                                @foreach($extra['coverage'] as $key => $entry)
                                    <tr>
                                        <th scope="row">
                                            @if($key === 'rca')
                                                <abbr title="{{ $entry['label'] }}">RCA</abbr>
                                            @else
                                                {{ $entry['label'] }}
                                            @endif
                                        </th>
                                        <td>@include('public-cars.partials.coverage-amount', ['entry' => $standard['coverage'][$key]])</td>
                                        <td>@include('public-cars.partials.coverage-amount', ['entry' => $entry])</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @elseif($extra['protection_type'] === 'policy')
                        <p>Polizza assicurativa separata.</p>
                    @endif
                    @include('public-cars.partials.option-terms', ['option' => $extra])
                </div>
            @endforeach
        </fieldset>
        @endif
        @endforeach
        @unless($readonlyOptions ?? false)
            <noscript><p>{{ ($demoOptionsPreview ?? false) ? 'Attiva JavaScript per simulare la scelta di protezioni ed extra e vedere il totale aggiornato.' : 'Se selezioni degli extra, vedrai il totale aggiornato prima di confermare il pagamento o la richiesta.' }}</p></noscript>
        @endunless
    @endif
</section>
