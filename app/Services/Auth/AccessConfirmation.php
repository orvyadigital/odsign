<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Verification\EmailCodes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * "Confirme que é você" antes de uma ação sensível (middleware `confirm`, 28/12/2026): uma sessão esquecida aberta não cria um
 * token, não põe outro celular na conta nem muda a equipe. Quem usa as duas etapas digita o código delas; os demais, a senha ou
 * um código no e-mail, porque quem entrou pelo Google ou pela Apple não tem senha. Vale por alguns minutos na sessão, e entrar
 * também conta: a pessoa acabou de provar quem é.
 */
class AccessConfirmation
{
    public const SESSION = 'auth.access_confirmed_at';

    public const PURPOSE = 'access';

    protected const MAX_ATTEMPTS = 5;

    public function __construct(protected TwoFactor $twoFactor, protected EmailCodes $emails) {}

    /** Ligada pela configuração (auth.confirm_minutes); 0 desliga. */
    public static function minutes(): int
    {
        return (int) config('auth.confirm_minutes', 0);
    }

    public static function fresh(Request $request): bool
    {
        return time() - (int) $request->session()->get(self::SESSION, 0) < self::minutes() * 60;
    }

    public static function mark(Request $request): void
    {
        $request->session()->put(self::SESSION, time());
    }

    /** @return array{method: string, email: string, phone: string|null} o que a janela pede */
    public static function asks(User $user): array
    {
        return ['method' => TwoFactor::method($user) ?? 'password', 'email' => $user->email, 'phone' => TwoFactor::destination($user)];
    }

    /**
     * Código pelo WhatsApp (quem o usa nas duas etapas) ou pelo e-mail (quem não as usa). Devolve os segundos até o próximo.
     *
     * @throws ValidationException
     */
    public function send(User $user): int
    {
        $method = TwoFactor::method($user);
        if ($method === TwoFactor::TOTP) {
            throw ValidationException::withMessages(['code' => 'Use o código do app autenticador.']);
        }
        if ($method === TwoFactor::WHATSAPP) {
            if ($error = $this->twoFactor->sendWhatsApp($user)) {
                throw ValidationException::withMessages(['code' => $error]);
            }

            return $this->twoFactor->whatsappCooldown($user);
        }
        try {
            $this->emails->send(self::PURPOSE, $user, (string) $user->email);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        return $this->emails->cooldown(self::PURPOSE, $user);
    }

    /** @throws ValidationException */
    public function confirm(Request $request, User $user, ?string $password, ?string $code): void
    {
        if (TwoFactor::enabled($user)) {
            if ((string) $code === '') {
                throw ValidationException::withMessages(['code' => 'Digite o código.']);
            }
            $this->twoFactor->verify($user, (string) $code);
        } else {
            $this->withoutTwoFactor($user, $password, $code);
        }
        self::mark($request);
    }

    protected function withoutTwoFactor(User $user, ?string $password, ?string $code): void
    {
        $field = (string) $code !== '' ? 'code' : 'current_password';
        $key = 'access-confirmation:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages([$field => "Muitas tentativas. Tente de novo em {$minutes} min."]);
        }
        try {
            if ($field === 'code') {
                $row = $this->emails->verify(self::PURPOSE, $user, (string) $code);
                if (mb_strtolower((string) $row->getAttribute('email')) !== mb_strtolower((string) $user->email)) {
                    throw new RuntimeException('O e-mail mudou depois do envio. Peça um novo código.');
                }
            } elseif ((string) $password === '' || ! auth()->guard('web')->getProvider()->validateCredentials($user, ['password' => $password])) {
                throw new RuntimeException((string) $password === '' ? 'Digite a sua senha.' : 'Senha incorreta.');
            }
        } catch (RuntimeException $e) {
            RateLimiter::hit($key, 600);
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
        RateLimiter::clear($key);
    }
}
