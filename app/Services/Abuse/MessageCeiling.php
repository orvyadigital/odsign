<?php

namespace App\Services\Abuse;

use App\Models\Account;
use App\Services\Notifications\NotificationCenter;
use App\Services\Notifications\PlatformAlerts;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Teto de SMS e de WhatsApp em 24 horas, por celular e por conta (config/limits.php): nem uma conta invadida nem um laço de pedidos
 * gasta sem fim ou enche o celular de alguém. Não é a cota do plano, que continua sem limite onde é sem limite.
 */
class MessageCeiling
{
    /** Código gravado na mensagem que o teto segurou, para o aviso a quem enviou não falar em cota do plano. */
    public const CODE = 'ceiling';

    protected const SECONDS = 86400;

    /** Conta a mensagem. Devolve o que dizer quando ela não pode sair; null: pode. */
    public static function take(string $channel, string $to, ?Account $account): ?string
    {
        $limits = (array) config("limits.messages.{$channel}", ['phone' => $channel === 'sms' ? 30 : 100, 'account' => $channel === 'sms' ? 1000 : 5000]);
        $keys = ['phone' => 'message-ceiling:'.$channel.':phone:'.hash('sha256', (string) (Phone::normalize($to) ?? $to))];
        if ($account) {
            $keys['account'] = 'message-ceiling:'.$channel.':account:'.$account->id;
        }
        foreach ($keys as $kind => $key) {
            if ($limits[$kind] > 0 && RateLimiter::tooManyAttempts($key, $limits[$kind])) {
                Cache::add($key.':told', 1, self::SECONDS) && NotificationCenter::safely(fn () => app(PlatformAlerts::class)->security('messages'));

                return $kind === 'phone' ? 'Este celular já recebeu mensagens demais nas últimas 24 horas. Tente de novo amanhã.' : 'A conta chegou ao limite diário de mensagens. Tente de novo amanhã ou fale com o suporte.';
            }
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, self::SECONDS);
        }

        return null;
    }
}
