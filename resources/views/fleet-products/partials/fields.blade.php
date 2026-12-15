@php
    $currentProduct = $product ?? null;
    $productValue = function ($key) use ($currentProduct) {
        $value = old($key, $currentProduct?->{$key} ?? '');
        return is_scalar($value) ? (string) $value : '';
    };
@endphp
<div><label for="product-name" class="block text-sm font-medium mb-1">Nome segmento</label><input id="product-name" name="name" value="{{ $productValue('name') }}" maxlength="120" required class="app-field w-full rounded border" @if($errors->has('name')) aria-invalid="true" @endif></div>
<div>
    <label for="product-public-display-name" class="block text-sm font-medium mb-1">Nome visualizzato su AMD Rent</label>
    <input id="product-public-display-name" name="public_display_name" value="{{ $productValue('public_display_name') }}"
        maxlength="120" class="app-field w-full rounded border" aria-describedby="product-public-display-name-help" @if($errors->has('public_display_name')) aria-invalid="true" @endif>
    <p id="product-public-display-name-help" class="text-sm mt-1">Titolo facoltativo della scheda nei risultati di ricerca. Se lasci il campo vuoto, il titolo sarà il nome del modello seguito da «o similari».</p>
    @error('public_display_name')<p class="text-sm mt-1 text-red-600">{{ $message }}</p>@enderror
</div>
<div>
    <label for="product-public-category" class="block text-sm font-medium mb-1">Categoria per le prenotazioni AMD Rent</label>
    <select id="product-public-category" name="public_rental_category" class="app-field w-full rounded border" aria-describedby="product-category-help" @if($errors->has('public_rental_category')) aria-invalid="true" @endif>
        <option value="">Da definire</option>
        @foreach(\App\Models\VehicleProduct::PUBLIC_RENTAL_CATEGORIES as $category => $label)
            <option value="{{ $category }}" @selected($productValue('public_rental_category') === $category)>{{ $label }}</option>
        @endforeach
    </select>
    <p id="product-category-help" class="text-sm mt-1">I veicoli Luxury / speciali sono esclusi quando il conducente dichiara di essere neopatentato. Seleziona la categoria prima di rendere prenotabili queste auto su AMD Rent.</p>
    @error('public_rental_category')<p class="text-sm mt-1 text-red-600">Scegli Standard, SUV oppure Luxury / speciali.</p>@enderror
</div>
<div><label for="product-description" class="block text-sm font-medium mb-1">Descrizione interna (facoltativa)</label><textarea id="product-description" name="description" rows="3" maxlength="2000" class="app-field w-full rounded border" aria-describedby="description-help">{{ $productValue('description') }}</textarea><p id="description-help" class="text-sm mt-1">Serve a riconoscere quali auto associare al segmento. Sul sito restano visibili le condizioni della singola offerta selezionata.</p></div>
