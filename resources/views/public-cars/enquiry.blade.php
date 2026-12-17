@extends('layouts.public-cars')
@section('title', 'Richiesta '.$case->reference)
@section('content')
@if($customerArea ?? false)@include('public-account.navigation')@endif
@if(session('status'))<div class="amd-account-notice" role="status">{{ session('status') }}</div>@endif
@php $money = fn ($cents) => number_format($cents / 100, 2, ',', '.').' €'; $customReturn = !empty($case->booking_context['return_address']); @endphp
<div class="amd-page-heading amd-photo-heading">
    <div><h1>{{ $case->type === 'delivery' ? ($customReturn ? 'La tua richiesta di ritiro e riconsegna' : 'La tua richiesta di consegna') : 'La tua richiesta di lungo termine' }}</h1><p>Riferimento <strong>{{ $case->reference }}</strong> · {{ $case->status_label }}</p></div>
    @include('public-cars.partials.context-photo', ['photoScene' => $case->type === 'delivery' ? 'delivery-request' : 'long-term-request'])
</div>
<section class="amd-detail-info amd-enquiry-summary"><h2>{{ $case->vehicle_request }}</h2><p>Salva questa pagina per seguire la tua richiesta. Se ci contatti, indica il riferimento {{ $case->reference }}.</p>
@if($errors->any())<div class="amd-errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($case->type === 'delivery')<p>Consegna richiesta: <strong>{{ $case->delivery_address }}</strong>.</p>
<dl class="amd-quote-lines" aria-label="Date del noleggio">
    @foreach(['pickup_at' => 'Ritiro', 'return_at' => 'Riconsegna'] as $dateField => $dateLabel)
        @if(!empty($case->booking_context['period'][$dateField]))<div><dt>{{ $dateLabel }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($case->booking_context['period'][$dateField])->format('d/m/Y H:i') }}</dd></div>@endif
    @endforeach
</dl>
@if($customReturn)<p>Riconsegna richiesta: <strong>{{ $case->booking_context['return_address'] }}</strong>.</p>
@else<p>Riconsegna presso {{ $case->booking_context['car']['public_location'] ?? $case->booking_context['car']['city'] }}. I riferimenti del noleggiatore saranno disponibili dopo l’ordine.</p>@endif
@include('public-cars.partials.selected-map-point', ['point' => $case->booking_context['delivery_destination'] ?? null])
@include('public-cars.partials.selected-map-point', ['point' => $case->booking_context['return_destination'] ?? null, 'pointType' => 'return'])
@include('public-cars.partials.agreed-options', ['terms' => $case->booking_context['car']])
@if($pricing = \App\Services\AmdRent\DeliveryQuotes::agreedDeliveryPricing($case->booking_context['car'], $case->delivery_fee_cents))
    <p>{{ $pricing['standard_return'] ? 'Consegna a indirizzo' : 'Consegna e ritiro a indirizzo' }}
       <strong>{{ $money($case->delivery_fee_cents) }}</strong> · @include('public-cars.partials.delivery-price-breakdown', ['pricing' => $pricing])</p>
@endif
@if($case->public_booking_id)<p><a class="amd-button" href="{{ $case->booking->confirmationUrl() }}">Apri la prenotazione</a></p>
@if(app(\App\Services\AmdRent\DeliveryBookingRecovery::class)->canReopen($case))
<p>Il pagamento della prenotazione precedente non è stato avviato oppure è scaduto. Puoi riaprire questa richiesta conservando la proposta di consegna e la sua scadenza. Prezzo e disponibilità saranno ricontrollati prima di un nuovo pagamento.</p>
<form method="post" action="{{ \Illuminate\Support\Facades\URL::signedRoute('public-enquiries.reopen', ['reference' => $case->reference]) }}">
    @csrf
    <input type="hidden" name="booking_id" value="{{ $case->public_booking_id }}">
    <input type="hidden" name="revision" value="{{ $case->revision }}">
    <button type="submit" class="amd-button amd-button-secondary">Riapri richiesta</button>
</form>
@endif
@elseif($case->status === 'quoted' && $case->quote_expires_at?->isFuture())
@php $proposedRental = \App\Services\AmdRent\DeliveryQuotes::proposedTotal($case->booking_context['car'], $case->delivery_fee_cents); $proposedTotal = \App\Services\AmdRent\BookingPaymentPolicy::customerTotal(array_replace($case->booking_context['car'], ['total_cents' => $proposedRental])); @endphp
<h3>La tua proposta: {{ $money($proposedTotal) }}</h3>
<p>{{ $money($proposedTotal / max(1, $case->booking_context['car']['days'])) }} al giorno in media. Consegna, ritiro e IVA inclusi. Cauzione separata.</p>
<p>Proposta valida fino al {{ $case->quote_expires_at->format('d/m/Y H:i') }}. Prezzo e disponibilità saranno ricontrollati nel riepilogo prima del pagamento.</p>
<form method="post" action="{{ \Illuminate\Support\Facades\URL::signedRoute('public-enquiries.accept', ['reference' => $case->reference]) }}">@csrf
<label class="amd-booking-accept"><input type="checkbox" name="accept_quote" value="1" required><span>Ho verificato auto, luoghi, date e importo della proposta.</span></label>
<button class="amd-button">Controlla il totale e prosegui</button></form>
<p><a href="{{ \Illuminate\Support\Facades\URL::signedRoute('public-enquiries.alternatives', ['reference' => $case->reference]) }}">Cerca un’altra auto dello stesso tipo</a></p>
@elseif($case->status === 'quoted' || $case->status === 'lost')
<h3>{{ $case->status === 'lost' ? 'Questa proposta non è disponibile' : 'La proposta è scaduta' }}</h3>
<p>Riparti dalle date e dai luoghi che hai già scelto. Potrai vedere le alternative prima di inviare una nuova richiesta.</p>
<a class="amd-button" href="{{ \Illuminate\Support\Facades\URL::signedRoute('public-enquiries.alternatives', ['reference' => $case->reference]) }}">Trova un’altra auto</a>
@else
<h3>La tua richiesta è arrivata</h3>
<p>Il noleggiatore deve verificare l’auto e gli appuntamenti. Quando la proposta sarà disponibile, potrai rivedere il prezzo e scegliere se prenotare. In questa fase l’auto deve ancora essere riservata e non paghi nulla.</p>
<p>Totale richiesto: <strong>{{ $money(\App\Services\AmdRent\BookingPaymentPolicy::customerTotal($case->booking_context['car'])) }}</strong>, consegna e ritiro inclusi. Cauzione separata.</p>
@endif
@else<p>{{ $case->duration_months }} mesi · {{ number_format($case->annual_km, 0, ',', '.') }} km/anno.</p><p>AMD Rent o il noleggiatore assegnato seguirà la tua richiesta. Potrai valutare la proposta e concludere il contratto di persona dopo la verifica dei documenti.</p>
@if(in_array($case->status, ['quoted', 'accepted', 'signed']))@foreach($case->quotes as $quote)<article class="amd-long-term-quote"><h3>{{ $quote->supplier }} · {{ $quote->vehicle }}</h3><p><strong>{{ $money($quote->monthly_cents) }}/mese</strong> · Anticipo {{ $money($quote->upfront_cents) }} · {{ $quote->vat === 'included' ? 'IVA inclusa' : 'IVA esclusa' }}</p><p>{{ $quote->months }} mesi · {{ number_format($quote->annual_km, 0, ',', '.') }} km/anno · Valido fino al {{ $quote->valid_until->format('d/m/Y') }}</p><p class="amd-description">{{ $quote->conditions }}</p></article>@endforeach @endif
@endif<p><a href="{{ route('public-site.support') }}">Informazioni e assistenza</a></p></section>
@if($customerArea ?? false)@include('public-account.documents')@endif
@include('public-account.invitation')
@endsection
