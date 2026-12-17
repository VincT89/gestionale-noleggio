# AMD Rent: prenotazioni, consegne e lungo termine

## Rilascio delle condizioni approvate — 4 dicembre 2026

Questa sezione descrive il nuovo comportamento preparato in locale su `dev_modifiche`. Non attesta la pubblicazione sui siti né l'esecuzione di migrazioni sul database operativo. Le percentuali e le regole della documentazione storica più sotto non vanno applicate alle nuove prenotazioni.

### Preparazione del rilascio

Prima delle operazioni autorizzate di pubblicazione, verificare una copia recente e ripristinabile del database condiviso, degli storage e della configurazione dei due siti. Conservare la chiave applicativa esistente. Non includere database, storage privati, file di configurazione con segreti o PDF sorgenti in Git o nei pacchetti di codice.

La nuova migrazione è `2026_12_04_120000_add_public_rental_category_to_vehicle_products_table.php`. Aggiunge una categoria pubblica nullable ai prodotti; non classifica i veicoli esistenti e non riscrive prenotazioni o condizioni congelate. Presuppone le migrazioni AMD Rent precedenti.

Coordinare i due rilasci: predisporre prima in ERA gli strumenti Admin e la nuova colonna, revisionare i dati commerciali, quindi aggiornare il pubblico. ERA usa `master`; il sito AMD Rent usa `dev_modifiche`. Aggiornare soltanto uno dei due checkout non aggiorna l'altro sito. Verificare sempre la configurazione effettiva di Plesk prima di operare.

Nel campo Artisan di Plesk che contiene già `php artisan`, verificare prima `migrate:status`. Solo se questa migrazione è `Pending`, eseguire:

```text
migrate --path=database/migrations/2026_12_04_120000_add_public_rental_category_to_vehicle_products_table.php --force
```

Sul database condiviso la migrazione va eseguita una sola volta. Se è già `Ran`, non va ripetuta dall'altro dominio. Non eseguire rollback o rimozioni delle colonne per tentativi: prima servono valutazione dei dati scritti dopo il rilascio e ripristino verificato.

### Revisione Admin prima di attivare il pubblico

- Assegnare esplicitamente a ciascun prodotto la categoria Standard, SUV oppure Luxury/speciali. Nomi, marche e vecchie etichette di segmento non determinano automaticamente la categoria. Le auto non classificate restano escluse dalle nuove offerte pubbliche.
- Verificare listini attivi, IVA, cauzione e tariffa esatta dei chilometri eccedenti. Per il pubblico sono ammesse la formula Standard da 100 km/giorno oppure quella senza limite giornaliero; entrambe riportano massimo 2.600 km mensili. Una tariffa extra mancante o un diverso limite giornaliero richiedono revisione prima della pubblicazione.
- Revisionare e salvare esplicitamente i supplementi delle nuove fasce di età: 21 anni, 22–23 anni, almeno 24 anni. Standard/SUV richiedono almeno 21 anni; Luxury/speciali almeno 24. Le vecchie regole 18–21/oltre 21 vengono conservate per lo storico, senza trasferirne automaticamente importi o assenza di supplementi alle nuove fasce. Patente e altri requisiti documentali restano da verificare prima della consegna.
- Verificare Standard, AMD Plus ed extra per i destinatari previsti. Nei nuovi preventivi AMD Plus è una riduzione contrattuale della responsabilità economica, non una polizza autonoma. Il supplemento del conducente aggiuntivo online è limitato a cinque giorni per ciascun periodo di 30 giorni.

Per le nuove prenotazioni online il cliente paga ad AMD il servizio aggiuntivo del 10%, calcolato sul noleggio e sui servizi selezionati, e al noleggiatore il costo del noleggio con i servizi. Per un noleggio inferiore a 30 giorni da 100 euro: 10 euro online e 100 euro al ritiro, totale 110. Questo servizio non è l'acconto storico del 15% e non cambia da solo la commissione configurata del noleggiatore. Per almeno 30 giorni il primo periodo è pagato al ritiro e i successivi anticipatamente ogni 30 giorni o secondo accordi scritti; il programma non ricava rate uguali dal totale del preventivo.

Le copie DEMO mantengono soltanto la categoria esplicita del prodotto sorgente. Un vecchio segmento non classificato resta da revisionare anche sulla copia. Non lanciare comandi demo per classificare o aggiornare veicoli reali.

### Documenti, conservazione e verifica

Il sito mostra l’integrazione per le prenotazioni online, le condizioni generali AMD Rent e l’Allegato A come immagini. Il cliente accetta la versione indicata nel modulo prima di inviare la richiesta o avviare il pagamento. I nuovi contratti online includono i 13 articoli ERA e i documenti accettati alla prenotazione. I nuovi contratti inseriti in ERA includono i 13 articoli ERA e l’Allegato A. La versione delle condizioni AMD Rent e dei 13 articoli ERA del 16 dicembre 2026 deriva dai due DOCX forniti. Le prenotazioni e i contratti già registrati conservano le proprie versioni.

La prenotazione registra lato server versione e data/ora dell'accettazione. URL, manifesti e immagini delle versioni accettate devono restare disponibili; una versione sconosciuta o un asset alterato interrompono il documento anziché sostituire le condizioni con quelle correnti. Nel pacchetto di codice includere `config/legal_documents_manifest.json`, le configurazioni e gli asset pubblici `public/legal-documents/`; questi PNG sono contenuti legali approvati del sito, distinti dai caricamenti privati dei clienti. I PDF originali restano fuori dal repository. La generazione riproducibile è in `tools/generate_legal_documents.py`: richiede sorgenti esterne con SHA256 approvati, Poppler 26.11.0 e pypdf 6.21.4; `--verify-only` controlla fonti, testi ERA e immagini senza riscriverli.

Dopo il rilascio verificare sul pubblico categoria/età, importi, accettazione e collegamento alla versione corretta; controllare anche una proposta di consegna precedente. Aprire i PDF prenotazione e contratto e verificare tutte le appendici, gli importi concordati e uno storico. Le immagini impediscono la selezione diretta del testo; i blocchi di copia e trascinamento sono deterrenti e non impediscono screenshot, OCR o salvataggio delle immagini pubbliche. Il cliente riceve una copia conservabile delle condizioni tramite i documenti della pratica.

Restano da chiarire il significato operativo di mese e frazioni di mese per il tetto di 2.600 km e la base del «20% versato» in caso di cancellazione imputabile al cliente. Non sono stati introdotti conteggi proporzionali, penali o rimborsi automatici per colmare queste ambiguità. La risposta del cliente prevede la restituzione del 10% per indisponibilità o altra causa imputabile ad AMD Point, ma non chiarisce quei due punti. Le decisioni sui singoli rimborsi restano da verificare e gestire espressamente.

### Collaudo di questa modifica

Il 4 dicembre 2026 sono stati verificati 452 test funzionali distinti con dati artificiali in memoria; un controllo sui collegamenti simbolici è stato saltato nell'ambiente Windows. Superati anche 12 controlli JavaScript, la build degli asset e i controlli di sintassi e delle differenze. Il collaudo ha usato il runner isolato che impedisce di caricare il vero `.env`; Stripe e gli altri servizi erano simulati.

Le pagine cliente sono state provate in Edge isolato a 1280 e 390 pixel, verificando importi, scelta Plus, data di nascita, documenti e assenza di scorrimento orizzontale. Il totale iniziale è stato controllato anche senza JavaScript. Ispezionati i PDF completi di prenotazione, contratto online e offline: appendici complete, una pagina raster per pagina, nessun testo degli articoli selezionabile. Il logo incorporato nel contratto viene ridimensionato per rimanere entro il limite esistente di salvataggio, senza alterare i sorgenti o le pagine legali. Questi controlli locali non attestano un pagamento Stripe reale né il rilascio su Plesk.

## Note storiche dell'implementazione iniziale

Le sezioni seguenti documentano lo stato e i collaudi precedenti. In particolare i riferimenti al 20%, ai vecchi rami e alla precedente ripartizione delle commissioni descrivono quella versione, non le regole nuove riportate sopra.

Implementazione sul branch `dev_vincenzo`. Il portale pubblico e il gestionale condividono dati e disponibilità; il marchio e gli accessi pubblici restano separati da AMD Mobility. Queste modifiche richiedono la migrazione `2026_09_24_100000_create_amd_rent_operations`.

## Cosa vede il cliente

La ricerca continua a usare luoghi configurati e listini attivi. Per ogni prodotto viene mostrata l’auto meno cara tra quelle disponibili per l’intero periodo: una vettura già prenotata o temporaneamente riservata per il pagamento viene esclusa, lasciando la successiva disponibile. Il supplemento per un indirizzo personalizzato non entra nel confronto iniziale perché deve ancora essere concordato.

Ricerca, risultati, dettaglio, prenotazione, guida e footer indicano il 20% online con Stripe e il saldo al ritiro. La cauzione rimane separata. Il ritorno dal sito Stripe non basta a confermare: la conferma dipende dal pagamento verificato dal server.

Il cliente può chiedere la consegna a hotel o altro indirizzo quando il noleggiatore abilita il servizio nel luogo selezionato. Invia una richiesta senza pagare né impegnare l’auto; il noleggiatore verifica l’indirizzo e propone un supplemento finale e una scadenza. Dal riepilogo firmato, il cliente può accettare la proposta, rivedere prezzo e disponibilità aggiornati e passare al pagamento. La riconsegna resta nel luogo selezionato nella ricerca: non è previsto un ritiro personalizzato a domicilio.

### Recupero di una consegna dopo un pagamento non riuscito

Dal riepilogo della richiesta, il cliente può usare **Riapri richiesta** quando Stripe ha rifiutato definitivamente l'apertura del pagamento oppure la scadenza è stata riconciliata, e il noleggio risulta annullato senza incassi. La conferma della prenotazione non riuscita contiene il collegamento alla richiesta originale. Lo stesso recupero è disponibile in ERA all'admin e al noleggiatore assegnato con permesso di gestione delle pratiche.

Il comando conserva supplemento, indirizzo e scadenza della proposta. La prenotazione precedente rimane nello storico e una voce della pratica ne conserva il riferimento e l'autore del recupero, quando è un operatore. Una proposta scaduta richiede ancora una nuova conferma del noleggiatore. La riapertura non prenota l'auto e non avvia Stripe: il cliente deve accettare un nuovo riepilogo, con prezzo e disponibilità ricontrollati anche al salvataggio.

Un clic ripetuto non ripete l'operazione; un modulo precedente non può scollegare un nuovo tentativo. Pagamenti pendenti, incassati, rimborsati o da verificare non possono essere riaperti con questo comando. Gli incassi manuali del contratto impediscono il recupero. Se un vecchio tentativo riceve una notifica tardiva di incasso, sono bloccati la creazione di nuove prenotazioni e la ripresa del pagamento di un tentativo successivo: occorre la verifica admin.

Il recupero vale anche per le richieste già bloccate prima di questo aggiornamento e non richiede una nuova migrazione. Il test DeliveryBookingRecoveryTest verifica recupero, scadenza invariata, ricalcolo del prezzo, indisponibilità sopraggiunta, accessi, moduli superati, invii ripetuti e incassi tardivi. Usa un database di prova e risposte Stripe simulate.

Il confronto tra riepilogo cifrato e modulo mantiene il controllo rigoroso di campi e valori, ma ignora l'ordine delle chiavi: MySQL può riordinare gli oggetti JSON salvati nelle proposte di consegna. Un test di regressione riproduce questo caso, che altrimenti impediva la conferma anche con date e luogo invariati.

Nel collaudo mirato del 29 settembre 2026 sono passati 104 test automatici (1.165 asserzioni), sei scenari concorrenti su MySQL 8.0.36 (39 asserzioni), sei controlli HTTP reali e 154 controlli d'interfaccia in Chrome isolato. Le schermate cliente e noleggiatore sono state ispezionate a 1.440, 390 e 320 pixel, provando riapertura, proposta scaduta, nuovo riepilogo, errore simulato, aggiornamento della proposta, tocco e tastiera. L'avviso dopo il pagamento fallito di una consegna rimanda alla richiesta originale. I dati erano dimostrativi; Stripe non era collegato. Le dimensioni smartphone sono emulate, non provate su un dispositivo fisico. Font e icone esterni del gestionale erano esclusi dalla rete di collaudo.

### Richieste di lungo termine

La pagina “Lungo termine” raccoglie recapiti, privato/azienda, auto desiderata, durata, chilometri e note. Crea una pratica da assegnare, senza pagamento Stripe e senza prenotare una vettura della flotta. Il cliente conserva il collegamento riservato al proprio riepilogo. Non sono stati inventati canoni, società fornitrici o offerte commerciali.

## Area di lavoro e permessi

Nel menu AMD Rent sono disponibili panoramica, prenotazioni e pagamenti, richieste/pratiche, luoghi serviti e impostazioni riservate all’admin. La navigazione interna distingue consegne personalizzate e lungo termine. Per i noleggiatori la tabella descrive il [nuovo ERA attivato con `ERA_MODERN_FOR_RENTERS=true`](era-interfacce-ruoli.md). Con la versione classica restano disponibili i propri luoghi di consegna secondo i permessi.

| Operazione | Admin | Noleggiatore attivo |
| --- | --- | --- |
| Consultare prenotazioni e richieste | Tutte | Solo della propria organizzazione |
| Gestire preventivi e documenti | Tutti | Solo delle pratiche assegnate, con permesso `rentals.create` |
| Assegnare una pratica | Sì | No |
| Impostare commissioni e classificazione dei luoghi condivisi | Sì | No |
| Gestire luoghi serviti e consegne | Tutti | Solo della propria organizzazione con `vehicle_pricing.update` |
| Consultare commissioni lungo termine | AMD Rent e noleggiatore | Solo la propria quota |
| Risolvere pagamenti da verificare | Sì | No |

Gli utenti inattivi, le organizzazioni inattive e i ruoli diversi da admin/renter non accedono alla nuova area operativa. Sul dominio pubblico restano esclusi gli accessi del gestionale. I documenti delle pratiche sono conservati in `storage/app/amd-rent-private`, fuori dal disco pubblico, e scaricati solo dopo il controllo dell’organizzazione. Il riepilogo del cliente non espone documenti privati, commissioni interne o note di verifica dei pagamenti.

Per il lungo termine si conservano preventivi distinti con società fornitrice, veicolo, canone, anticipo, durata, chilometri, IVA, validità e condizioni. Si seleziona il preventivo accettato, si allega il contratto firmato e si conclude la pratica indicando riferimento, data e conferma della firma in presenza. Le commissioni sono importi gestiti dall’admin, con stato prevista, maturata o liquidata. Non vengono prodotti contratti automatici con le società finanziarie né effettuati controlli di credito.

## Pagamenti e commissioni

Le nuove prenotazioni usano il conto Stripe di AMD Rent. Il 20% è una parte del prezzo del noleggio e rappresenta la commissione della piattaforma. Il gestionale registra l’incasso online una sola volta e lo considera nel saldo, senza applicare nuovamente la commissione sul pagamento base al ritiro. Gli importi rappresentano quanto pagato dal cliente, al netto di eventuali rimborsi; le commissioni tecniche di Stripe sul conto non vengono sottratte dal prezzo del contratto.

Le regole precedenti del gestionale restano applicate agli ulteriori incassi commissionabili, come chilometri extra, quando il veicolo è assegnato al noleggiatore. Per le prenotazioni AMD Rent, saldo base e chilometri extra vanno registrati separatamente. La percentuale degli extra viene fotografata alla chiusura, distinta dal 20% già incassato online. Le prenotazioni precedenti mantengono il metodo di pagamento accettato in origine.

La commissione sul supplemento di consegna è ancora da definire. Nelle impostazioni AMD Rent, un campo vuoto significa **non definita**: è possibile preparare le richieste e i preventivi, ma non pagarli. Inserire `0` è una scelta esplicita: nessuna commissione sul supplemento, che verrà pagato interamente al ritiro. Una percentuale diversa aggiunge la relativa quota al pagamento online. La condizione accettata viene congelata nella prenotazione.

Esempio soltanto dimostrativo: noleggio 300 €, consegna 30 €, commissione sulla consegna esplicitamente impostata a 0%. Online 60 €, saldo al ritiro 270 €. Il supplemento non diventa automaticamente gratuito.

Il pagamento riserva temporaneamente la vettura. Un rifiuto definitivo di apertura da parte di Stripe libera la riserva; un errore ambiguo non viene interpretato come un mancato pagamento. Il controllo pianificato riconcilia la scadenza con Stripe prima di liberarla; un errore di rete conserva la riserva. Le notifiche duplicate non generano nuovi incassi. Una notifica di pagamento tardiva non riattiva una prenotazione annullata e viene segnalata per verifica.

I rimborsi si eseguono dal pannello Stripe e vengono riportati come movimenti separati. Non si elimina l’incasso originale. Dopo un rimborso, la prenotazione richiede una verifica admin: dopo avere controllato Stripe e l’accordo col cliente, l’admin può mantenere una prenotazione ancora valida con saldo aggiornato, oppure annullarla dopo un rimborso completo se il noleggio non è iniziato. La decisione e la nota vengono conservate. Una prenotazione già annullata non viene riattivata. Non è stata impostata una politica automatica di annullamento o rimborso.

## Annullamenti dall’area cliente ed email operative

Dal dettaglio di una prenotazione confermata, il cliente con email verificata può richiedere l’annullamento prima del ritiro. Per la rinuncia volontaria al noleggio con quota di prenotazione già versata, il cliente conferma di aver letto l’importo che resta ad AMD. Se il noleggiatore ha segnalato un problema di consegna, il cliente descrive il problema.

In ERA, aprire **AMD Rent → Prenotazioni e pagamenti → Annullamenti → Solo richieste da gestire**. Il noleggiatore assegnato e gli amministratori vedono la richiesta. L’operatore apre il noleggio, verifica la causale e usa **Cancella**. ERA aggiorna la disponibilità quando viene registrato l’annullamento. Gli eventuali rimborsi seguono il flusso Stripe descritto sopra.

Per attivare gli avvisi dopo le migrazioni e la build:

- Configurare il trasporto `MAIL_*` e un mittente autorizzato sull’installazione AMD Rent. Impostare `APP_URL` e `AMD_RENT_DOMAIN` con l’origine pubblica corretta e `AMD_RENT_MANAGEMENT_URL` con l’URL HTTPS di ERA per i collegamenti operativi.
- Impostare `AMD_RENT_OUTBOUND_MAIL_ENABLED=true` su AMD Rent ed ERA e compilare `AMD_RENT_OUTBOUND_MAIL_STAFF_EMAIL` con la casella operativa AMD in entrambe le installazioni. Gli avvisi operativi ai noleggiatori usano l’email della loro organizzazione in ERA.
- Con un database condiviso e uno scheduler Plesk per dominio, usare le impostazioni qui sotto. Mantenere `php artisan schedule:run` attivo ogni minuto in entrambe le installazioni. Il comando `php artisan amd-rent:send-mail` usa la configurazione dell’installazione da cui viene eseguito.
- Provare i flussi con un archivio di collaudo e recapiti controllati. Verificare la consegna al cliente, al noleggiatore interessato e alla casella operativa AMD per i rispettivi eventi. Il riepilogo del comando distingue gli invii eseguiti dagli errori da riprovare e dagli invii che hanno esaurito i tentativi.

| Impostazione `.env` | ERA | AMD Rent con Stripe configurato |
| --- | --- | --- |
| `ERA_ASSIGNMENTS_SCHEDULE_ENABLED` | `true` | `false` |
| `AMD_RENT_CHECKOUT_EXPIRY_SCHEDULE_ENABLED` | `false` | `true` |
| `AMD_RENT_OUTBOUND_MAIL_WORKER` | `false` | `true` |

Dopo il rilascio, aggiornare la cache della configurazione su entrambi i domini. Con `php artisan schedule:list`, verificare che ERA elenchi le attività delle assegnazioni e AMD Rent quella di riconciliazione Stripe e quella di invio delle email.

## Configurazione prima dell’attivazione

Le credenziali operative non sono state inserite. `.env.example` documenta:

```dotenv
AMD_RENT_PAYMENT_MODE=stripe
AMD_RENT_STRIPE_SECRET=
AMD_RENT_STRIPE_WEBHOOK_SECRET=
AMD_RENT_STRIPE_LIVE=false
```

Usare inizialmente le chiavi dell’ambiente di test Stripe. La chiave segreta e il segreto del webhook vanno nel `.env` del server, mai nel repository o nei campi pubblici. `AMD_RENT_STRIPE_LIVE=true` richiede una chiave live e un webhook dello stesso ambiente. Senza configurazione valida, il portale non crea una nuova prenotazione a pagamento.

Configurare il webhook sul dominio pubblico, percorso `/amd-rent/stripe/webhook`. Eventi supportati: `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired`, `charge.refunded`. Checkout attualmente accetta carte; non usa metodi con conferma differita. Le notifiche sono validate con firma, importo, valuta, ambiente e riferimenti della prenotazione. Stripe non garantisce l’ordine degli eventi: il codice riconcilia anche un rimborso arrivato prima della conferma. Riferimenti: [webhook Stripe](https://docs.stripe.com/webhooks), [firma delle notifiche](https://docs.stripe.com/webhooks/signature), [Checkout](https://docs.stripe.com/api/checkout/sessions/create).

Il processo pianificato Laravel deve essere attivo ogni minuto (`php artisan schedule:run` nella cartella dell’applicazione). La riconciliazione con `amd-rent:expire-checkouts` va eseguita dall’installazione configurata per Stripe. Nei rilasci su due domini usare le impostazioni per dominio indicate sopra.

Per il rilascio, dopo il backup e con il database corretto selezionato: installare le dipendenze dal nuovo `composer.lock`, applicare le migrazioni e aggiornare cache e asset. I comandi sono:

```sh
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
```

Usare `composer install`, non soltanto `dump-autoload --no-dev`: l’installazione allinea davvero i pacchetti al lockfile e rigenera la discovery dei provider. Gli asset compilati sono inclusi in `public/build`; per rigenerarli in sviluppo è stato usato `node node_modules/vite/bin/vite.js build --configLoader native`.

La migrazione aggiunge tabelle e colonne; non modifica gli incassi precedenti. Dopo l’inserimento di nuovi pagamenti o documenti non usare un rollback del database come annullamento del rilascio: eliminerebbe i nuovi dati. Dominio, HTTPS, credenziali, processo pianificato e un pagamento/rimborso completo in ambiente Stripe di test vanno verificati sul server prima di abilitare gli incassi reali.

## Collaudo locale

`AmdRentOperationsTest` copre incassi, duplicati, scadenza, rimborsi fuori ordine, verifiche admin, disponibilità del prodotto, permessi, documenti riservati, lungo termine e preventivi di consegna. Il collaudo usa database separati e chiamate Stripe simulate: non certifica ancora un collegamento con il conto Stripe reale. Sono state verificate anche le pagine pubbliche e gestionali in un browser isolato a larghezze desktop e telefono.

Esito: 199 test funzionali (1.332 asserzioni), un test di integrazione MySQL con prenotazioni simultanee (61 asserzioni) e 8 test JavaScript superati. Build completata; sintassi di 71 file PHP e coerenza del lockfile verificate. Nel browser sono stati provati i moduli pubblici a 320, 390 e 1.440 pixel, le viste admin/noleggiatore e il saldo del noleggio dopo l’incasso online. Nello scenario dimostrativo da 60 €, il gestionale propone 48 € dopo i 12 € online.

Il controllo delle dipendenze del 24 settembre 2026 segnala 47 avvisi di sicurezza in 14 pacchetti runtime già presenti. Il confronto dei lockfile conferma che questa modifica aggiunge soltanto `stripe/stripe-php`, per il quale non sono riportati avvisi. Gli altri pacchetti non sono stati aggiornati in questa modifica: le segnalazioni richiedono un intervento sulle dipendenze prima dell’esposizione pubblica con incassi reali.

Non sono stati eseguiti push, deploy o modifiche al database operativo locale.
