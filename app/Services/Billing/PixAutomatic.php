<?php

namespace App\Services\Billing;

use App\Jobs\SendPixNotice;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\FeatureManager;
use App\Support\Dates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pix Automático (30/12/2026, docs/integracoes/asaas.md): quem contrata no Pix paga a 1ª mensalidade como sempre, e o banco oferece
 * autorizar o débito das próximas. É opcional: quem não autoriza segue pagando cada cobrança.
 *
 * É a mesma assinatura do Asaas, que numa conta liberada lá já sai com a oferta no QR Code. Por isso, com a funcionalidade desligada,
 * a assinatura é criada com DISABLED. Mudar o valor, a forma de pagamento ou inativar a assinatura encerra a autorização lá, e a
 * oferta não volta na mesma assinatura.
 */
class PixAutomatic
{
    public const FEATURE = 'billing.pix_automatic';

    /** Situação da autorização: oferecida, valendo, desligada ou no fim do prazo dela. */
    public const CREATED = 'created';

    public const ACTIVE = 'active';

    public const CANCELED = 'canceled';

    public const EXPIRED = 'expired';

    /** Débito de uma cobrança: pedido ao banco, agendado, recusado ou desfeito. */
    public const SCHEDULED = 'scheduled';

    public const REFUSED = 'refused';

    protected const EVENTS = 'PIX_AUTOMATIC_RECURRING_';

    protected const AUTHORIZATION = ['CREATED' => self::CREATED, 'ACTIVATED' => self::ACTIVE, 'CANCELLED' => self::CANCELED, 'REFUSED' => self::CANCELED, 'EXPIRED' => self::EXPIRED];

    protected const INSTRUCTION = ['CREATED' => self::CREATED, 'SCHEDULED' => self::SCHEDULED, 'REFUSED' => self::REFUSED, 'CANCELLED' => self::CANCELED];

    /** O débito já pedido ao banco. */
    protected const ASKED = [self::CREATED, self::SCHEDULED];

    /** Ordem das situações; as de 3 são finais (moves). */
    protected const RANK = [self::CREATED => 1, self::ACTIVE => 2, self::SCHEDULED => 2, self::CANCELED => 3, self::EXPIRED => 3, self::REFUSED => 3];

    public function __construct(protected FeatureManager $features) {}

    /** Liberado para a conta. A chave precisa existir: a que o banco ainda não tem conta como ligada em FeatureManager. */
    public function offered(?Account $account): bool
    {
        $why = $account ? $this->features->explain(self::FEATURE, $account) : null;

        return $why && $why['enabled'] && $why['level'] !== 'unknown';
    }

    /**
     * O que vai na criação da assinatura. Sem o campo, o Asaas oferece se a conta dele estiver liberada, e cria a assinatura do mesmo
     * jeito se não estiver (com OPTIONAL, ele recusaria). O cartão nunca tem a oferta.
     *
     * @return array<string, string>
     */
    public function mode(?Account $account, string $billingType): array
    {
        return $billingType === 'CREDIT_CARD' || ($billingType === 'PIX' && $this->offered($account)) ? [] : ['pixAutomaticAuthorizationMode' => 'DISABLED'];
    }

    /** A assinatura que o Asaas acabou de criar: ele diz se a oferta foi mesmo no QR Code. @return array<string, string|null> */
    public static function created(array $remote): array
    {
        return ['pix_auto_id' => null, 'pix_auto_status' => ($remote['pixAutomaticAuthorizationMode'] ?? null) === 'OPTIONAL' ? self::CREATED : null];
    }

    /** As mensalidades saem sozinhas do banco de quem paga. */
    public static function active(?Subscription $sub): bool
    {
        return $sub?->pix_auto_status === self::ACTIVE && $sub->billing_type === 'PIX';
    }

    /** Esta cobrança sai sozinha: o débito está com o banco ou ainda dá tempo de ele ser pedido (o Asaas o faz dias antes do vencimento). */
    public static function debits(Payment $payment): bool
    {
        if (! $payment->isFee()) {
            return false;
        }

        return self::debiting($payment) || (self::active($payment->subscription) && (in_array($payment->pix_debit, self::ASKED, true)
            || ($payment->pix_debit === null && $payment->due_date?->toDateString() > Carbon::parse(Dates::today())->addWeekday()->toDateString())));
    }

    /**
     * O débito está sendo feito: das 22h da véspera ao fim do dia do vencimento, o Asaas não o desfaz mais, nem quando a autorização
     * acaba. Quem pagasse por outro meio pagaria duas vezes.
     */
    public static function debiting(Payment $payment): bool
    {
        return $payment->status === 'pending' && in_array($payment->pix_debit, self::ASKED, true) && $payment->due_date?->toDateString() <= Dates::local(now()->addHours(2))->toDateString();
    }

    /** A mensalidade que está sendo debitada agora. */
    public static function feeDebiting(?Subscription $sub): ?Payment
    {
        return $sub?->openFees()->whereIn('pix_debit', self::ASKED)->get()->first(self::debiting(...));
    }

    /** Mudar a cobrança que o banco já está debitando não desfaz o débito: a mudança espera. @throws RuntimeException com a mensagem para a pessoa */
    public static function waitForDebit(Subscription $sub): void
    {
        if ($fee = self::feeDebiting($sub)) {
            throw new RuntimeException('A mensalidade de '.Dates::date($fee->due_date->toDateString()).' já está sendo debitada pelo Pix Automático. Tente de novo depois desse dia.');
        }
    }

    /** Uma mudança pedida aqui (valor, forma de pagamento ou cancelamento) encerrou a autorização no Asaas. */
    public static function ended(Subscription $sub): void
    {
        $was = $sub->refresh()->pix_auto_status;
        if (! in_array($was, [self::CREATED, self::ACTIVE], true)) {
            return;
        }
        $sub->update(['pix_auto_status' => self::CANCELED]);
        if ($was === self::ACTIVE) {
            self::off($sub, 'aqui');
        }
    }

    protected static function off(Subscription $sub, string $reason): void
    {
        ActivityLog::record('pix_auto_off', $sub->account, ['reason' => $reason], 'Pix Automático desligado: as próximas mensalidades voltam a ser pagas uma a uma', true);
    }

    /**
     * A situação nova vale? Os avisos repetem e chegam fora de ordem: na mesma autorização ou no mesmo débito, ela só anda para a
     * frente; de um número diferente do guardado, só o que começa (o fim do anterior não derruba o que está valendo).
     */
    protected static function moves(?string $id, ?string $from, string $newId, string $to): bool
    {
        return $id === null || $id === $newId ? self::RANK[$to] > (self::RANK[$from] ?? 0) : self::RANK[$to] < 3;
    }

    public static function handles(string $event): bool
    {
        return str_starts_with($event, self::EVENTS);
    }

    /** Avisos PIX_AUTOMATIC_RECURRING_*. Os desconhecidos, incompletos ou de assinatura que não é daqui são ignorados sem erro. */
    public function handle(string $event, array $payload): void
    {
        [$kind, $what] = array_pad(explode('_', str_replace('PAYMENT_INSTRUCTION', 'INSTRUCTION', substr($event, strlen(self::EVENTS))), 2), 2, '');
        $data = $payload[$kind === 'AUTHORIZATION' ? 'authorization' : 'paymentInstruction'] ?? null;
        if (! is_array($data)) {
            return;
        }
        if ($kind === 'AUTHORIZATION' && ($to = self::AUTHORIZATION[$what] ?? null)) {
            $this->authorization($to, $data);
        } elseif ($kind === 'INSTRUCTION' && ($to = self::INSTRUCTION[$what] ?? null)) {
            $this->instruction($to, $data);
        }
    }

    protected function authorization(string $to, array $data): void
    {
        [$id, $remote] = [self::text($data, 'id'), self::text($data, 'subscriptionId')];
        $accountId = $id !== '' && $remote !== '' ? Subscription::where('asaas_subscription_id', $remote)->value('account_id') : null;
        if (! $accountId) {
            return;
        }
        DB::transaction(function () use ($to, $data, $id, $remote, $accountId) {
            Account::lockForBilling($accountId);
            $sub = Subscription::with(['account', 'plan'])->where('asaas_subscription_id', $remote)->first();
            if (! $sub?->account?->asaas_customer_id || $sub->account->asaas_customer_id !== self::text($data, 'customerId')) {
                return;
            }
            $from = $sub->pix_auto_status;
            if (! self::moves($sub->pix_auto_id, $from, $id, $to)) {
                if (! $sub->pix_auto_id) {
                    $sub->update(['pix_auto_id' => $id]);
                }

                return;
            }
            $sub->update(['pix_auto_id' => $id, 'pix_auto_status' => $to]);
            if ($to === self::ACTIVE) {
                ActivityLog::record('pix_auto_on', $sub->account, ['plan' => $sub->plan?->name], 'Pix Automático ligado no banco de quem paga: as próximas mensalidades são debitadas sozinhas', true);
            } elseif ($from === self::ACTIVE) {
                self::off($sub, self::text($data, 'cancellationReason') ?: $to);
                SendPixNotice::later($sub);
            }
        });
    }

    protected function instruction(string $to, array $data): void
    {
        [$id, $remote] = [self::text($data, 'id'), self::text($data, 'paymentId')];
        $payment = $id !== '' && $remote !== '' ? Payment::where('asaas_payment_id', $remote)->first() : null;
        if (! $payment) {
            return;
        }
        DB::transaction(function () use ($to, $id, $payment) {
            Account::lockForBilling($payment->account_id);
            $payment->refresh();
            if (! self::moves($payment->pix_debit_id, $payment->pix_debit, $id, $to)) {
                return;
            }
            $payment->update(['pix_debit_id' => $id, 'pix_debit' => $to]);
            if (in_array($to, [self::REFUSED, self::CANCELED], true) && in_array($payment->status, ['pending', 'overdue'], true)) {
                SendPixNotice::later($payment);
            }
        });
    }

    protected static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }
}
