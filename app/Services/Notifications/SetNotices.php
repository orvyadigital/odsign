<?php

namespace App\Services\Notifications;

use App\Models\Envelope;
use App\Models\Recipient;
use Closure;

/**
 * Um aviso por pessoa e por conjunto (App\Services\EnvelopeSets), e não um por documento. O que acontece com vários envelopes do mesmo
 * conjunto numa ação só (enviar, lembrar, assinar, anular) roda dentro de together(): os avisos iguais, para a mesma pessoa, esperam o
 * fim dela e saem juntos, sobre todos. Fora dela, ou para um envelope que não é de conjunto, nada muda.
 */
class SetNotices
{
    /** @var array<string, array{service: object, method: string, members: list<array{0: Envelope, 1: Recipient|null}>, args: list<mixed>}>|null */
    protected ?array $held = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    public function together(Closure $action): mixed
    {
        if ($this->held !== null) {
            return $action();
        }
        $this->held = [];
        try {
            return $action();
        } finally {
            // Também quando a ação falha no meio: o que já foi feito é avisado.
            [$held, $this->held] = [$this->held, null];
            foreach ($held as $notice) {
                $envelope = $notice['members'][0][0]->onBehalfOf($notice['members']);
                $notice['service']->{$notice['method']}($envelope, ...$notice['args']);
            }
        }
    }

    /**
     * Guarda o aviso para o fim da ação. Falso: ele sai agora.
     *
     * @param  string  $who  de quem ou para quem é o aviso: os de mesma chave, no mesmo conjunto, viram um só
     * @param  list<mixed>  $args  os argumentos depois do envelope
     */
    public function hold(object $service, string $method, string $who, Envelope $envelope, ?Recipient $recipient, array $args): bool
    {
        if ($this->held === null || ! $envelope->set_id || $envelope->together) {
            return false;
        }
        $key = implode('|', [$service::class, $method, $envelope->set_id, $who]);
        $this->held[$key] ??= ['service' => $service, 'method' => $method, 'members' => [], 'args' => $args];
        $this->held[$key]['members'][] = [$envelope, $recipient];

        return true;
    }
}
