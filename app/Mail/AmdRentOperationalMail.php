<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Address, Attachment, Content, Envelope};

class AmdRentOperationalMail extends Mailable
{
    public function __construct(
        private readonly string $event,
        private readonly string $audience,
        private readonly array $payload,
        private readonly ?string $url,
        private readonly ?string $contractDraft = null,
    ) {}

    public function attachments(): array
    {
        return $this->contractDraft === null ? [] : [Attachment::fromData(
            fn () => $this->contractDraft, 'bozza-contratto-'.$this->payload['reference'].'.pdf',
        )->withMime('application/pdf')];
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), 'AMD Rent'),
            subject: $this->message()[0].' — '.$this->payload['reference'],
        );
    }

    public function content(): Content
    {
        [$heading, $customerCopy, $internalCopy] = $this->message();
        $customer = $this->audience === 'customer';
        $data = $this->payload;
        $booking = $data['record_type'] === 'booking';
        $details = array_filter([
            'Riferimento' => $data['reference'],
            'Auto' => $data['vehicle'] ?? null,
            'Ritiro' => $data['pickup'] ?? null,
            'Riconsegna' => $data['return'] ?? null,
        ], fn ($value) => filled($value));

        if ($this->event === 'booking_paid') {
            $details['Quota versata online'] = $this->money($data['amount_cents']);
            if (($data['refunded_cents'] ?? 0) > 0) {
                $details['Rimborso già registrato'] = $this->money($data['refunded_cents']);
            }
        }
        if ($this->event === 'refund_registered') {
            $details['Importo totale rimborsato'] = $this->money($data['refunded_cents']);
        }
        if (!$customer && ($data['has_special_requests'] ?? false) && in_array($this->event, ['booking_paid', 'delivery_requested'], true)) {
            $internalCopy .= ' Il cliente ha lasciato indicazioni particolari. Consultale in ERA prima di organizzare il ritiro.';
        }

        return new Content(
            view: 'emails.amd-rent-operational',
            text: 'emails.amd-rent-operational-text',
            with: [
                'heading' => $heading,
                'copy' => $customer ? $customerCopy : $internalCopy,
                'details' => $details,
                'url' => $this->url,
                'action' => $customer ? ($booking ? 'Apri il riepilogo' : 'Apri la richiesta') : 'Apri in ERA',
            ],
        );
    }

    private function message(): array
    {
        return match ($this->event) {
            'booking_paid' => [
                'Prenotazione confermata',
                'Abbiamo ricevuto il pagamento della quota online. Nel riepilogo trovi i dettagli del ritiro e i recapiti del noleggiatore.',
                'La quota online è stata pagata. Apri la prenotazione per verificare l’appuntamento e le condizioni del ritiro.',
            ],
            'booking_contract_draft' => [
                'Bozza del contratto di noleggio',
                'In allegato trovi la bozza del contratto. Al ritiro il noleggiatore verificherà i dati per la firma. Riceverai via email la copia firmata.',
                '',
            ],
            'cancellation_requested' => [
                'Richiesta di annullamento ricevuta',
                'Abbiamo ricevuto la tua richiesta. La prenotazione sarà aggiornata dopo la verifica.',
                'Il cliente ha chiesto di annullare la prenotazione. Apri la pratica per gestire la richiesta.',
            ],
            'booking_cancelled' => [
                'Prenotazione annullata',
                $this->cancellationCopy(),
                'L’annullamento è stato registrato. Nel gestionale trovi la causale e lo stato della quota online.',
            ],
            'booking_payment_review' => [
                'Pagamento da verificare',
                '',
                'La prenotazione richiede una verifica del pagamento. Controlla l’esito in ERA e su Stripe.',
            ],
            'refund_registered' => [
                'Rimborso registrato',
                'Stripe ha registrato un rimborso della quota online. Nel riepilogo puoi consultare l’importo e lo stato della prenotazione.',
                'Stripe ha registrato un rimborso della quota online. Controlla il pagamento e lo stato della prenotazione in ERA.',
            ],
            'delivery_requested' => [
                'Richiesta di consegna ricevuta',
                'Il noleggiatore verificherà l’indirizzo e la disponibilità. Potrai consultare la proposta e decidere se procedere al pagamento.',
                'È arrivata una richiesta di consegna personalizzata. Aprila in ERA per consultare i luoghi richiesti e preparare una proposta.',
            ],
            'delivery_quoted' => [
                'La tua proposta di consegna è pronta',
                'Consulta il supplemento e la scadenza della proposta. Se ti va bene, puoi passare alla prenotazione.',
                '',
            ],
            'delivery_declined' => [
                'Aggiornamento sulla tua richiesta di consegna',
                'La richiesta è stata archiviata. Puoi riaprirne il riepilogo per verificare le alternative disponibili.',
                '',
            ],
            'long_term_requested' => [
                'Richiesta di lungo termine ricevuta',
                'Abbiamo ricevuto la tua richiesta. Potrai consultare lo stato e i preventivi disponibili nel riepilogo.',
                'È arrivata una richiesta di lungo termine da assegnare. Puoi consultarla in ERA.',
            ],
            'long_term_assigned' => [
                'Richiesta di lungo termine assegnata',
                '',
                'Ti è stata assegnata una richiesta di lungo termine. Aprila in ERA per consultare i dettagli e preparare un preventivo.',
            ],
            'long_term_quoted' => [
                'Hai un nuovo preventivo di lungo termine',
                'Puoi vedere canone, durata, chilometri e condizioni nel riepilogo della tua richiesta.',
                '',
            ],
            'long_term_declined' => [
                'Aggiornamento sulla tua richiesta di lungo termine',
                'La richiesta è stata archiviata. Il riepilogo rimane disponibile per consultare lo stato.',
                '',
            ],
        };
    }

    private function cancellationCopy(): string
    {
        $data = $this->payload;
        if (($data['refunded_cents'] ?? 0) > 0) {
            return 'La prenotazione è stata annullata. Nel riepilogo trovi anche il rimborso registrato.';
        }
        if ($data['cause'] === 'customer' && $data['is_booking_service'] && ($data['amount_cents'] ?? 0) > 0) {
            return 'Come da condizioni di prenotazione, la quota versata online per il servizio di prenotazione resta ad AMD.';
        }
        if ($data['cause'] === 'supplier') {
            return 'Abbiamo registrato la mancata consegna. AMD sta verificando il rimborso della quota online.';
        }

        return 'L’annullamento è stato registrato. Per i dettagli puoi consultare il riepilogo della prenotazione.';
    }

    private function money(?int $cents): string
    {
        return number_format(($cents ?? 0) / 100, 2, ',', '.').' €';
    }
}
