<svg class="amd-home-route" data-home-route aria-hidden="true" focusable="false" fill="none" preserveAspectRatio="none">
    <path class="amd-home-route-bed" data-route-path></path>
    <path class="amd-home-route-line" data-route-path pathLength="1"></path>
</svg>
<section id="luoghi-di-ritiro" class="amd-home-pickup" aria-labelledby="pickup-heading" data-pickup-options>
    <div class="amd-section-inner amd-pickup-layout">
        <div class="amd-pickup-copy">
            <h2 id="pickup-heading">Il punto di partenza<br>lo scegli tu.</h2>
            <p class="amd-pickup-lead">Hai già un programma? Trova il ritiro che si adatta al tuo viaggio.</p>
            <div class="amd-pickup-tabs" data-pickup-tabs aria-label="Come vuoi ritirare l’auto" hidden>
                <button type="button" id="pickup-point-tab" data-pickup-tab="pickup-point">Punto di ritiro</button>
                <button type="button" id="pickup-address-tab" data-pickup-tab="pickup-address">Hotel o indirizzo</button>
            </div>
            <div class="amd-pickup-panel" id="pickup-point">
                <h3>Scendi. Ritira. Parti.</h3>
                <p>Cerca tra gli aeroporti, i porti, le stazioni e i punti serviti. Confronta le auto disponibili nelle tue date e scegli quella per te.</p>
                <a class="amd-button" href="#car-search" data-search-standard>Scegli il punto di ritiro</a>
            </div>
            <div class="amd-pickup-panel" id="pickup-address">
                <h3>Il tuo viaggio, dal tuo indirizzo.</h3>
                <p>Scrivi l’hotel, il B&B o un indirizzo. Scopri le auto che possono raggiungerti, scegli quella per il tuo viaggio e richiedi disponibilità.</p>
                <a class="amd-button" href="#car-search" data-search-hotel>Cerca dal tuo indirizzo</a>
                <small>Consegna e ritiro sono inclusi. La disponibilità viene confermata prima del pagamento. Puoi scegliere un altro punto per la riconsegna.</small>
            </div>
        </div>
        <div class="amd-pickup-gallery">
        <div class="amd-pickup-photos" aria-hidden="true">
            <figure class="amd-places-photo" data-home-photo>
                <img src="{{ asset('images/amd-rent-airport-pickup-v1-640.webp') }}" srcset="{{ asset('images/amd-rent-airport-pickup-v1-640.webp') }} 640w, {{ asset('images/amd-rent-airport-pickup-v1-1200.webp') }} 1200w" sizes="(max-width: 800px) calc(100vw - 40px), 55vw" alt="" width="1536" height="1024" loading="lazy" decoding="async">
            </figure>
            <figure class="amd-delivery-photo" data-home-photo>
                <img src="{{ asset('images/amd-rent-hotel-delivery-640.webp') }}" srcset="{{ asset('images/amd-rent-hotel-delivery-640.webp') }} 640w, {{ asset('images/amd-rent-hotel-delivery-1200.webp') }} 1200w" sizes="(max-width: 800px) calc(100vw - 40px), 55vw" alt="" width="1200" height="800" loading="lazy" decoding="async">
            </figure>
        </div>
        <p class="amd-photo-note">Immagini illustrative dei servizi di ritiro e consegna.</p>
        </div>
    </div>
</section>
<section class="amd-home-long-term" aria-labelledby="long-term-heading">
    <div class="amd-section-inner amd-home-long-term-layout">
        <figure class="amd-long-term-photo" data-home-photo><img src="{{ asset('images/amd-rent-rental-planning-640.webp') }}" srcset="{{ asset('images/amd-rent-rental-planning-640.webp') }} 640w, {{ asset('images/amd-rent-rental-planning-1200.webp') }} 1200w" sizes="(max-width: 700px) 100vw, 45vw" alt="Chiavi dell’auto, un taccuino e un telefono su una scrivania" width="1200" height="800" loading="lazy" decoding="async"></figure>
        <div class="amd-long-term-copy">
            <h2 id="long-term-heading">I tuoi programmi<br>vanno più lontano?</h2>
            <p>Per un’auto da tenere più a lungo, raccontaci cosa cerchi. Ricevi una proposta da valutare in base alle tue esigenze.</p>
            <a class="amd-button" href="{{ route('public-site.long-term') }}">Parliamo del tuo noleggio</a>
        </div>
    </div>
</section>
<section id="domande-frequenti" class="amd-home-answers" aria-labelledby="answers-heading">
    <div class="amd-section-inner amd-answers-layout">
        <div><h2 id="answers-heading">Parti con<br>le idee chiare.</h2><p>Le risposte utili, prima di scegliere.</p><a class="amd-text-link" href="{{ route('public-site.how-it-works') }}">Come funziona la prenotazione</a></div>
        <div class="amd-home-faq">
            <details><summary>Quanto pago per prenotare?</summary><div><p>Per il noleggio breve versi online il 10% aggiuntivo per il servizio di prenotazione, incassato da AMD. Il noleggio e i servizi selezionati si pagano al ritiro presso il noleggiatore. Per la consegna personalizzata attendi prima la conferma di disponibilità. La cauzione è separata.</p></div></details>
            <details><summary>Posso ricevere l’auto in hotel?</summary><div><p>Sì, dove il servizio è offerto. Cerca l’hotel o un indirizzo, scegli l’auto e invia la richiesta. Aspetta la conferma della disponibilità prima di pagare.</p></div></details>
            <details><summary>Posso riconsegnarla in un altro luogo?</summary><div><p>Con il ritiro personalizzato puoi scegliere un punto servito oppure richiedere un altro luogo, come un aeroporto o un hotel. Consegna e ritiro sono inclusi nel prezzo. Il noleggiatore confermerà auto e appuntamenti prima del pagamento.</p></div></details>
            <details><summary>Il prezzo comprende tutto?</summary><div><p>Il totale per le tue date comprende l’IVA, il servizio AMD del 10% e le opzioni che selezioni. Se richiedi la consegna a un indirizzo, comprende anche consegna e ritiro. La cauzione si versa a parte in sede. Gli eventuali chilometri extra si pagano al rientro.</p></div></details>
            <details><summary>Posso scegliere la formula chilometrica?</summary><div><p>Se l’auto offre entrambe le formule, è già selezionata la Standard da 100 km al giorno. Puoi scegliere la Libera senza limite giornaliero anche per un solo giorno. Prima di confermare vedi il supplemento, al giorno oppure fisso per l’intero noleggio. Per entrambe vale il massimo di 2.600 km mensili.</p></div></details>
            <details><summary>Devo creare un account?</summary><div><p>No. Puoi cercare, inviare la richiesta di consegna o prenotare dal sito pubblico senza registrarti.</p></div></details>
        </div>
    </div>
</section>
