@if(filled($note))
    <aside class="amd-request-note" aria-label="Richieste particolari">
        <strong>Richieste particolari del cliente</strong>
        <p>{{ $note }}</p>
    </aside>
@endif
