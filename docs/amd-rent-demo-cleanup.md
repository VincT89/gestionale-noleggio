# Pulizia dei dati dimostrativi AMD Rent

Il comando `amd-rent:demo-cleanup` opera su un solo noleggiatore DEMO, indicato tramite ID. Non viene avviato da migrazioni, seeder o operazioni di pubblicazione. Senza `--apply` esegue soltanto letture.

Negli esempi, sostituire `ID_DEMO` con l’ID verificato nell’ambiente di destinazione. Nel campo Artisan di Plesk che contiene già il prefisso `php artisan`, inserire soltanto la parte successiva a quel prefisso.

## Preparare una demo autonoma con 30 auto artificiali

La modalità `--ready` prepara soltanto un profilo DEMO dedicato, con 10 auto artificiali Standard, 10 SUV e 10 Luxury, tre segmenti, 30 listini e i tre gruppi di ritiro dimostrativi di Bari. Non copia né riclassifica le auto originali. Tariffe, categorie e supplementi proposti sono esempi espliciti, mostrati nell'anteprima e successivamente modificabili dai listini e dai segmenti in ERA.

Prima controllare l'anteprima, senza scritture:

Da **Esplora questa auto**, nella demo si possono selezionare AMD Plus, seggiolino e catene da neve: il totale, il servizio di prenotazione del 10% e l'importo del noleggio si aggiornano anche sul telefono. Le scelte sono una simulazione nella pagina; non vengono salvate e non avviano prenotazioni o pagamenti. Per questa interazione non occorre rieseguire la preparazione dei dati già presenti.

```text
amd-rent:demo-fleet "DEMO AMD Rent" --ready
```

Verificare il nome esatto del destinatario, l'ambiente e gli elementi proposti. Copiare l'impronta completa, quindi usare gli stessi argomenti aggiungendo la conferma:

```text
amd-rent:demo-fleet "DEMO AMD Rent" --ready --apply --confirm=IMPRONTA_COMPLETA
```

Se il profilo non esiste, la creazione avviene soltanto con `--apply` dopo la conferma. Se il nome identifica un profilo di vecchie copie o una flotta mista, non convertirlo: scegliere un nuovo nome DEMO distinto e ripetere l'anteprima. Una nuova esecuzione riconosce le fixture già preparate e conserva le personalizzazioni; situazioni non riconosciute o dati operativi richiedono verifica e non vengono corretti per supposizione. Le auto demo non possono creare prenotazioni o pagamenti reali.

Per un'eventuale pulizia utilizzare l'ID effettivamente assegnato al profilo, riportato nel riepilogo, senza presumere che sia 14. La pulizia riconosce esclusivamente le tre identità `ready-v1-standard`, `ready-v1-suv`, `ready-v1-luxury`, con targhe derivate dai rispettivi marker completi e VIN vuoto, e la sede `ready-v1-bari` con manifesto JSON versione 1 valido. Restano attivi tutti i controlli su appartenenze, collegamenti condivisi, modifiche dell'anteprima e riferimenti operativi. I comandi di pulizia sottostanti non vengono eseguiti dalla preparazione della demo.

## Comandi su Plesk per DEMO AMD Rent

Il destinatario previsto per questa demo è **DEMO AMD Rent, ID 14**. Prima dell’utilizzo, il nuovo comando deve essere già pubblicato su `amdrent.it` dal ramo `dev_modifiche`.

Aprire **Plesk → amdrent.it → Laravel Toolkit → Artisan**. I comandi seguenti sono già scritti senza il prefisso `php artisan`, presente nel campo del pannello.

Per controllare l’anteprima senza modificare dati o file:

```text
amd-rent:demo-cleanup 14
```

Verificare che il riepilogo indichi **14 — DEMO AMD Rent**, il sito e il database corretti, gli ID previsti e nessun motivo di blocco. Conservare il riepilogo e copiare il valore completo indicato come **Impronta**.

Solo dopo il via libera del cliente e un backup recente del database condiviso e delle foto, per applicare la pulizia:

```text
amd-rent:demo-cleanup 14 --apply --confirm=IMPRONTA
```

Sostituire `IMPRONTA` con il valore completo restituito dall’anteprima appena verificata. Il testo `IMPRONTA` è un segnaposto, non un valore da lasciare nel comando. Se l’anteprima segnala blocchi o cambia, fermarsi e verificare il nuovo riepilogo.

La pulizia riguarda le copie demo riconosciute del noleggiatore 14. Il profilo DEMO viene conservato e disattivato; gli utenti vengono conservati. Eventuali fake senza contrassegni e foto nello storage separato di ERA richiedono un controllo distinto. La pulizia del database condiviso non va ripetuta automaticamente dall’altro dominio.

Per scegliere invece la sola disattivazione, conservando tutte le copie e le foto, generare prima l’anteprima specifica:

```text
amd-rent:demo-cleanup 14 --deactivate
```

Dopo il controllo e la conferma dell’operazione, usare l’impronta di questa anteprima:

```text
amd-rent:demo-cleanup 14 --deactivate --apply --confirm=IMPRONTA
```

Le impronte delle due operazioni sono diverse: quella della pulizia non può confermare la sola disattivazione, e viceversa.

## Anteprima

```text
php artisan amd-rent:demo-cleanup ID_DEMO
```

Mostra sito, database, destinatario, numero e ID dei record riconosciuti, riferimenti alle fotografie e motivi di eventuale blocco. Restituisce un’impronta da usare soltanto dopo aver controllato il riepilogo.

Le copie devono avere i contrassegni creati dalle procedure `demo-fleet` e `demo-insurance`. Il nome “DEMO” da solo non autorizza la cancellazione di auto o fotografie. Vecchi dati di prova inseriti manualmente e senza provenienza verificabile richiedono un esame separato.

## Disattivazione

```text
php artisan amd-rent:demo-cleanup ID_DEMO --deactivate
```

Anche questa è un’anteprima. Propone soltanto di disattivare il profilo DEMO, conservando veicoli, listini, account e fotografie. Il catalogo pubblico esclude i noleggiatori disattivati.

## Applicazione futura

Dopo il via libera del cliente, effettuare un backup recente del database condiviso e degli storage coinvolti, conservare il riepilogo e controllare tutti gli ID. Ripetere esattamente l’anteprima scelta aggiungendo:

```text
--apply --confirm=IMPRONTA
```

L’impronta deve corrispondere all’anteprima corrente, al tipo di operazione, al sito, al database, ai collegamenti e al contenuto delle foto. Se qualcosa è cambiato, occorre una nuova anteprima.

La pulizia completa rimuove le copie riconosciute di auto, assegnazioni, stati iniziali, listini e relative stagioni e fasce, sedi, collegamenti di consegna, punti di ritiro, segmenti, protezioni, accessori, eventuali offerte e fotografie verificate. Il profilo DEMO viene conservato e disattivato; gli utenti vengono conservati. Gli account creati da `DomainDemoSeeder`, i ruoli e le tabelle CARGOS non vengono classificati come dati fake.

Prenotazioni, noleggi anche archiviati, clienti, pratiche, documenti, dati operativi, collegamenti esterni o condivisi impediscono l’operazione. Vengono controllati anche i vincoli del database e i riferimenti nei riepiloghi storici. Motori di tabella non transazionali e trigger personalizzati sulle tabelle da modificare bloccano l’applicazione automatica.

## Fotografie e due domini

Il database può essere condiviso da ERA e dal pubblico, mentre i file possono risiedere in storage distinti. Il comando verifica esclusivamente lo storage locale dell’installazione da cui viene avviato. Un file principale mancante, uno storage remoto, percorsi non standard, collegamenti simbolici o cartelle utilizzate da altre foto bloccano la rimozione automatica delle copie. La sola disattivazione non richiede la cancellazione dei file.

Prima della pulizia definitiva verificare su Plesk come sono collegati gli storage dei due domini. Conservare gli ID, i dischi e i percorsi relativi mostrati dal riepilogo: eventuali altre copie fisiche dei file richiedono una verifica separata. Le immagini generiche dei modelli non vengono rimosse.

I file non vengono cancellati durante la transazione che rimuove i record della flotta. Dopo il commit viene eliminato soltanto l’elenco esatto delle foto verificate, controllandone di nuovo percorso e contenuto. Non vengono eseguite cancellazioni ricorsive generiche.

Se una foto non può essere eliminata, il profilo resta disattivato e i riferimenti alle foto ancora da completare vengono conservati nei metadati media con un’impronta firmata. Ripetere prima l’anteprima sullo stesso sito e poi, solo dopo il controllo, applicarla con la nuova impronta. File modificati o aggiunti, metadati alterati o un ambiente diverso richiedono una verifica manuale. Un errore sulle fotografie non va interpretato come un ripristino automatico dei record della flotta già rimossi.

## Collaudo locale

I test usano il runner `tests/isolated-booking-checks.php`, che evita il vero `.env`, e fixture SQLite in memoria con fotografie temporanee. Le cancellazioni simulate non operano sul database ERA o sui file dei siti online.

Il 7 dicembre 2026 la preparazione delle 30 auto e la relativa ricerca/pulizia hanno superato 116 test distinti (2.093 asserzioni); un test sui collegamenti simbolici è saltato su Windows. Il box ricerca è stato verificato in Edge isolato a 1280, 1024 e 390 pixel, provando selezione del luogo, età, date e indirizzo personalizzato, senza scorrimento orizzontale o errori JavaScript. Dopo l'applicazione autorizzata alla sola demo locale, la ricerca Bari Porto 17–18 dicembre 2026 con fascia 24+ ha restituito HTTP 200 e 30 auto disponibili. Questa verifica non attesta la pubblicazione online né l'operatività reale di Stripe.
