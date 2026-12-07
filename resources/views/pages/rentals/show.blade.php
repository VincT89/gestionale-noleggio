<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-white dark:text-gray-200 leading-tight">
                {{ __('Dettaglio noleggio') }}
            </h2>
        </div>
    </x-slot>

    <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-4 bg-white dark:bg-gray-800">
        @if(auth()->user()->hasRole('admin') && ($rental->contractSnapshot?->pricing_snapshot['mileage_policy'] ?? null) === \App\Services\AmdRent\MileageTerms::CURRENT)
            <p class="mb-4 rounded border border-amber-300 p-3">AMD Rent: massimo 2.600 km mensili. Verifica le eccedenze e la tariffa concordata prima di registrare l’addebito; il totale incluso per mesi parziali non è calcolato automaticamente.</p>
        @endif
        {{-- Scheda con Tabs + Action Drawer --}}
        <livewire:rentals.show :rental="$rental" />
    </div>
</x-app-layout>
