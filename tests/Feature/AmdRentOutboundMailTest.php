<?php

namespace Tests\Feature;

use App\Models\AmdRentEnquiry;
use App\Services\AmdRent\OutboundMail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\{DB, Event, Mail, Schema, URL};
use Tests\Support\PublicBookingTestCase;

class AmdRentOutboundMailTest extends PublicBookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_11_100000_create_amd_rent_mail_outbox.php'))->up();
        Schema::table('organizations', fn (Blueprint $table) => $table->string('email')->nullable());
        config([
            'amd_rent.outbound_mail_enabled' => true,
            'amd_rent.outbound_mail_worker' => true,
            'amd_rent.outbound_mail_staff_email' => 'staff@example.test',
            'mail.default' => 'array',
            'mail.from.address' => 'sender@example.test',
            'public_cars.management_url' => 'https://era.example.test',
        ]);
        URL::forceRootUrl('https://amdrent.example.test');
        URL::forceScheme('https');
    }

    public function test_queuing_participates_in_the_caller_transaction_and_deduplicates_a_shared_mailbox(): void
    {
        $case = $this->request();
        config(['amd_rent.outbound_mail_staff_email' => strtoupper($case->email)]);
        $mail = app(OutboundMail::class);

        DB::beginTransaction();
        $mail->forEnquiry('long_term_requested', $case);
        $this->assertDatabaseCount('amd_rent_mail_outbox', 1);
        DB::rollBack();
        $this->assertDatabaseCount('amd_rent_mail_outbox', 0);

        $mail->forEnquiry('long_term_requested', $case);
        $mail->forEnquiry('long_term_requested', $case);
        $this->assertDatabaseCount('amd_rent_mail_outbox', 1);
        $this->assertDatabaseHas('amd_rent_mail_outbox', [
            'event' => 'long_term_requested', 'recipient' => $case->email, 'audience' => 'customer',
        ]);
        $this->assertCount(0, $this->transport()->messages());
    }

    public function test_the_worker_retries_transport_errors_and_delivers_each_message_once_after_success(): void
    {
        $case = $this->request();
        $mail = app(OutboundMail::class);
        $mail->forEnquiry('long_term_requested', $case);
        $fail = true;
        Event::listen(MessageSending::class, function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('SMTP fixture containing an internal detail');
            }
        });

        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertDatabaseHas('amd_rent_mail_outbox', [
            'recipient' => $case->email, 'attempts' => 1, 'sent_at' => null, 'last_error' => \RuntimeException::class,
        ]);

        $fail = false;
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertCount(0, $this->transport()->messages());

        $this->travel(2)->minutes();
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertCount(2, $this->transport()->messages());
        $this->assertSame(2, DB::table('amd_rent_mail_outbox')->whereNotNull('sent_at')->count());

        $customer = $this->transport()->messages()->first()->getOriginalMessage();
        $this->assertSame($case->email, $customer->getTo()[0]->getAddress());
        preg_match('/href="([^"]+)"/', $customer->getHtmlBody(), $matches);
        $link = html_entity_decode($matches[1]);
        $this->assertStringContainsString('/richiesta/'.$case->reference, $link);
        $this->assertTrue(URL::hasValidSignature(Request::create($link)));
        $this->assertStringContainsString('Richiesta di lungo termine ricevuta', $customer->getTextBody());

        $staff = $this->transport()->messages()->last()->getOriginalMessage();
        $this->assertSame('staff@example.test', $staff->getTo()[0]->getAddress());
        $this->assertStringContainsString('https://era.example.test/amd-rent/pratiche/'.$case->id, $staff->getHtmlBody());
        $this->assertStringNotContainsString('signature=', $staff->getHtmlBody());
    }

    public function test_another_claim_blocks_delivery_until_the_lease_expires(): void
    {
        $case = $this->request();
        app(OutboundMail::class)->forEnquiry('long_term_quoted', $case);
        DB::table('amd_rent_mail_outbox')->update(['claimed_until' => now()->addMinute(), 'claim_token' => 'worker-fixture']);

        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertCount(0, $this->transport()->messages());

        $this->travel(2)->minutes();
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertCount(1, $this->transport()->messages());
    }

    public function test_a_pending_assignment_does_not_reach_a_previous_renter(): void
    {
        DB::table('organizations')->where('id', 2)->update(['email' => 'previous@example.test']);
        $case = $this->request(['organization_id' => 2]);
        app(OutboundMail::class)->forEnquiry('long_term_assigned', $case);
        $case->update(['organization_id' => 3]);

        $this->artisan('amd-rent:send-mail')->assertFailed();
        $this->assertCount(0, $this->transport()->messages());
        $this->assertDatabaseHas('amd_rent_mail_outbox', ['recipient' => 'previous@example.test', 'last_error' => 'RecipientChanged']);
    }

    public function test_disabled_config_or_a_production_array_mailer_leave_the_outbox_untouched(): void
    {
        $case = $this->request();
        config(['amd_rent.outbound_mail_enabled' => false]);
        app(OutboundMail::class)->forEnquiry('long_term_quoted', $case);
        $this->assertDatabaseCount('amd_rent_mail_outbox', 0);

        config(['amd_rent.outbound_mail_enabled' => true, 'amd_rent.outbound_mail_worker' => false]);
        app(OutboundMail::class)->forEnquiry('long_term_quoted', $case);
        $this->artisan('amd-rent:send-mail')->assertSuccessful();
        $this->assertDatabaseHas('amd_rent_mail_outbox', ['attempts' => 0, 'sent_at' => null]);

        config(['amd_rent.outbound_mail_worker' => true]);
        $this->app->instance('env', 'production');
        $this->artisan('amd-rent:send-mail')->assertFailed();
        $this->assertDatabaseHas('amd_rent_mail_outbox', ['attempts' => 0, 'sent_at' => null]);

        config(['mail.default' => 'failover']);
        $this->artisan('amd-rent:send-mail')->assertFailed();
        $this->assertDatabaseHas('amd_rent_mail_outbox', ['attempts' => 0, 'sent_at' => null]);
    }

    private function request(array $attributes = []): AmdRentEnquiry
    {
        return AmdRentEnquiry::create($attributes + [
            'reference' => 'LT-TEST12345678', 'type' => 'long_term', 'customer_name' => 'Cliente di prova',
            'email' => 'customer@example.test', 'phone' => '0000000000', 'vehicle_request' => 'Auto di prova',
        ])->refresh();
    }

    private function transport(): \Illuminate\Mail\Transport\ArrayTransport
    {
        return Mail::mailer('array')->getSymfonyTransport();
    }
}
