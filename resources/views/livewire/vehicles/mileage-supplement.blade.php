@if(auth()->user()->hasRole('admin'))
    <fieldset class="sm:col-span-2 rounded border p-4" @disabled(!$this->canEdit)>
        <legend class="px-2 font-semibold">Chilometraggio su AMD Rent</legend>
        <label class="flex items-center gap-2">
            <input type="checkbox" wire:model.live="offer_free_mileage">
            <span>Offri Formula Libera con supplemento</span>
        </label>
        <p class="mt-2 text-sm app-muted">Attivando la scelta, la Standard da 100 km al giorno diventa la formula inclusa. Il cliente può scegliere la Libera anche per un giorno. Resta il massimo di 2.600 km mensili per entrambe.</p>
        @if($offer_free_mileage)
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="free-mileage-price" class="block text-sm font-medium">Supplemento Formula Libera (€ IVA inclusa)</label>
                    <input id="free-mileage-price" type="number" step="0.01" min="0.01" wire:model="free_mileage_eur"
                           class="mt-1 w-full rounded border-gray-300 dark:bg-gray-900 dark:border-gray-700">
                    @error('free_mileage_eur')<p role="alert" class="text-sm text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="free-mileage-unit" class="block text-sm font-medium">Modalità di calcolo</label>
                    <select id="free-mileage-unit" wire:model="free_mileage_unit" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-900 dark:border-gray-700">
                        <option value="day">Al giorno</option>
                        <option value="rental">Fisso per noleggio</option>
                    </select>
                    @error('free_mileage_unit')<p role="alert" class="text-sm text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
            <p class="mt-2 text-sm app-muted">Il supplemento si paga al noleggiatore e rientra nel calcolo del servizio online del 10%. Indica separatamente il costo km extra.</p>
        @endif
    </fieldset>
@elseif($offer_free_mileage)
    <p class="sm:col-span-2 text-sm">AMD Rent offre 100 km al giorno oppure la Formula Libera con supplemento. La configurazione è gestita dall’amministratore.</p>
@endif
