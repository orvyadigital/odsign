<?php

namespace App\Jobs;

use App\Models\WhatsappCampaignSend;
use App\Services\WhatsApp\WhatsAppMarketing;
use App\Support\Queues;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Uma mensagem de marketing, na fila lenta, para nunca segurar um convite nem um código. Tudo é conferido de novo na hora de
 * sair (WhatsAppMarketing::deliver). Sem nova tentativa da fila: o que a Meta recusou por limite volta para a espera.
 */
class SendMarketingMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Cabe a primeira mensagem de um modelo com imagem, que a lê e sobe antes. */
    public int $timeout = 180;

    public function __construct(public int $sendId)
    {
        $this->onQueue(Queues::SLOW);
    }

    public function handle(WhatsAppMarketing $marketing): void
    {
        if ($send = WhatsappCampaignSend::with(['campaign.template', 'user.account', 'subscriber'])->find($this->sendId)) {
            $marketing->deliver($send);
        }
    }

    public function failed(?\Throwable $e): void
    {
        WhatsappCampaignSend::whereKey($this->sendId)->where('status', 'queued')->update(['status' => 'failed', 'reason' => 'Falha no envio.']);
    }
}
