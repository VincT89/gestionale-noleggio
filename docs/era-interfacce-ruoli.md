# ERA: interfaccia per ruolo

## Attivazione per i noleggiatori

Impostare la variabile nel file `.env` dell’installazione **ERA** (`era.amdmobility.it`). È una scelta unica per tutti i noleggiatori.

| Valore | Effetto |
| --- | --- |
| `ERA_MODERN_FOR_RENTERS=false` | Menu e schermate classiche. Le nuove pagine operative sono bloccate anche tramite URL diretto. |
| `ERA_MODERN_FOR_RENTERS=true` | Nuovo ERA per gli utenti attivi con ruolo `renter` e organizzazione di tipo noleggiatore attiva. |

Se la variabile manca o contiene un valore non riconosciuto, resta attiva la versione classica. Dopo un cambio, se Laravel usa la configurazione in cache, eseguire `php artisan config:clear` nell’installazione ERA (in Plesk, campo Artisan, `config:clear`). Ricaricare la pagina. Per tornare alla versione classica impostare `false` e ripetere la stessa procedura. La scelta non modifica dati, ruoli o permessi.

## Comportamento

- L'utente con ruolo `admin` vede l'interfaccia aggiornata e gestisce AMD Rent, prenotazioni pubbliche, richieste, tipi di veicolo, luoghi serviti, raggi, costi e impostazioni.
- Con il nuovo ERA, i noleggiatori con `rentals.viewAny` vedono la panoramica, le prenotazioni e le pratiche della propria organizzazione. Per gestire le pratiche e i relativi preventivi e documenti serve anche `rentals.create`. Le pratiche da assegnare rimangono riservate agli Admin.
- Gestione dei segmenti, anteprima interna del catalogo, impostazioni, protezioni ed extra, assegnazione delle pratiche, modifica delle commissioni e verifica amministrativa dei pagamenti rimangono riservate agli Admin.
- In entrambe le versioni chi ha `vehicle_pricing.update` può gestire i propri luoghi di consegna. Solo gli Admin possono cambiare la classificazione di un luogo condiviso.
- Gli altri ruoli mantengono l’interfaccia classica. La variabile non concede il ruolo Admin.
- Il sito pubblico mantiene la propria interfaccia, anche in presenza di una sessione ERA.
- Autorizzazioni sui dati, controlli di disponibilità, gestione dei contratti e protezioni dei pagamenti rimangono condivisi. Un pagamento online in attesa impedisce modifiche al noleggio anche dall'interfaccia precedente; il noleggiatore viene indirizzato all'amministratore.

I testi dei campi **Costo km extra** e **Cauzione** sono condivisi tra i listini classici e quelli nuovi. Per AMD Rent entrambe le formule prevedono un massimo di 2.600 km mensili. La cauzione in sede è distinta dal noleggio e dal servizio di prenotazione online aggiuntivo del 10%.

## Implementazione e manutenzione

`App\Support\EraInterface` seleziona la vista ad ogni rendering, anche per Livewire. La selezione non viene memorizzata nel risolutore delle viste: cambiare utente non deve riutilizzare la presentazione dell'altro ruolo.

Le viste in `resources/views/era-classic`, il menu `config/era_classic_menu.php` e il foglio `public/era-classic/app-6If3uo48.css` derivano da `master` al commit `275cb4c7342a2d614fa9628b954789591ca83921`. Il CSS precedente è conservato separatamente perché le due versioni utilizzano versioni diverse di DaisyUI. `compatibility.css` contiene soltanto correzioni per menu e filtri su schermi stretti; il JavaScript applicativo resta condiviso.

Le viste di azioni, storico pagamenti e dati contratto restano condivise per conservare le protezioni Stripe e gli indirizzi concordati. Anche i miglioramenti funzionali della ricerca contratti e del riconoscimento delle checklist firmate restano attivi. Il campo descrittivo storico del veicolo non modifica l'associazione al tipo pubblico, riservata all'admin.

La configurazione `era.modern_for_renters` viene letta da `config/era.php`. Il middleware `RequireModernEra` limita le sezioni operative aperte ai noleggiatori. I controlli di `AmdRentAccess` e dei controller continuano a verificare permessi, ruolo e organizzazione anche per le richieste di modifica.

## Verifiche storiche del 15 ottobre 2026

Il comando `php tests/isolated-interface-checks.php` esegue PHPUnit senza `.env`, con SQLite in memoria, cache e sessioni di prova, email in memoria e viste compilate separate. I test che richiedono MySQL vengono saltati da questo comando: vanno eseguiti su un'istanza temporanea con database dedicato, mai su un database operativo.

Controllati nel browser separato a 1440 e 390 pixel: dashboard, veicoli, sedi, noleggi, creazione bozza, profilo, pagine AMD Rent e accessi vietati. Provati ricerca Livewire, menu mobile, schede del contratto, apertura/chiusura della finestra pagamenti e salvataggio/ripristino della commissione su dati sintetici. Compilazione Vite riuscita con destinazione temporanea, preservando gli asset locali già presenti.

Esito: 415 test SQLite e 136 test su un'istanza MySQL 8.0 temporanea superati, per 551 test distinti. Le 42 combinazioni pagina/ruolo/larghezza controllate nel browser non hanno mostrato errori HTTP inattesi, errori JavaScript o overflow della pagina; le tabelle larghe conservano lo scorrimento nel proprio contenitore. Verificate inoltre 14 aperture delle schede contratto tramite Livewire.

La separazione per ruolo non sostituisce il collaudo di rilascio: il backend aggiornato e le migrazioni AMD Rent già presenti nel branch devono essere verificati insieme su una copia del database prima del deploy. Questo intervento non aggiunge migrazioni e non certifica ancora la configurazione di produzione o i pagamenti Stripe reali.
