@if($booking->hasPendingCancellation())
    <div class="amd-account-notice" role="status">
        <strong>Annullamento richiesto</strong>
        <p>Abbiamo ricevuto la tua richiesta il {{ $booking->cancellation_requested_at->format('d/m/Y') }}. Qui potrai seguirne l’esito.</p>
    </div>
@elseif($booking->canRequestCancellation())
    <details class="amd-account-cancellation" id="annullamento" @if($errors->cancellation->any()) open @endif>
        <summary class="amd-button amd-button-secondary">Richiedi annullamento</summary>
        <form class="amd-account-form" method="post" action="{{ route('public-account.booking.cancellation.store', $booking->reference) }}">
            @csrf
            <p>AMD Rent e il noleggiatore verificheranno la richiesta. L’annullamento sarà effettivo dopo la conferma.</p>
            @if($errors->cancellation->any())
                <div class="amd-errors" role="alert"><ul>
                    @foreach($errors->cancellation->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul></div>
            @endif
            <div class="amd-field">
                <label for="cancellation-reason">Motivo</label>
                <select id="cancellation-reason" name="reason" required>
                    <option value="">Scegli il motivo</option>
                    @foreach(\App\Models\PublicBooking::CANCELLATION_REQUEST_REASONS as $value => $label)
                        <option value="{{ $value }}" @selected(old('reason') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="amd-field">
                <label for="cancellation-note">Dettagli della richiesta</label>
                <textarea id="cancellation-note" name="note" rows="3" maxlength="1000" aria-describedby="cancellation-help">{{ old('note') }}</textarea>
                <small class="amd-booking-help" id="cancellation-help">Se hai avuto un problema con la consegna, descrivi cosa ti ha comunicato il noleggiatore.</small>
            </div>
            @if($booking->requiresCancellationFeeAcknowledgement())
                <label class="amd-booking-accept">
                    <input type="checkbox" name="acknowledge_fee" value="1" @checked(old('acknowledge_fee'))>
                    <span>Se rinuncio al noleggio per scelta mia, ho compreso che AMD trattiene i {{ number_format(($booking->online_paid_cents - $booking->refunded_cents) / 100, 2, ',', '.') }} € del servizio di prenotazione.</span>
                </label>
            @endif
            <div><button class="amd-button" type="submit">Invia richiesta di annullamento</button></div>
        </form>
    </details>
@endif
