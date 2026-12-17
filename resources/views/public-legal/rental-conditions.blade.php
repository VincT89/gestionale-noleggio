@extends('layouts.public-cars')
@section('title', 'Condizioni della prenotazione AMD Rent')
@section('description', 'Consulta le condizioni generali di noleggio, le condizioni della prenotazione online e il tariffario degli addebiti accessori.')
@section('content')
<link rel="stylesheet" href="{{ asset('css/legal-documents.css') }}">
<section class="amd-section-inner amd-rental-documents" aria-labelledby="rental-conditions-title">
    <header class="amd-rental-documents-heading">
        <h1 id="rental-conditions-title">Condizioni della prenotazione</h1>
        <p>Consulta i documenti qui sotto prima di confermare. Puoi ingrandire le pagine con i comandi del browser.</p>
        <nav aria-label="Documenti di noleggio">
            @foreach($documents as $document)
                <a href="#document-{{ $document['id'] }}">{{ $document['title'] }}</a>
            @endforeach
        </nav>
    </header>
    <div data-legal-document-viewer>
        @foreach($documents as $document)
            <section id="document-{{ $document['id'] }}" class="amd-rental-document" aria-labelledby="heading-{{ $document['id'] }}">
                <h2 id="heading-{{ $document['id'] }}">{{ $document['title'] }}</h2>
                @foreach($document['pages'] as $page)
                    <figure class="amd-rental-document-page">
                        <figcaption>Pagina {{ $page['number'] }} di {{ count($document['pages']) }}</figcaption>
                        <img src="{{ asset($page['path']) }}" width="{{ $page['width'] }}" height="{{ $page['height'] }}"
                             alt="{{ $document['title'] }}, pagina {{ $page['number'] }} di {{ count($document['pages']) }}"
                             loading="{{ $loop->first ? 'eager' : 'lazy' }}" decoding="async" draggable="false">
                    </figure>
                @endforeach
            </section>
        @endforeach
    </div>
</section>
<script src="{{ asset('js/legal-documents.js') }}" defer></script>
@endsection
