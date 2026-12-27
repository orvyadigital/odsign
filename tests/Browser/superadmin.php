<?php

/**
 * As telas do Superadmin nos testes de navegador (superadmin.spec.ts), no banco de tests/Browser/.app (env.mjs):
 *
 *   php tests/Browser/superadmin.php dados              contas e envios fictícios, com nomes compridos; devolve os ids em JSON
 *   php tests/Browser/superadmin.php membro ['<json>']  membro novo da equipe, com os módulos da lista ou com todos; devolve o
 *                                                       e-mail e o código das duas etapas
 */

use App\Http\Controllers\Superadmin\TeamController;
use App\Models\Account;
use App\Models\Envelope;
use App\Models\EnvelopeProof;
use App\Models\FeatureOverride;
use App\Models\Plan;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappSubscriber;
use App\Models\WhatsappTemplate;
use App\Services\Auth\Totp;
use App\Services\FeatureManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Nunca o banco de verdade, como em app.php.
if ($app->configurationIsCached() || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== __DIR__.'/.app/banco.sqlite') {
    fwrite(STDERR, "Recusado: este comando só usa o banco de tests/Browser/.app (npm run e2e).\n");
    exit(1);
}

$person = function (array $attributes): User {
    $user = (new User)->forceFill($attributes + [
        'password' => 'senha-de-teste', 'role' => 'admin', 'status' => 'active', 'timezone' => 'America/Sao_Paulo', 'email_verified_at' => now(),
    ]);
    $user->save();

    return $user;
};

switch ($argv[1] ?? '') {
    case 'dados':
        $long = Account::where('email', 'associacao@example.com')->first();
        if (! $long) {
            $plan = Plan::create(['name' => 'Plano com desconto', 'price' => 34.52, 'discount_pct' => 16, 'cycle' => 'monthly', 'max_envelopes_month' => 20, 'active' => true]);
            $long = Account::create(['name' => 'Associação Beneficente dos Profissionais da Educação do Município de São José do Rio Preto', 'email' => 'associacao@example.com', 'plan_id' => $plan->id, 'status' => 'active']);
            $maria = $person(['account_id' => $long->id, 'name' => 'Maria Aparecida dos Santos Oliveira', 'email' => 'maria@example.com']);
            // Painel: um job que falhou de vez e uma prova que não saiu.
            DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\DeliverWebhook']), 'exception' => 'RuntimeException: O destino não respondeu', 'failed_at' => now()]);
            $envelope = Envelope::forceCreate(['account_id' => $long->id, 'sender_id' => $maria->id, 'subject' => 'Contrato', 'status' => 'completed', 'completed_at' => now()]);
            // Listas: assinatura à espera do pagamento, cobrança com a descrição sem espaços e avisos que falharam.
            $row = ['account_id' => $long->id, 'created_at' => now(), 'updated_at' => now()];
            DB::table('subscriptions')->insert($row + ['plan_id' => $plan->id, 'status' => 'pending', 'value' => 1234.52, 'discount' => 100, 'next_due_date' => now()->addDays(9)->toDateString()]);
            DB::table('payments')->insert($row + ['value' => 98765.43, 'due_date' => now()->subDays(3)->toDateString(), 'status' => 'overdue', 'description' => str_repeat('Descrição', 14)]);
            $failed = $row + ['to' => '5511987654321', 'action' => 'signing_invite', 'status' => 'failed', 'failed_at' => now()];
            DB::table('sms_messages')->insert([
                $failed + ['provider' => 'smsmais', 'body' => 'ODSign: documento para assinar.', 'error' => 'A SMS Mais está fora do ar ou sem resposta. Tente de novo em alguns minutos.'],
                array_replace($failed, ['status' => 'uncertain', 'failed_at' => null]) + ['provider' => 'smsmais', 'body' => 'ODSign: documento para assinar.', 'error' => null],
            ]);
            DB::table('whatsapp_messages')->insert($failed + ['template_name' => 'odsign_convite_para_assinar_documento', 'error_code' => '131026', 'error' => 'A Meta não entregou: o número não tem WhatsApp ou não aceitou os termos de uso.']);
            // Marketing do WhatsApp: um modelo aprovado e duas campanhas de nome comprido, uma com resultado e outra parada pela Meta.
            $template = WhatsappTemplate::create(['name' => 'novidades_de_janeiro_para_quem_ja_usa', 'language' => 'pt_BR', 'category' => 'MARKETING', 'status' => 'APPROVED', 'variables' => ['body.1' => 'nome'], 'components' => [
                ['type' => 'BODY', 'text' => 'Olá, {{1}}! Agora dá para assinar pelo WhatsApp sem abrir nenhum link.'], ['type' => 'FOOTER', 'text' => 'Você aceitou receber novidades do ODSign.'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Conhecer', 'url' => 'https://example.com/novidades']]]]]);
            WhatsappTemplate::create(['name' => 'limite_de_envelopes_do_mes_quase_no_fim', 'language' => 'pt_BR', 'category' => 'MARKETING', 'status' => 'DELETED', 'components' => [
                ['type' => 'BODY', 'text' => 'Oi, {{1}}! Sua conta já usou {{2}} envelopes do mês.'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver planos', 'url' => 'https://app.odsign.com.br/w/{{1}}']]]]]);
            WhatsappSubscriber::create(['phone' => '5511955550001', 'name' => 'Maximiliano Albuquerque de Vasconcelos Cavalcanti Neto', 'source' => 'signing', 'accepted_at' => now()]);
            $campaign = ['whatsapp_template_id' => $template->id, 'audience' => ['segment' => 'all'], 'started_at' => now()];
            $sent = WhatsappCampaign::create($campaign + ['name' => 'Novidades de janeiro para quem já usa o ODSign há mais de um ano', 'kind' => 'campaign', 'status' => 'sent', 'finished_at' => now()]);
            $sent->sends()->create(['user_id' => $maria->id, 'status' => 'sent', 'whatsapp_message_id' => DB::table('whatsapp_messages')->insertGetId($row + ['to' => '5511987654321', 'action' => 'marketing', 'status' => 'read'])]);
            WhatsappCampaign::create($campaign + ['name' => 'Primeiro envio', 'kind' => 'automation', 'trigger' => 'first_send', 'delay_days' => 3, 'status' => 'paused', 'status_detail' => 'Meta (131048): limite antispam: muitas mensagens bloqueadas ou denunciadas; reduza o volume.']);
            EnvelopeProof::forceCreate(['envelope_id' => $envelope->id, 'account_id' => $long->id, 'kind' => 'timestamp', 'status' => 'failed', 'subject_sha256' => str_repeat('a', 64), 'attempts' => 9, 'last_attempt_at' => now(), 'last_error' => 'A autoridade do carimbo não respondeu.']);
        }
        echo json_encode(['conta' => $long->id, 'pessoa' => User::where('email', 'maria@example.com')->value('id')]);
        break;

    case 'membro':
        $secret = Totp::secret();
        $member = $person(['name' => 'Sueli Suporte', 'email' => 'sueli-'.Str::lower(Str::random(10)).'@example.com', 'is_superadmin' => true, 'account_id' => User::where('email', 'rita@example.com')->value('account_id'),
            'two_factor_method' => 'totp', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()]);
        if (isset($argv[2])) {
            $modules = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            foreach (array_keys(TeamController::MODULES) as $key) {
                FeatureOverride::create(['feature_key' => $key, 'scope' => 'user', 'scope_id' => $member->id, 'enabled' => in_array($key, $modules, true)]);
            }
            app(FeatureManager::class)->flush();
        }
        echo json_encode(['email' => $member->email, 'code' => Totp::code($secret)]);
        break;

    default:
        fwrite(STDERR, "Uso: php tests/Browser/superadmin.php dados | membro ['<módulos em json>']\n");
        exit(1);
}
