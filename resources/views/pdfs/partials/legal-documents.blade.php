@php
    $resolvedLegalDocuments = app(\App\Services\LegalDocuments::class)->pdfDocumentsForSnapshot($legalDocumentsSnapshot ?? null, $legalDocumentsContext ?? 'booking');
@endphp
@if($resolvedLegalDocuments !== [])
    <p style="font-size:8px; line-height:1.4; margin-top:12px; word-wrap:break-word;">
        Versione delle condizioni allegate: {{ $legalDocumentsSnapshot['version'] }}.
        @if(!empty($legalDocumentsSnapshot['accepted_at']))
            Accettata il {{ \Carbon\CarbonImmutable::parse($legalDocumentsSnapshot['accepted_at'])->setTimezone('Europe/Rome')->format('d/m/Y H:i:s') }} (ora italiana).
        @elseif(!empty($legalDocumentsSnapshot['booking_accepted_at']))
            Condizioni della prenotazione accettate il {{ \Carbon\CarbonImmutable::parse($legalDocumentsSnapshot['booking_accepted_at'])->setTimezone('Europe/Rome')->format('d/m/Y H:i:s') }} (ora italiana).
        @endif
    </p>
@endif
@foreach($resolvedLegalDocuments as $legalDocument)
    @foreach($legalDocument['pages'] as $legalPage)
        <div style="page-break-before:always; page-break-inside:avoid; margin:0; padding:0; line-height:0;">
            <img src="{{ $legalPage['data_uri'] }}" alt="{{ $legalDocument['title'] }}, pagina {{ $legalPage['number'] }}"
                 style="display:block; width:100%; height:auto; margin:0; padding:0;">
        </div>
    @endforeach
@endforeach
