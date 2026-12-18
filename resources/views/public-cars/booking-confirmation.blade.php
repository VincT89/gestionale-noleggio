@extends('layouts.public-cars')
@php
    $status = $booking->status_label;
    $confirmed = $status === 'Confermata';
    $documentLabel = $confirmed ? 'conferma' : 'riepilogo';
    $heading = match ($status) {
        'Confermata' => 'Prenotazione confermata',
        'Annullata' => 'Prenotazione annullata',
        'Annullata e rimborsata' => 'Prenotazione annullata e rimborsata',
        default => $status,
    };
@endphp
@section('title', $heading)
@section('content')
@if(request()->routeIs('public-account.*'))@include('public-account.navigation')@endif
<div class="amd-page-heading amd-photo-heading">
    <div>
    <h1>{{ $heading }}</h1>
    @if($confirmed)
        <p>Grazie per aver scelto AMD Rent. Il tuo noleggio è riservato per le date indicate. Qui trovi tutto per organizzare il ritiro.</p>
    @elseif($status === 'Noleggio terminato')
        <p>Grazie per aver viaggiato con AMD Rent. Qui puoi ritrovare il riepilogo e i documenti del tuo noleggio.</p>
    @elseif($status === 'Noleggio in corso')
        <p>Buon viaggio! Qui trovi i recapiti del noleggiatore e i dettagli della riconsegna.</p>
    @elseif($booking->payment_status === 'expired' || $booking->payment_status === 'failed')
        <p>La prenotazione non è confermata. {{ ($deliveryRequest ?? null) ? 'Riapri la richiesta di consegna per verificare la proposta.' : 'Torna alla ricerca per verificare le auto disponibili nelle tue date.' }}</p>
    @endif
    <p class="amd-booking-reference">Riferimento <strong>{{ $booking->reference }}</strong></p>
</div>
    @include('public-cars.partials.context-photo', ['photoScene' => 'confirmation'])
</div>
<div class="amd-detail">
    <section class="amd-detail-info" aria-label="Informazioni sulla prenotazione">
        @if(request()->routeIs('public-account.booking') && session('status'))
            <p class="amd-account-notice" role="status">{{ session('status') }}</p>
        @endif
        @if(session('payment_error'))<div class="amd-errors" role="alert">{{ session('payment_error') }}</div>@endif
        @if($booking->payment_status === 'pending')
            <h2>Vuoi completare la prenotazione?</h2>
            <p>L’auto è riservata temporaneamente. Se hai già pagato, verifica l’esito da qui. Se hai interrotto il pagamento, puoi riprenderlo.</p>
            <form method="post" action="{{ \Illuminate\Support\Facades\URL::signedRoute('public-bookings.pay', ['reference' => $booking->reference]) }}">@csrf<button class="amd-button">Verifica o riprendi il pagamento</button></form>
        @elseif($booking->payment_status === 'review')
            <div class="amd-errors" role="alert">Il pagamento è in verifica. Per conoscere l’esito, contatta l’assistenza con il riferimento della prenotazione. Evita un secondo pagamento.</div>
        @endif
        @if($deliveryRequest ?? null)
            <p>La proposta di consegna resta nella tua richiesta. Puoi riaprirla e verificare se è ancora possibile prenotare.</p>
            <p><a class="amd-button amd-button-secondary" href="{{ $deliveryRequest->publicUrl() }}">Torna alla richiesta di consegna</a></p>
        @endif
        @if(in_array($booking->status_label, ['Confermata', 'Noleggio in corso', 'Noleggio terminato'], true))
            @include('public-cars.partials.supplier-contacts')
        @else
            <h2>Il tuo noleggiatore</h2><p><strong>{{ $car['organization'] }}</strong></p>
        @endif
        @if($confirmed)
            <h2>Prima del ritiro</h2>
            <p>Tieni a portata di mano il riferimento e la patente del conducente. Il noleggiatore verificherà i documenti e completerà con te il contratto alla consegna.</p>
        @endif
        @include('public-cars.partials.cancellation-outcome')
        @if(request()->routeIs('public-account.booking'))
            @include('public-account.booking-cancellation')
        @endif
        @include('public-cars.partials.agreed-options', ['terms' => $car])
        <p>Hai bisogno di aiuto? Contatta <a href="{{ route('public-site.support') }}">Assistenza AMD Rent</a> indicando il riferimento {{ $booking->reference }}.</p>
        <p><a class="amd-button" href="{{ request()->routeIs('public-account.*') ? route('public-account.booking.pdf', ['reference' => $booking->reference, 'download' => 1]) : $booking->pdfUrl(true) }}">Scarica {{ $documentLabel }} PDF</a></p>
        <p><a class="amd-button amd-button-secondary" href="{{ request()->routeIs('public-account.*') ? route('public-account.booking.pdf', $booking->reference) : $booking->pdfUrl() }}" target="_blank" rel="noopener noreferrer">Stampa {{ $documentLabel }}</a></p>
        @if($legalVersion = $car['legal_documents']['version'] ?? null)
            <p><a href="{{ route('public-site.rental-conditions', ['version' => $legalVersion]) }}" target="_blank" rel="noopener noreferrer">Condizioni accettate e Allegato A (nuova scheda)</a></p>
        @endif
        <a class="amd-button amd-button-secondary" href="{{ route($routePrefix.'.index', $filters) }}">Torna alla ricerca</a>
    </section>
    <aside class="amd-quote" aria-labelledby="booking-summary-title">@include('public-cars.partials.booking-summary')</aside>
</div>
@include('public-account.invitation')
@endsection
