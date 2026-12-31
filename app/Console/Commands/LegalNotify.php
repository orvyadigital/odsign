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
 * Aviso de mudança da Política de privacidade e do Acordo de tratamento de dados aos administradores (docs/legal;
 * não é mais obrigatório desde 30/12/2026): o e-mail e o sino (`account.legal_changed`), uma vez por pessoa e por versão. Roda sozinho na
 * migração da versão publicada (2026_12_11_140000_go_live_ai_whatsapp_signing) e pode ser repetido sem duplicar o sino;
 * o e-mail só sai de novo com --resend. A conta de demonstração da Apple fica de fora.
 */
class LegalNotify extends Command
{
    protected $signature = 'legal:notify {--dry-run : Só conta quem receberia} {--resend : Manda o e-mail também a quem já recebeu o sino desta versão}';

    protected $description = 'Avisa os administradores da versão nova da Política de privacidade e do Acordo de tratamento de dados';

    /** Texto da 2.18.11, não enviado. Desde a 2.18.12, a versão nova não pede aviso (docs/legal/textos-2.18.12.md): refazer antes de usar. */
    public const SUMMARY = 'A Política de privacidade agora diz que os convites e os códigos pelo WhatsApp saem do mesmo número em que a nossa equipe atende, e que as respostas chegam a ela. Também diz que o assistente do chat pode consultar e mudar a conta, a pedido do administrador.';

    public const LINES = [
        'Publicamos a versão 2.18.11 da Política de privacidade, dos Termos de uso e do Acordo de tratamento de dados do ODSign, em vigor desde 30/12/2026.',
        'Os convites, os códigos e os avisos pelo WhatsApp saem agora do (45) 3189-0029, o mesmo número em que a nossa equipe atende. O que alguém responder a essas mensagens chega à equipe, que usa só para atender a pessoa. O sistema que envia os convites não guarda o que ela escreve.',
        'O chat aparece no site e no aplicativo, no navegador. O assistente virtual tira dúvidas e, com a identidade confirmada, consulta a conta. A pedido de um administrador, e só depois da confirmação dele, também muda o plano, a forma de pagamento, os dados da conta e os usuários. Ele não vê nem altera documentos ou envelopes.',
        'A Política e os Termos dizem como é o aceite antes de assinar: a pessoa marca uma caixa, que vem desmarcada.',
        'A Política também explica os avisos de segurança por e-mail.',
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
