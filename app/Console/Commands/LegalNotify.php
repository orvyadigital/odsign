<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Mobile\ReviewAccount;
use App\Services\Notifications\AccountAlerts;
use App\Services\Notifier;
use App\Services\SignupService;
use App\Support\LegalInfo;
use Illuminate\Console\Command;

/**
 * Aviso de mudança da Política de privacidade e do Acordo de tratamento de dados aos administradores (Política, seção
 * 16; docs/legal): o e-mail e o sino (`account.legal_changed`), uma vez por pessoa e por versão. Roda sozinho na
 * migração da versão publicada (2026_12_11_140000_go_live_ai_whatsapp_signing) e pode ser repetido sem duplicar o sino;
 * o e-mail só sai de novo com --resend. A conta de demonstração da Apple fica de fora.
 */
class LegalNotify extends Command
{
    protected $signature = 'legal:notify {--dry-run : Só conta quem receberia} {--resend : Manda o e-mail também a quem já recebeu o sino desta versão}';

    protected $description = 'Avisa os administradores da versão nova da Política de privacidade e do Acordo de tratamento de dados';

    /** Texto da versão atual (LegalInfo::VERSION). O da 2.18.7 não foi enviado, por decisão do dono (docs/legal/textos-2.18.7.md). */
    public const SUMMARY = 'A Política de privacidade agora explica as novidades do ODSign pelo WhatsApp, só para quem aceitar receber.';

    public const LINES = [
        'Publicamos a versão 2.18.7 da Política de privacidade do ODSign, em vigor desde 26/12/2026. Os Termos de uso e o Acordo de tratamento de dados não mudaram.',
        'O ODSign pode enviar novidades e ofertas pelo WhatsApp só a quem aceitar. Ninguém entra na lista sozinho: a opção vem desmarcada, e toda mensagem tem o botão Não quero receber.',
        'O nome, o celular e o e-mail que você informa nos envelopes e nos contatos nunca são usados para isso.',
        'Se tiver dúvidas, fale conosco pelo canal de privacidade indicado na Política.',
    ];

    public function handle(Notifier $notifier, AccountAlerts $alerts): int
    {
        $version = LegalInfo::VERSION;
        $privacy = app(SignupService::class)->privacyUrl();
        $sent = 0;
        Account::query()->orderBy('id')->each(function (Account $account) use ($notifier, $alerts, $version, $privacy, &$sent) {
            $admins = User::where('account_id', $account->id)->where('role', 'admin')->where('status', 'active')
                ->where('email', '!=', ReviewAccount::EMAIL)->get();
            if ($admins->isEmpty()) {
                return;
            }
            foreach ($admins as $admin) {
                $already = UserNotification::where('user_id', $admin->id)->where('type', 'account.legal_changed')->where('group_key', "legal:{$version}")->exists();
                if ($already && ! $this->option('resend')) {
                    continue;
                }
                $sent++;
                if (! $this->option('dry-run')) {
                    $notifier->plain($admin->email, 'Mudança nos Termos de uso e na Política de privacidade do ODSign', 'Termos de uso e Política de privacidade '.$version, self::LINES, $privacy ? 'Ler a Política de privacidade' : null, $privacy);
                }
            }
            if (! $this->option('dry-run')) {
                $alerts->legalChanged($account, $version, self::SUMMARY);
            }
        });
        $this->info(($this->option('dry-run') ? 'Receberiam' : 'Avisados').": {$sent} administradores (versão {$version}).");

        return self::SUCCESS;
    }
}
