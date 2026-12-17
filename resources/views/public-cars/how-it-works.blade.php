@extends('layouts.public-cars')
@section('title', 'Come funziona')
@section('main-class', 'amd-info-page')
@section('content')
<div class="amd-info-heading"><div class="amd-section-inner amd-photo-heading">
    <div>
    <h1>Prenotare con AMD Rent</h1>
    <p>Dal luogo di ritiro alla conferma: tutte le informazioni per scegliere la tua auto e prepararti al viaggio.</p>
</div>
    @include('public-cars.partials.context-photo', ['photoScene' => 'pickup'])
</div></div>
<div class="amd-section-inner amd-info-layout">
<aside class="amd-info-nav"><nav aria-label="In questa pagina">
    <h2>La tua prenotazione</h2>
    <ul>
        <li><a href="#luoghi-e-disponibilita">Luoghi e disponibilità</a></li>
        <li><a href="#prezzi-e-condizioni">Prezzi e condizioni</a></li>
        <li><a href="#conferma-e-ritiro">Conferma e ritiro</a></li>
        <li><a href="{{ route('public-site.support') }}">Informazioni e assistenza</a></li>
    </ul>
</nav></aside>
<article class="amd-information">
    <h2 id="luoghi-e-disponibilita">Luoghi serviti e auto disponibili</h2>
    <p>Scegli il luogo, le date e gli orari. Per il ritiro personalizzato, attiva l’opzione nella ricerca e inserisci un indirizzo oppure il nome dell’hotel o del B&B con il comune. Dopo aver scelto l’auto, scegli un punto di riconsegna servito oppure richiedi un altro luogo, per esempio un aeroporto.</p>
    <p>Vuoi ricevere l’auto in hotel? Conferma il punto di ritiro e scopri le auto che possono raggiungerti.</p>
    <p>Filtra per budget, numero di posti e cambio. Scegli l’auto, poi indica dove riconsegnarla: può essere un aeroporto o un altro indirizzo nella zona servita.</p>
    <p>Controlla separatamente il luogo di ritiro e quello di riconsegna nel riepilogo. Date e orari sono riferiti all’Italia.</p>
    <p>Se scegli Bari Aeroporto, Bari Porto o Bari Stazione, dopo il pagamento trovi i recapiti del noleggiatore nella conferma. Sarà lui a contattarti per concordare il punto d’incontro.</p>
    <h2 id="prezzi-e-condizioni">Importi e condizioni prima di prenotare</h2>
    <p>Il totale per le date scelte comprende l’IVA e il servizio di prenotazione AMD. La cauzione è indicata a parte e si versa in sede.</p>
    <h3>Come scelgo il chilometraggio?</h3>
    <p>La scheda dell’auto indica la formula inclusa. Quando sono disponibili entrambe, trovi già selezionata la Standard da 100 km al giorno. Puoi passare alla Formula Libera anche per un solo giorno e guidare senza limite giornaliero.</p>
    <p>Il supplemento della Libera può essere al giorno oppure fisso per l’intero noleggio. Prima di confermare vedi quanto costa per le tue date. Entrambe le formule prevedono un massimo di 2.600 km mensili. I chilometri extra si pagano al rientro alla tariffa indicata per l’auto scelta.</p>
    <h2 id="conferma-e-ritiro">Servizio di prenotazione e pagamento del noleggio</h2>
    <p>Il servizio di prenotazione online costa il 10% del noleggio e dei servizi selezionati, incluso AMD Plus. È aggiuntivo ed è incassato e fatturato separatamente da AMD. Per un noleggio breve da 100 €, versi 10 € online e paghi 100 € al ritiro: totale 110 €.</p>
    <p>Per i noleggi inferiori a 30 giorni paghi il noleggio e i servizi al ritiro. Per quelli di almeno 30 giorni paghi il primo periodo al ritiro; i pagamenti successivi sono anticipati ogni 30 giorni o secondo gli accordi scritti. La cauzione rimane separata.</p>
    <p>La conferma richiede disponibilità del veicolo, pagamento verificato e invio del codice di prenotazione. Il noleggiatore verifica i documenti del conducente prima della consegna. Scegli la fascia di età al ritiro e se il conducente è neopatentato. Le fasce 18–21, 22–26 e 27+ determinano l’eventuale supplemento. Per un neopatentato sono disponibili Standard e SUV. Al ritiro serve una patente valida da almeno 12 mesi e idonea al veicolo consegnato.</p>
    <p>Se vuoi rinunciare al noleggio, chiedi l’annullamento dall’area cliente almeno {{ \App\Models\PublicBooking::CANCELLATION_NOTICE_HOURS }} ore prima del ritiro.</p>
    <p>Se il cliente cancella la prenotazione, AMD trattiene il 10% già versato per il servizio di prenotazione. Il 10% viene restituito quando il problema è imputabile ad AMD Point, per esempio se il veicolo non è disponibile dopo la prenotazione. Le altre condizioni di cancellazione sono riportate nei documenti accettati.</p>
    <p><a href="{{ route('public-site.rental-conditions') }}">Leggi le condizioni di noleggio e l’Allegato A</a>.</p>
    <h2 id="consegna-personalizzata">Consegna e ritiro dove ti servono</h2>
    <p>Il prezzo comprende noleggio, consegna e ritiro: trovi un unico totale e la tariffa media giornaliera. I giorni sono periodi di 24 ore; una frazione aggiuntiva conta come un giorno. La cauzione resta separata.</p>
    <p>Prima invii la richiesta completa con auto, date, luoghi e recapiti. Il noleggiatore verifica la disponibilità e conferma gli appuntamenti. Dopo la conferma controlli il riepilogo e procedi al pagamento. Se la proposta non è disponibile, puoi scegliere un’altra auto dello stesso tipo.</p>
    <h2>Lungo termine</h2><p>Con il <a href="{{ route('public-site.long-term') }}">modulo dedicato</a> chiedi un preventivo per un privato o un’azienda. Seguiamo richiesta, proposte delle società e documenti. Il contratto viene concluso in presenza; la richiesta non comporta un pagamento online.</p>
    <p><a class="amd-button" href="{{ route('public-cars.index') }}">Cerca un’auto</a></p>
</article>
</div>
@endsection
