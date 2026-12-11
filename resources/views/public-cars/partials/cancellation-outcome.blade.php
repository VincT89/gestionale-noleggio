@if($cancellation = $booking->cancellation_details)
    <p><strong>Cancellazione della prenotazione.</strong>
    @if($cancellation['cause'] === 'customer')
        Il cliente ha richiesto l’annullamento.
        @if($booking->online_paid_cents > 0 && !$booking->refunded_cents && \App\Services\AmdRent\BookingPaymentPolicy::isService($booking->quote_snapshot ?? []))
            La quota del servizio di prenotazione versata online resta ad AMD.
        @endif
    @elseif($cancellation['cause'] === 'supplier')
        La mancata consegna è stata segnalata dal noleggiatore. AMD verifica il rimborso della quota online.
    @else
        AMD verifica le circostanze della mancata consegna.
    @endif
    @if($booking->refunded_cents > 0)
        Rimborso registrato: {{ number_format($booking->refunded_cents / 100, 2, ',', '.') }} €.
    @endif
    </p>
@endif
