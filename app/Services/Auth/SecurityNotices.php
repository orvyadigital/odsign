<?php

namespace App\Services\Auth;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Notifier;
use App\Support\Dates;
use App\Support\Network;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Avisos de segurança por e-mail à própria pessoa (28/12/2026): entrada por uma rede em que ela nunca esteve, senha trocada, celular
 * confirmado, token da API criado e códigos errados demais. Sem link para clicar, para não ensinar a clicar em e-mail de segurança;
 * sem preferência para desligar; e uma falha aqui nunca interrompe a ação.
 */
class SecurityNotices
{
    protected const KNOWN_DAYS = 180;

    /**
     * Antes de registrar a entrada: a rede é nova para a pessoa? Compara só o começo do endereço, porque o final muda a cada conexão
     * no celular. A primeira entrada da conta não avisa, e sai no máximo um aviso por dia.
     */
    public static function signedIn(User $user, string $method): void
    {
        self::safely($user, function () use ($user, $method) {
            $ip = request()->ip();
            $here = Network::prefix($ip, 2, 4);
            if ($here === '' || $method === 'signup' || ! $user->last_login_at) {
                return;
            }
            $known = ActivityLog::where('target_type', 'User')->where('target_id', (string) $user->id)->where('action', 'login')
                ->where('created_at', '>=', now()->subDays(self::KNOWN_DAYS))->whereNotNull('ip')->distinct()->pluck('ip')
                ->contains(fn (string $past) => Network::prefix($past, 2, 4) === $here);
            if ($known || ! Cache::add('security-notice-login:'.$user->id, 1, now()->addDay())) {
                return;
            }
            self::mail($user, 'Novo acesso à sua conta', 'Alguém entrou na sua conta por uma conexão que ainda não conhecíamos.', [
                ['label' => 'Forma de entrar', 'value' => LoginHandoffs::METHODS[$method] ?? 'senha'],
                ['label' => 'Endereço da conexão', 'value' => (string) $ip],
            ]);
        });
    }

    public static function passwordChanged(User $user): void
    {
        // Quem aceita um convite cria a primeira senha: ainda não há acesso a proteger.
        self::safely($user, fn () => $user->last_login_at && self::mail($user, 'Sua senha foi alterada', 'A senha da sua conta acabou de ser alterada, e os outros navegadores e aparelhos precisam entrar de novo.'));
    }

    public static function phoneConfirmed(User $user, string $masked): void
    {
        self::safely($user, fn () => self::mail($user, 'Celular confirmado na sua conta', 'Este celular passa a receber os códigos para entrar e para criar uma nova senha.', [['label' => 'Celular', 'value' => $masked]]));
    }

    public static function tokenCreated(User $user, string $name): void
    {
        self::safely($user, fn () => self::mail($user, 'Token da API criado', 'Quem tem este token usa a API do '.config('app.name').' em seu nome.', [['label' => 'Token', 'value' => $name]]));
    }

    public static function codesBlocked(User $user): void
    {
        self::safely($user, fn () => Cache::add('security-notice-codes:'.$user->id, 1, now()->addDay())
            && self::mail($user, 'Muitos códigos na sua conta', 'Pausamos os códigos da sua conta até amanhã, porque houve pedidos ou erros demais em um dia.'));
    }

    /** @param  list<array{label: string, value: string}>  $details */
    protected static function mail(User $user, string $subject, string $lead, array $details = []): void
    {
        $app = config('app.name');
        app(Notifier::class)->plain((string) $user->email, $subject.' — '.$app, $subject, [
            "Se foi você, não precisa fazer nada. Se não foi, abra o {$app}, crie uma nova senha em Esqueci minha senha e confira as suas configurações de segurança.",
        ], options: ['lead' => $lead, 'details' => [...$details, ['label' => 'Quando', 'value' => Dates::dateTime(now())]]]);
    }

    protected static function safely(User $user, callable $notice): void
    {
        if (! config('auth.security_notices', false) || ! $user->email) {
            return;
        }
        try {
            $notice();
        } catch (\Throwable $e) {
            Log::warning('Falha no aviso de segurança', ['user_id' => $user->id, 'error' => Notifier::safeError($e)]);
        }
    }
}
