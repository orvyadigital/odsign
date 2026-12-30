<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Services\Billing\PixAutomatic;
use App\Services\Notifications\AccountAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;

/**
 * Aviso (sino e e-mail) de que o débito do Pix Automático não foi feito. Espera alguns minutos: quem pagou a cobrança de outra forma
 * também tem o débito desfeito, e o aviso do pagamento pode chegar depois.
 */
class SendPixDebitNotice implements ShouldQueue
{
    use Queueable;

    public const WAIT_MINUTES = 10;

    public int $timeout = 60;

    public function __construct(public int $paymentId) {}

    public static function later(Payment $payment): void
    {
        rescue(fn () => Bus::dispatch((new self($payment->id))->afterCommit()->delay(now()->addMinutes(self::WAIT_MINUTES))));
    }

    public function handle(AccountAlerts $alerts): void
    {
        $payment = Payment::with(['account', 'subscription'])->find($this->paymentId);
        // Com a autorização encerrada, o aviso é outro (AccountAlerts::pixAutomaticOff).
        if ($payment?->account && in_array($payment->status, ['pending', 'overdue'], true) && $payment->isOwed() && PixAutomatic::active($payment->subscription)
            && ! PixAutomatic::debits($payment) && ! $payment->account->blocked()) {
            $alerts->pixDebitFailed($payment);
        }
    }
}
