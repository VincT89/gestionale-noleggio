<?php

namespace App\Services\AmdRent;

use App\Mail\AmdRentOperationalMail;
use App\Models\{AmdRentEnquiry, Organization, PublicBooking};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Log, Mail, URL};
use Illuminate\Support\Str;
use Throwable;

class OutboundMailWorker
{
    private const RETRY_MINUTES = [1, 5, 15, 60, 180, 360, 720];

    public function drain(int $limit): array
    {
        $result = ['sent' => 0, 'retry' => 0, 'failed' => 0];
        if (!config('amd_rent.outbound_mail_enabled') || !config('amd_rent.outbound_mail_worker')) {
            return $result;
        }

        for ($i = 0; $i < $limit && ($job = $this->claim()); $i++) {
            try {
                $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
                if (!$this->recipientIsCurrent($job, $payload)) {
                    $this->finish($job, ['failed_at' => now(), 'last_error' => 'RecipientChanged']);
                    $result['failed']++;
                    continue;
                }

                $sent = Mail::to($job->recipient)->send(new AmdRentOperationalMail(
                    $job->event, $job->audience, $payload, $this->link($job->audience, $payload)
                ));
                if (!$sent) {
                    throw new \RuntimeException('Invio non accettato dal mailer.');
                }

                $this->finish($job, ['sent_at' => now(), 'last_error' => null]);
                $result['sent']++;
            } catch (Throwable $exception) {
                $delay = self::RETRY_MINUTES[$job->attempts] ?? null;
                $this->finish($job, [
                    'attempts' => $job->attempts + 1,
                    'available_at' => $delay === null ? now() : now()->addMinutes($delay),
                    'failed_at' => $delay === null ? now() : null,
                    'last_error' => get_class($exception),
                ]);
                Log::warning('Invio email AMD Rent non riuscito.', [
                    'id' => $job->id, 'event' => $job->event, 'error_type' => get_class($exception),
                ]);
                $result[$delay === null ? 'failed' : 'retry']++;
            }
        }

        return $result;
    }

    private function ready(): Builder
    {
        $now = now();

        return DB::table('amd_rent_mail_outbox')
            ->whereNull('sent_at')->whereNull('failed_at')
            ->where('available_at', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('claimed_until')->orWhere('claimed_until', '<=', $now));
    }

    private function claim(): ?object
    {
        $job = $this->ready()->orderBy('id')->first();
        if (!$job) {
            return null;
        }

        /** The conditional update claims a row even if ERA and AMD Rent use different cache stores. */
        $token = (string) Str::uuid();
        $claimed = $this->ready()->where('id', $job->id)->update([
            'claim_token' => $token, 'claimed_until' => now()->addMinutes(15), 'updated_at' => now(),
        ]);
        if (!$claimed) {
            return null;
        }

        $job->claim_token = $token;

        return $job;
    }

    private function finish(object $job, array $result): void
    {
        DB::table('amd_rent_mail_outbox')->where('id', $job->id)->where('claim_token', $job->claim_token)
            ->update($result + ['claim_token' => null, 'claimed_until' => null, 'updated_at' => now()]);
    }

    private function recipientIsCurrent(object $job, array $data): bool
    {
        if ($job->audience !== 'renter') {
            return true;
        }

        /** An enquiry can be reassigned, and an organization mailbox may change while a message is pending. */
        $organization = Organization::find($data['organization_id']);
        $address = OutboundMail::organizationRecipient($organization);
        if ($address === null || strcasecmp($job->recipient, $address) !== 0) {
            return false;
        }

        return $data['record_type'] === 'booking'
            ? PublicBooking::whereKey($data['record_id'])->whereBelongsTo($organization)->exists()
            : AmdRentEnquiry::whereKey($data['record_id'])->whereBelongsTo($organization)->exists();
    }

    private function link(string $audience, array $data): ?string
    {
        $booking = $data['record_type'] === 'booking';
        $publicHost = strtolower((string) config('public_cars.domain'));
        if ($audience === 'customer') {
            $link = URL::temporarySignedRoute($booking ? 'public-bookings.confirmation' : 'public-enquiries.show',
                now()->addDays(7), ['reference' => $data['reference']]);

            return $this->secureUrl($link) && ($publicHost === '' || $publicHost === strtolower((string) parse_url($link, PHP_URL_HOST))) ? $link : null;
        }

        $base = rtrim((string) config('public_cars.management_url'), '/');
        if (!$this->secureUrl($base) || $publicHost === strtolower((string) parse_url($base, PHP_URL_HOST))
            || parse_url($base, PHP_URL_QUERY) !== null || parse_url($base, PHP_URL_FRAGMENT) !== null) {
            return null;
        }

        return $base.($booking
            ? route('public-bookings.index', ['q' => $data['reference']], false)
            : route('amd-rent.enquiries.show', ['enquiry' => $data['record_id']], false));
    }

    private function secureUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null;
    }
}
