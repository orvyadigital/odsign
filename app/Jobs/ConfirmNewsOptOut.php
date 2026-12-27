<?php

namespace App\Jobs;

use App\Services\WhatsApp\WhatsAppMarketing;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Diz a quem tocou em Não quero receber que a saída valeu, na conversa que o próprio toque abriu. A saída já foi gravada. */
class ConfirmNewsOptOut implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $phone) {}

    public function handle(WhatsAppService $whatsapp): void
    {
        if (! $whatsapp->qrMode() && $whatsapp->configured()) {
            $whatsapp->sendSession(WhatsAppMarketing::OPT_OUT_ACTION, $this->phone, ['type' => 'text', 'text' => [
                'body' => 'Pronto. Você não recebe mais novidades do ODSign por aqui. Os avisos e os códigos dos seus documentos continuam.', 'preview_url' => false,
            ]]);
        }
    }
}
