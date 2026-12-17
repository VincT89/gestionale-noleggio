<?php

namespace App\Services\AmdRent;

use App\Models\{AmdRentEnquiry, Organization, PublicBooking};
use Illuminate\Support\Facades\{DB, Log};

class OutboundMail
{
    private const AUDIENCES = [
        'booking_paid' => ['customer', 'renter', 'staff'],
        'booking_contract_draft' => ['customer'],
        'booking_cancelled' => ['customer', 'renter', 'staff'],
        'cancellation_requested' => ['customer', 'renter', 'staff'],
        'booking_payment_review' => ['staff'],
        'refund_registered' => ['customer', 'staff'],
        'delivery_requested' => ['customer', 'renter', 'staff'],
        'delivery_quoted' => ['customer'],
        'delivery_declined' => ['customer'],
        'long_term_requested' => ['customer', 'staff'],
        'long_term_assigned' => ['renter'],
        'long_term_quoted' => ['customer'],
        'long_term_declined' => ['customer'],
    ];

    public function forBooking(string $event, PublicBooking $booking): void
    {
        if (!config('amd_rent.outbound_mail_enabled')) {
            return;
        }

        $revision = $event === 'refund_registered' ? $booking->refunded_cents : 0;
        $payload = [
            'record_type' => 'booking',
            'record_id' => $booking->getKey(),
            'reference' => $booking->reference,
            'vehicle' => $booking->quote_snapshot['title'] ?? null,
            'pickup' => $booking->pickup_at?->format('d/m/Y H:i'),
            'return' => $booking->return_at?->format('d/m/Y H:i'),
            'amount_cents' => $booking->online_paid_cents,
            'refunded_cents' => $booking->refunded_cents,
            'cause' => $booking->cancellation_details['cause'] ?? null,
            'is_booking_service' => BookingPaymentPolicy::isService($booking->quote_snapshot ?? []),
            'has_special_requests' => filled($booking->quote_snapshot['booking_details']['special_requests'] ?? null),
        ];
        $this->enqueue($event, $revision, $booking->email, $booking->organization, $payload);
        if ($event === 'booking_paid' && $booking->payment_method === 'stripe' && $payload['is_booking_service']) {
            /** Un errore nel PDF può essere riprovato senza ritardare la conferma di prenotazione. */
            $this->enqueue('booking_contract_draft', 0, $booking->email, $booking->organization, $payload + [
                'rental_id' => $booking->rental_id,
            ]);
        }
    }

    public function forEnquiry(string $event, AmdRentEnquiry $case): void
    {
        if (!config('amd_rent.outbound_mail_enabled')) {
            return;
        }

        $this->enqueue($event, $case->revision ?? 0, $case->email, $case->organization, [
            'record_type' => 'enquiry',
            'record_id' => $case->getKey(),
            'reference' => $case->reference,
            'vehicle' => $case->vehicle_request,
            'has_special_requests' => $case->type === 'delivery' && (filled($case->notes)
                || filled($case->booking_context['car']['booking_details']['special_requests'] ?? null)),
        ]);
    }

    private function enqueue(string $event, int $revision, ?string $customer, ?Organization $organization, array $payload): void
    {
        $recipients = [
            'customer' => $customer,
            'renter' => self::organizationRecipient($organization),
            'staff' => config('amd_rent.outbound_mail_staff_email'),
        ];
        $now = now();
        $rows = [];
        $payload['organization_id'] = $organization?->getKey();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        foreach (self::AUDIENCES[$event] as $audience) {
            $address = trim((string) $recipients[$audience]);
            if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Destinatario email AMD Rent non disponibile.', [
                    'event' => $event, 'audience' => $audience, 'reference' => $payload['reference'],
                ]);
                continue;
            }

            /** A repeated transition or a mailbox shared by two audiences receives one copy. */
            $key = hash('sha256', implode('|', [$payload['record_type'], $payload['record_id'], $event, $revision, strtolower($address)]));
            $rows[$key] ??= [
                'dedup_key' => $key, 'event' => $event, 'audience' => $audience, 'recipient' => $address,
                'payload' => $body, 'available_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        if ($rows) {
            DB::table('amd_rent_mail_outbox')->insertOrIgnore(array_values($rows));
        }
    }

    public static function organizationRecipient(?Organization $organization): ?string
    {
        return $organization?->is_active && !$organization->trashed() ? trim((string) $organization->email) : null;
    }
}
