@php
    $currentProduct = $product ?? null;
    $productValue = function ($key) use ($currentProduct) {
        $value = old($key, $currentProduct?->{$key} ?? '');
        return is_scalar($value) ? (string) $value : '';
    };
@endphp
<div><label for="product-name" class="block text-sm font-medium mb-1">Nome segmento</label><input id="product-name" name="name" value="{{ $productValue('name') }}" maxlength="120" required class="app-field w-full rounded border" @if($errors->has('name')) aria-invalid="true" @endif></div>
<div>
    <label for="product-public-category" class="block text-sm font-medium mb-1">Categoria per le prenotazioni AMD Rent</label>
    <select id="product-public-category" name="public_rental_category" class="app-field w-full rounded border" aria-describedby="product-category-help" @if($errors->has('public_rental_category')) aria-invalid="true" @endif>
        <option value="">Da definire</option>
        @foreach(\App\Models\VehicleProduct::PUBLIC_RENTAL_CATEGORIES as $category => $label)
            <option value="{{ $category }}" @selected($productValue('public_rental_category') === $category)>{{ $label }}</option>
        @endforeach
    </select>
    <p id="product-category-help" class="text-sm mt-1">I veicoli Luxury / speciali sono esclusi quando il conducente dichiara di essere neopatentato. Selezionala prima di rendere prenotabili queste auto su AMD Rent. Il nome del segmento resta quello scelto sopra.</p>
    @error('public_rental_category')<p class="text-sm mt-1 text-red-600">Scegli Standard, SUV oppure Luxury / speciali.</p>@enderror
</div>
<div><label for="product-description" class="block text-sm font-medium mb-1">Descrizione interna (facoltativa)</label><textarea id="product-description" name="description" rows="3" maxlength="2000" class="app-field w-full rounded border" aria-describedby="description-help">{{ $productValue('description') }}</textarea><p id="description-help" class="text-sm mt-1">Serve a riconoscere quali auto associare al segmento. Sul sito restano visibili le condizioni della singola offerta selezionata.</p></div>
