<?php

namespace App\Http\Middleware;

use App\Services\Auth\AccessConfirmation;
use App\Services\Auth\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ação sensível: sem a identidade confirmada há pouco, responde 423, e a tela abre a janela "Confirme que é você" e repete o pedido
 * (resources/js/Components/Auth/ConfirmAccess.vue). `confirm:phone` e `confirm:two-factor` valem só na primeira vez: trocar o que
 * já existe tem a própria conferência. A do celular é a senha, então quem usa as duas etapas confirma também com o código delas: o
 * celular recebe esse código e entra na conta, e só a senha não basta para passá-lo a outro número.
 */
class ConfirmAccess
{
    public function handle(Request $request, Closure $next, ?string $first = null): Response
    {
        $user = $request->user();
        $settled = match ($first) {
            'phone' => $user?->phone_verified_at && ! TwoFactor::enabled($user),
            'two-factor' => $user && TwoFactor::enabled($user),
            default => false,
        };
        // O "acessar como" é só consulta: quem o recusa é o ReadOnlyImpersonation, sem pedir a senha de outra pessoa.
        if (! $user || $settled || AccessConfirmation::minutes() < 1 || $request->session()->has('impersonator_id') || AccessConfirmation::fresh($request)) {
            return $next($request);
        }

        return response()->json(['message' => 'Confirme que é você para continuar.', 'confirm' => AccessConfirmation::asks($user)], 423);
    }
}
