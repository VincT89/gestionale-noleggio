@php
    $currentMode = $pricingService?->deliveryPricingMode() ?? 'fixed';
    $fixedFee = $pricingService?->custom_delivery_fee_cents;
    $perKmRate = $pricingService?->custom_delivery_rate_per_km_cents;
    $priceValue = function (string $field, ?int $cents) use ($restorePriceInput) {
        $default = $cents === null ? '' : (string) ($cents / 100);
        $value = $restorePriceInput ? old($field, $default) : $default;

        return is_scalar($value) ? $value : $default;
    };
    $mode = $priceValue('delivery_pricing_mode', null) ?: $currentMode;
    $mode = $mode === 'per_km' ? 'per_km' : 'fixed';
@endphp

<div class="grid gap-4 sm:grid-cols-2" x-data="{ pricingMode: @js($mode) }">
    <div>
        <label class="block mb-2" for="{{ $priceId }}-mode">Tipo di tariffa</label>
        <select class="app-field w-full" id="{{ $priceId }}-mode" name="delivery_pricing_mode" x-model="pricingMode">
            <option value="fixed" @selected($mode === 'fixed')>Prezzo fisso</option>
            <option value="per_km" @selected($mode === 'per_km')>Tariffa al km</option>
        </select>
    </div>
    <div x-show="pricingMode === 'fixed'">
        <label class="block mb-2" for="{{ $priceId }}">Prezzo di consegna e ritiro (€ IVA inclusa)</label>
        <input class="app-field w-full" id="{{ $priceId }}" name="custom_delivery_fee" type="number" min="0" max="100000" step="0.01"
               value="{{ $priceValue('custom_delivery_fee', $fixedFee) }}" x-bind:disabled="pricingMode !== 'fixed'" aria-describedby="{{ $priceId }}-fixed-help">
        <small id="{{ $priceId }}-fixed-help">Un importo per entrambi gli appuntamenti. Inserisci 0 se il servizio è gratuito.</small>
    </div>
    <div x-show="pricingMode === 'per_km'">
        <label class="block mb-2" for="{{ $priceId }}-per-km">Tariffa al km (€ IVA inclusa)</label>
        <input class="app-field w-full" id="{{ $priceId }}-per-km" name="custom_delivery_rate_per_km" type="number" min="0" max="100000" step="0.01"
               value="{{ $priceValue('custom_delivery_rate_per_km', $perKmRate) }}" x-bind:disabled="pricingMode !== 'per_km'" aria-describedby="{{ $priceId }}-km-help">
        <small id="{{ $priceId }}-km-help">Si conta la distanza in linea d’aria dalla partenza scelta alla consegna e all’eventuale ritiro a un indirizzo. La riconsegna in un punto standard conta 0 km.</small>
    </div>
</div>
