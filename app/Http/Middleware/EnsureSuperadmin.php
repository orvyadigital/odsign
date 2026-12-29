<?php

namespace App\Http\Middleware;

use App\Services\Auth\TwoFactor;
use App\Support\SuperadminModules;
use App\Support\Tenant;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Libera a área do Superadmin e remove o escopo por conta. Com módulos (`superadmin:accounts,users`), só para quem tem um
 * deles.
 */
class EnsureSuperadmin
{
    /** Quando a pessoa entrou e quando usou a área pela última vez, na sessão. */
    protected const SINCE = 'superadmin.since';

    protected const SEEN = 'superadmin.seen';

    /** A entrada conferida (LoginHandoffs) começa a contar o tempo. */
    public static function begin(Request $request): void
    {
        $request->session()->put([self::SINCE => time(), self::SEEN => time()]);
    }

    /** Sessão curta da equipe (config auth.superadmin_session): entrou há muitas horas ou deixou a área parada. */
    protected static function stale(Request $request): bool
    {
        $hours = (int) config('auth.superadmin_session.hours', 0);
        $idle = (int) config('auth.superadmin_session.idle_minutes', 0);

        return ($hours > 0 && time() - (int) $request->session()->get(self::SINCE, 0) > $hours * 3600)
            || ($idle > 0 && time() - (int) $request->session()->get(self::SEEN, 0) > $idle * 60);
    }

    /** A pessoa entrou há mais horas do que a área aceita? É o que encerra também a CLI, que tem o próprio tempo sem uso. */
    public static function over(Session $session): bool
    {
        $hours = (int) config('auth.superadmin_session.hours', 0);
        $since = (int) $session->get(self::SINCE, 0);

        return $hours > 0 && $since > 0 && time() - $since > $hours * 3600;
    }

    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $user = $request->user();
        abort_unless($user && $user->is_superadmin && ! $request->session()->has('impersonator_id'), 403);
        if (self::stale($request)) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $message = 'A sessão do Superadmin terminou. Entre de novo.';
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(401, $message);
            }
            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('login')->with('status', $message);
        }
        // A atualização automática do Painel não é uso da área: sem isto, a sessão nunca ficaria parada com ele aberto.
        if (! $request->routeIs('superadmin.resources')) {
            $request->session()->put(self::SEEN, time());
        }
        // Verificação em duas etapas obrigatória, pelo app autenticador ou pelo WhatsApp: sem ela, a área não abre e a pessoa vai ativar em Segurança.
        if (TwoFactor::missing($user)) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(403, 'Ative a verificação em duas etapas em Configurações › Segurança para abrir o Superadmin.');
            }

            return redirect()->route('settings.security')->with('error', TwoFactor::enabled($user) ? 'Troque a verificação em duas etapas para o app autenticador para abrir o Superadmin.' : 'Ative a verificação em duas etapas para abrir o Superadmin.');
        }
        if ($modules) {
            abort_unless(SuperadminModules::any($user, ...$modules), 403, 'Módulo desativado.');
        }
        Tenant::clear();
        // Todo filtro das listas do Superadmin é um texto só: uma lista no lugar dele no endereço é ignorada.
        if ($request->isMethod('GET')) {
            $request->query->replace(array_filter($request->query->all(), 'is_scalar'));
        }

        return $next($request);
    }
}
