<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Billing\PixAutomatic;
use App\Services\Notifications\AccountAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Avisos (sino e e-mail) do Pix Automático: o débito que não foi feito e a autorização que acabou. Esperam alguns minutos, porque o
 * Asaas avisa do mesmo jeito o que a própria pessoa fez aqui (pagou de outra forma, mudou o plano ou a forma, cancelou), e isso ela já sabe.
 */
class SendPixNotice implements ShouldQueue
{
    use Queueable;

    public const WAIT_MINUTES = 10;

    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Payment|Subscription $about) {}

    /** Entra na fila (no banco) junto com a situação nova: se uma falha, a outra também, e o Asaas manda o aviso de novo. */
    public static function later(Payment|Subscription $about): void
    {
        dispatch(new self($about->withoutRelations()))->delay(now()->addMinutes(self::WAIT_MINUTES));
    }

    public function handle(AccountAlerts $alerts): void
    {
        $about = $this->about;
        if (! $about->account || $about->account->blocked()) {
            return;
        }
        if ($about instanceof Payment) {
            // Com a autorização encerrada, o aviso é o dela.
            if ($about->isOpen() && in_array($about->pix_debit, [PixAutomatic::REFUSED, PixAutomatic::CANCELED], true) && PixAutomatic::active($about->subscription) && $about->isOwed()) {
                $alerts->pixDebitFailed($about);
            }
        } elseif (! PixAutomatic::active($about) && in_array($about->status, ['active', 'overdue'], true) && ! $about->canceled_at
            && $about->billing_type === 'PIX' && ! $about->next_billing_type && ! $about->next_plan_id) {
            $alerts->pixAutomaticOff($about);
        }
    }
}
