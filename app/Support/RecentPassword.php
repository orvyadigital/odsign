<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Senha confirmada há pouco: trocar o e-mail de login ou o celular confirmado (os canais de recuperação da senha e do
 * código por SMS) pede a senha atual. Depois de confirmada, vale por SECONDS segundos na sessão, para o reenvio do código
 * ou uma segunda troca não pedirem de novo. Mesma chave da sessão do password.confirm do Laravel.
 */
final class RecentPassword
{
    public const SECONDS = 900;

    public const KEY = 'auth.password_confirmed_at';

    /** Erros seguidos antes de esperar DECAY segundos: somam os de todas as telas que pedem a senha atual. */
    public const MAX_ATTEMPTS = 5;

    public const DECAY = 600;

    public static function fresh(Request $request): bool
    {
        return time() - (int) $request->session()->get(self::KEY, 0) < self::SECONDS;
    }

    /** Confere a senha atual (campo current_password), a não ser que ela tenha sido confirmada há pouco. */
    public static function require(Request $request): void
    {
        if (self::fresh($request)) {
            return;
        }
        $password = (string) $request->input('current_password', '');
        if ($password === '' || ! $request->user()) {
            throw ValidationException::withMessages(['current_password' => 'Confirme com a sua senha atual.']);
        }
        self::check($request->user(), $password);
        $request->session()->put(self::KEY, time());
    }

    /**
     * Confere a senha atual de quem já entrou. A tentativa conta antes da conferência: pedidos simultâneos não passam do limite, e uma
     * sessão aberta em mãos erradas não descobre a senha experimentando uma tela depois da outra.
     *
     * @throws ValidationException no campo $field
     */
    public static function check(User $user, string $password, string $field = 'current_password', string $wrong = 'Senha atual incorreta.'): void
    {
        $key = self::attemptsKey($user);
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS) || RateLimiter::hit($key, self::DECAY) > self::MAX_ATTEMPTS) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages([$field => "Muitas tentativas. Tente de novo em {$minutes} min."]);
        }
        if (! auth()->guard('web')->getProvider()->validateCredentials($user, ['password' => $password])) {
            throw ValidationException::withMessages([$field => $wrong]);
        }
        RateLimiter::clear($key);
    }

    /** O contador de erros da pessoa, o mesmo do "Confirme que é você" (AccessConfirmation). */
    public static function attemptsKey(User $user): string
    {
        return 'access-confirmation:'.$user->getKey();
    }
}
