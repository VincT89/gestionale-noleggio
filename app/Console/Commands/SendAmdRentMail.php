<?php

namespace App\Console\Commands;

use App\Services\AmdRent\OutboundMailWorker;
use Illuminate\Console\Command;

class SendAmdRentMail extends Command
{
    protected $signature = 'amd-rent:send-mail {--limit=50 : Numero massimo di messaggi per esecuzione (1–250)}';

    protected $description = 'Invia le notifiche operative AMD Rent in attesa, con nuovi tentativi in caso di errore.';

    public function handle(OutboundMailWorker $worker): int
    {
        if (!config('amd_rent.outbound_mail_enabled') || !config('amd_rent.outbound_mail_worker')) {
            $this->info('Invio delle email AMD Rent disattivato in questa installazione.');

            return self::SUCCESS;
        }

        if (app()->isProduction() && !$this->deliversMail((string) config('mail.default'))) {
            $this->error('Configura un trasporto email che consegni i messaggi prima di avviare l’invio in produzione.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 250]]);
        if ($limit === false) {
            $this->error('Indica un limite intero compreso tra 1 e 250.');

            return self::INVALID;
        }

        $result = $worker->drain($limit);
        $this->info("Email AMD Rent inviate {$result['sent']}, da riprovare {$result['retry']}, non consegnate {$result['failed']}.");

        return $result['failed'] ? self::FAILURE : self::SUCCESS;
    }

    private function deliversMail(string $name, array $visited = []): bool
    {
        if (in_array($name, $visited, true)) {
            return false;
        }

        $mailer = config('mail.mailers.'.$name, []);
        $transport = $mailer['transport'] ?? null;
        if (in_array($transport, [null, 'array', 'log'], true)) {
            return false;
        }
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $children = $mailer['mailers'] ?? [];

            return $children !== [] && collect($children)->every(fn ($child) => $this->deliversMail($child, [...$visited, $name]));
        }

        return true;
    }
}
