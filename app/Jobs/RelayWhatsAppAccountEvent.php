<?php

namespace App\Jobs;

use App\Support\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Repassa ao Orvya o aviso da Meta sobre a conta do WhatsApp de um escritório de lá, com o corpo e a assinatura originais
 * (WhatsAppService::relay). O aplicativo da Meta é um só, e avisos de conta e de modelo só chegam ao endereço dele. Nunca
 * leva mensagem nem nada da conta do ODSign.
 */
class RelayWhatsAppAccountEvent implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public array $backoff = [30, 300, 1800, 7200, 21600];

    public int $timeout = 30;

    public function __construct(public string $body, public string $signature)
    {
        $this->onQueue(Queues::WEBHOOKS);
    }

    public function handle(): void
    {
        // Repasse desligado depois do aviso: nada a enviar.
        if (! $url = (string) config('services.whatsapp_relay.url')) {
            return;
        }
        Http::withHeaders(['X-Hub-Signature-256' => $this->signature])->withBody($this->body, 'application/json')
            ->withoutRedirecting()->connectTimeout(5)->timeout(15)->post($url)->throwUnlessStatus(200);
    }
}
