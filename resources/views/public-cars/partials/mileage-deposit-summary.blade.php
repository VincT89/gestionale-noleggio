<dl class="amd-quote-lines">
    @if($showDepositAmount ?? true)
        <div><dt>Cauzione separata</dt><dd>{{ number_format($car['deposit_cents'] / 100, 2, ',', '.') }} €<br><span>Paga in sede</span></dd></div>
    @endif
    <div><dt>Chilometri inclusi</dt><dd>@if(\App\Services\AmdRent\MileageTerms::isCurrent($car))<span data-mileage-description>{{ \App\Services\AmdRent\MileageTerms::description($car) }}</span>@else{{ $car['km_per_day'] === null ? 'Illimitati' : $car['km_per_day'].' km/giorno' }}@if($car['km_per_day'] !== null)<br>{{ $car['km_per_day'] * $car['days'] }} km per il periodo @endif @endif</dd></div>
    @if(isset($car['free_mileage_offer']) && empty($demoOptions))
        <div><dt>Formula Libera facoltativa</dt><dd>+{{ \App\Services\AmdRent\MileageTerms::supplementLabel($car['free_mileage_offer']) }}<br>Sceglila in prenotazione</dd></div>
    @endif
    @if($car['km_per_day'] !== null || \App\Services\AmdRent\MileageTerms::isCurrent($car))
        <div><dt>Chilometri extra</dt><dd>{{ number_format($car['extra_km_cents'] / 100, 2, ',', '.') }} €/km<br><span>Da pagare in sede al rientro</span></dd></div>
    @endif
</dl>
