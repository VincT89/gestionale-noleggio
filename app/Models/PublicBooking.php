<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;
use App\Services\AmdRent\BookingPaymentPolicy;

class PublicBooking extends Model
{
    public const CANCELLATION_NOTICE_HOURS = 48;

    public const CANCELLATION_REQUEST_REASONS = [
        'customer' => 'Devo rinunciare al noleggio',
        'supplier' => 'Il noleggiatore ha segnalato un problema con la consegna',
    ];

    protected $guarded = ['id'];
    protected $hidden = ['request_hash', 'checkout_payload', 'checkout_url', 'stripe_session_id', 'stripe_payment_intent', 'payment_review_history'];
    protected $casts = [
        'quote_snapshot' => 'array', 'pickup_at' => 'datetime', 'return_at' => 'datetime',
        'accepted_at' => 'datetime', 'confirmation_email_sent_at' => 'datetime',
        'total_cents' => 'integer', 'deposit_cents' => 'integer',
        'online_due_cents' => 'integer', 'online_paid_cents' => 'integer', 'refunded_cents' => 'integer',
        'delivery_fee_cents' => 'integer', 'checkout_payload' => 'array', 'payment_expires_at' => 'datetime', 'paid_at' => 'datetime',
        'payment_review_history' => 'array', 'cancellation_details' => 'array',
        'cancellation_requested_at' => 'datetime',
    ];

    public function rental() { return $this->belongsTo(Rental::class)->withTrashed(); }
    public function organization() { return $this->belongsTo(Organization::class)->withTrashed(); }
    public function offer() { return $this->belongsTo(PublicRentalOffer::class, 'public_rental_offer_id'); }

    public function scopeAwaitingCancellation(Builder $query): Builder
    {
        return $query->whereNotNull('cancellation_requested_at')
            ->whereIn('payment_status', ['paid', 'pickup', 'review'])
            ->whereHas('rental', fn (Builder $rental) => $rental->withoutTrashed()->where('status', 'reserved')->whereNull('actual_pickup_at'));
    }

    public function hasPendingCancellation(): bool
    {
        return $this->cancellation_requested_at !== null && $this->reservedBeforeHandover()
            && in_array($this->payment_status, ['paid', 'pickup', 'review'], true);
    }

    public function canRequestCancellation(): bool
    {
        return $this->cancellation_requested_at === null && $this->reservedBeforeHandover()
            && $this->pickup_at->isFuture() && in_array($this->payment_status, ['paid', 'pickup'], true);
    }

    public function isCancellationNoticeTooShort(): bool
    {
        /** Calcola le ore effettive di preavviso anche quando cambia l’ora legale. */
        $minimumPickup = now()->utc()->addHours(self::CANCELLATION_NOTICE_HOURS);

        return $this->pickup_at->lt($minimumPickup);
    }

    public function requiresCancellationFeeAcknowledgement(): bool
    {
        return $this->online_paid_cents > $this->refunded_cents && BookingPaymentPolicy::isService($this->quote_snapshot ?? []);
    }

    private function reservedBeforeHandover(): bool
    {
        return $this->rental?->status === 'reserved' && !$this->rental->trashed() && $this->rental->actual_pickup_at === null;
    }

    public function confirmationUrl(): string
    {
        return URL::signedRoute('public-bookings.confirmation', ['reference' => $this->reference]);
    }

    public function pdfUrl(bool $download = false): string
    {
        return URL::signedRoute('public-bookings.pdf', ['reference' => $this->reference] + ($download ? ['download' => 1] : []));
    }

    public function shareableConfirmationUrl(): ?string
    {
        $url = $this->confirmationUrl();
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '' || $host === 'localhost'
            || !str_contains($host, '.') || preg_match('/\.(localhost|local|test|invalid|example)$/', $host)) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)
            && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        return $url;
    }

    public function shareText(): string
    {
        $car = $this->quote_snapshot;
        $confirmationUrl = $this->shareableConfirmationUrl();
        $service = BookingPaymentPolicy::isService($car);
        $pickup = $this->pickup_due_cents;
        $paymentText = $this->payment_method === 'stripe'
            ? ($service ? 'Servizio di prenotazione versato: ' : 'Quota online versata: ')
                .number_format(($this->online_paid_cents - $this->refunded_cents) / 100, 2, ',', '.')." EUR\n"
                .($pickup === null ? "Al ritiro si paga il primo periodo; i successivi anticipatamente ogni 30 giorni o secondo accordi scritti.\n"
                    : ($service ? 'Noleggio e servizi al ritiro: ' : 'Saldo previsto al ritiro: ')
                        .number_format($pickup / 100, 2, ',', '.')." EUR\n")
            : ($this->status_label === 'Confermata' ? "Pagamento al ritiro.\n" : '');
        return 'Prenotazione '.$this->reference.' - '.$this->status_label."\n"
            .'Noleggiatore: '.$car['organization']."\n".'Auto: '.$car['title']."\n"
            .'Ritiro: '.$this->pickup_at->format('d/m/Y H:i')."\n"
            .'Riconsegna: '.$this->return_at->format('d/m/Y H:i')."\n"
            .'Sede: '.$car['location'].' - '.$car['city']."\n"
            .'Totale concordato: '.number_format($this->customer_total_cents / 100, 2, ',', '.')." EUR\n"
            .($service ? 'Noleggio e servizi: '.number_format($this->total_cents / 100, 2, ',', '.')." EUR\n"
                .'Servizio di prenotazione: '.number_format($this->booking_service_cents / 100, 2, ',', '.')." EUR\n" : '')
            .'Cauzione separata: '.number_format($this->deposit_cents / 100, 2, ',', '.')." EUR\n"
            .$paymentText
            .($confirmationUrl ? 'Riepilogo della prenotazione: '.$confirmationUrl : 'Conserva il riferimento della prenotazione.');
    }

    public function emailComposeUrl(): string
    {
        return 'mailto:'.rawurlencode($this->email).'?subject='.rawurlencode('Prenotazione '.$this->reference)
            .'&body='.rawurlencode($this->shareText());
    }

    public function whatsappComposeUrl(): ?string
    {
        // Do not guess a country code for national numbers.
        $digits = preg_replace('/\D/', '', $this->phone);
        if (!str_starts_with(trim($this->phone), '+') || !preg_match('/^[1-9][0-9]{7,14}$/', $digits)) return null;
        return 'https://wa.me/'.$digits.'?text='.rawurlencode($this->shareText());
    }

    public function getStatusLabelAttribute(): string
    {
        if ($this->payment_status === 'pending') return 'In attesa di pagamento';
        if ($this->payment_status === 'expired') return 'Pagamento scaduto';
        if ($this->payment_status === 'failed') return 'Pagamento non avviato';
        if ($this->payment_status === 'review') return 'Pagamento da verificare';
        if ($this->payment_status === 'refunded') return 'Annullata e rimborsata';
        if (!$this->rental || $this->rental->trashed()) return 'Annullata';
        return match ($this->rental->status) {
            'cancelled', 'no_show' => 'Annullata',
            'in_use', 'checked_out' => 'Noleggio in corso',
            'checked_in', 'closed' => 'Noleggio terminato',
            default => 'Confermata',
        };
    }

    public function getBookingServiceCentsAttribute(): int
    {
        return BookingPaymentPolicy::serviceFeeCents(['total_cents' => $this->total_cents] + ($this->quote_snapshot ?? []));
    }

    public function getCustomerTotalCentsAttribute(): int
    {
        return $this->total_cents + $this->booking_service_cents;
    }

    public function getPaymentScheduleAttribute(): array
    {
        if (in_array($this->payment_status, ['expired', 'failed', 'refunded']) || $this->rental?->status === 'cancelled') {
            return ['mode' => 'single', 'due_cents' => 0, 'period_days' => null];
        }
        $quote = ['total_cents' => $this->total_cents] + ($this->quote_snapshot ?? []);
        $online = $this->payment_status === 'pending' ? $this->online_due_cents : $this->online_paid_cents - $this->refunded_cents;

        return BookingPaymentPolicy::pickupSchedule($quote, (int) ($quote['days'] ?? 1), $online);
    }

    public function getPickupDueCentsAttribute(): ?int
    {
        if (in_array($this->payment_status, ['expired', 'failed', 'refunded']) || $this->rental?->status === 'cancelled') return 0;

        return $this->payment_schedule['due_cents'];
    }
}
