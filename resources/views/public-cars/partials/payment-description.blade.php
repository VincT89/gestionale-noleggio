@if(\App\Services\AmdRent\BookingPaymentPolicy::isService($car))
    <p>Il 10% è un servizio di prenotazione aggiuntivo incassato e fatturato separatamente da AMD. Il noleggio e i servizi selezionati si pagano al noleggiatore.</p>
    @if($car['days'] >= 30)<p>Al ritiro si paga il primo periodo; i pagamenti successivi sono anticipati ogni 30 giorni o secondo gli accordi scritti.</p>@endif
@endif
