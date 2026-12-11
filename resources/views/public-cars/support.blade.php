@extends('layouts.public-cars')
@section('title', 'Assistenza')
@section('main-class', 'amd-info-page')
@section('content')
<div class="amd-info-heading"><div class="amd-section-inner amd-photo-heading">
    <div>
    <h1>Assistenza per la tua prenotazione</h1>
    <p>Tieni a portata di mano il riferimento della prenotazione, le date e il nome del noleggiatore.</p>
</div>
    @include('public-cars.partials.context-photo', ['photoScene' => 'support'])
</div></div>
<div class="amd-section-inner amd-info-layout">
<aside class="amd-info-nav"><nav aria-label="Informazioni utili">
    <h2>Come possiamo orientarti</h2>
    <ul>
        <li><a href="#prenotazione-esistente">Hai già prenotato?</a></li>
        <li><a href="#contatti-amd-rent">Contatti AMD Rent</a></li>
        <li><a href="{{ route('public-site.how-it-works') }}">Come funziona la prenotazione</a></li>
    </ul>
</nav></aside>
<article class="amd-information">
    <h2 id="prenotazione-esistente">Hai già prenotato?</h2>
    <p>Nella conferma e nel PDF trovi il riferimento della prenotazione, i recapiti del noleggiatore e il luogo di ritiro. Per le aree standard di Bari sarà il noleggiatore a contattarti dopo il pagamento per concordare il punto d’incontro.</p>
    <p>Puoi riaprire il riepilogo nella tua <a href="{{ route('public-account.bookings') }}">area cliente</a>. Se hai prenotato come ospite, registrati con la stessa email e verificala per ritrovare la prenotazione.</p>
    <h2 id="contatti-amd-rent">Contatti AMD Rent</h2>
    @include('public-cars.partials.support-contacts', ['primaryButton' => true])
    <h2>Prima di prenotare</h2>
    <p>Consulta le condizioni dell’auto scelta e <a href="{{ route('public-site.how-it-works') }}">come funziona la prenotazione</a>. Il totale del noleggio e la cauzione sono mostrati separatamente nel riepilogo.</p>
    <p><a class="amd-button amd-button-secondary" href="{{ route('public-cars.index') }}">Torna alla ricerca</a></p>
</article>
</div>
@endsection
