@if($booking->hasPendingCancellation())
    <div class="amr-notice">
        <strong>Annullamento richiesto dal cliente</strong>
        <p>{{ $booking->cancellation_requested_at->format('d/m/Y H:i') }} · {{ \App\Models\PublicBooking::CANCELLATION_REQUEST_REASONS[$booking->cancellation_request_reason] ?? 'Motivo da verificare' }}</p>
        @if(filled($booking->cancellation_request_note))
            <p class="amr-preline break-words">{{ $booking->cancellation_request_note }}</p>
        @endif
    </div>
@endif
