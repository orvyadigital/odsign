<?php

namespace App\Services\WhatsApp;

use App\Jobs\ConfirmNewsOptOut;
use App\Jobs\SendMarketingMessage;
use App\Models\ActivityLog;
use App\Models\Envelope;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappCampaignSend;
use App\Models\WhatsappMessage;
use App\Models\WhatsappSubscriber;
use App\Models\WhatsappTemplate;
use App\Services\PhoneVerification;
use App\Support\Dates;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Marketing pelo WhatsApp da plataforma (Superadmin › WhatsApp › Marketing, 26/12/2026): campanhas, automações e envios
 * únicos, com os modelos da categoria Marketing aprovados pela Meta.
 *
 * O público é só quem aceitou receber, com o celular confirmado: quem tem cadastro (Início, cadastro, confirmação do celular ou
 * Meu perfil) e quem assinou e, na tela depois de assinar, deu e confirmou o próprio número (SignerNews). Os celulares que os
 * clientes digitam nunca entram: os dados são deles, para o envelope, e a Meta exige o aceite de cada pessoa. Toda mensagem leva
 * o botão Não quero receber, que tira a pessoa da lista na hora. O número é o mesmo dos convites e dos códigos: denúncia de marketing derruba os dois.
 *
 * Nasce desligado. Sai só pela Cloud API, das 8h às 20h, com teto por dia e intervalo por pessoa, e para sozinho quando a
 * Meta acusa problema de qualidade.
 */
class WhatsAppMarketing
{
    /** Ação das mensagens no histórico. */
    public const ACTION = 'marketing';

    public const VARIABLES = ['nome', 'empresa'];

    public const SEGMENTS = [
        'all' => 'Todas as pessoas que aceitaram',
        'new' => 'Cadastro nos últimos 30 dias',
        'never_sent' => 'Nunca enviaram um documento',
        'inactive' => 'Já enviaram, mas não nos últimos 30 dias',
        'signers' => 'Assinaram um documento e não têm cadastro',
    ];

    /** O que põe a pessoa numa automação, contado em dias. */
    public const TRIGGERS = [
        'welcome' => 'Depois de aceitar receber',
        'first_send' => 'Depois do cadastro, sem nenhum envio',
        'inactive' => 'Depois do último envio, sem enviar de novo',
    ];

    /** Onde a pessoa escolheu: a origem do aceite ou, para quem saiu, da saída. */
    public const SOURCES = [
        'home' => 'Início', 'signup' => 'Cadastro', 'phone' => 'Confirmação do celular', 'profile' => 'Meu perfil', 'signing' => 'Depois de assinar',
        'whatsapp' => 'WhatsApp', 'button' => 'Botão da mensagem', 'team' => 'Equipe',
    ];

    /** O que o botão Não quero receber devolve ao webhook. */
    public const OPT_OUT_PAYLOAD = 'novidades:sair';

    /** Ação, no histórico, da resposta a quem saiu pelo botão. */
    public const OPT_OUT_ACTION = 'marketing_off';

    /** Mensagens por minuto: a Meta avalia a qualidade aos poucos, e dá tempo de parar. */
    public const BATCH = 20;

    public const MAX_ATTEMPTS = 3;

    public const DAILY_LIMIT = 100;

    public const MIN_DAYS = 7;

    /** Erros da Meta que valem para a campanha inteira, e não para uma pessoa: ela para. */
    public const HALTS = [368, 131031, 131042, 131048, 131063, 131064, 132000, 132001, 132005, 132007, 132012, 132015, 132016];

    /** A pessoa tocou em parar as mensagens de marketing no próprio WhatsApp. */
    public const OPTED_OUT = 131050;

    /** A Meta não conseguiu usar a mídia da mensagem. */
    protected const BAD_MEDIA = [131052, 131053];

    public function __construct(protected WhatsAppService $whatsapp, protected TemplateImage $images) {}

    // ---------------------------------------------------------------- configuração

    public function enabled(): bool
    {
        return (bool) Setting::get('whatsapp.marketing.enabled', false);
    }

    /** Os convites na tela (Início, cadastro e depois de assinar): interruptor próprio, que nasce desligado. */
    public function inviting(): bool
    {
        return $this->enabled() && (bool) Setting::get('whatsapp.marketing.invites', false);
    }

    public function dailyLimit(): int
    {
        return (int) Setting::get('whatsapp.marketing.daily_limit', self::DAILY_LIMIT);
    }

    public function minDays(): int
    {
        return (int) Setting::get('whatsapp.marketing.min_days', self::MIN_DAYS);
    }

    /** Por que nada sai agora (null: pode sair). O horário é conferido à parte. */
    public function obstacle(): ?string
    {
        return match (true) {
            ! $this->enabled() => 'O marketing pelo WhatsApp está desligado.',
            $this->whatsapp->qrMode() => 'Com o QR Code em uso, o marketing não sai: um número comum é bloqueado pelo WhatsApp. Use a Cloud API da Meta.',
            ! $this->whatsapp->configured() => 'Conecte a Cloud API da Meta na aba Conexão.',
            $this->quality() === 'RED' => 'A Meta classificou a qualidade do número como baixa. O marketing espera ela melhorar, para não prejudicar os convites e os códigos.',
            default => null,
        };
    }

    protected function quality(): ?string
    {
        $id = (string) ($this->whatsapp->credentials()['phone_number_id'] ?? '');
        $number = collect($this->whatsapp->snapshot()['numbers'] ?? [])->first(fn ($n) => (string) ($n['id'] ?? '') === $id);

        return $number['quality_rating'] ?? null;
    }

    /** @return list<string> por que o modelo não serve para marketing (vazio: serve) */
    public function templateIssues(?WhatsappTemplate $t): array
    {
        return match (true) {
            ! $t => ['O modelo foi excluído. Escolha outro.'],
            $t->status === 'DELETED' => ['O modelo não existe mais na Meta. Crie de novo para usar.'],
            $t->category !== 'MARKETING' => ['Use um modelo da categoria Marketing.'],
            ! $t->isApproved() => ['O modelo não está aprovado pela Meta ('.mb_strtolower(WhatsappTemplate::STATUS_LABELS[$t->status] ?? $t->status).').'],
            default => TemplateSchema::issues($t, 'MARKETING', self::VARIABLES, TemplateSchema::autoMapping($t, self::VARIABLES), ['image' => true, 'opt_out' => true]),
        };
    }

    // ---------------------------------------------------------------- aceite

    public static function accepts(User $u): bool
    {
        return (bool) $u->whatsapp_marketing_at;
    }

    /** A escolha da própria pessoa. Fica a data e onde foi feita: é a prova do aceite. */
    public function choose(User $u, bool $accepts, string $source): void
    {
        if ($accepts === self::accepts($u)) {
            return;
        }
        $this->mark($u, $accepts, $source);
        if (! $accepts && $u->phone && $u->phone_verified_at) {
            $this->leave([$u->phone], $source, verified: true);
        }
    }

    protected function mark(User $u, bool $accepts, string $source): void
    {
        $u->forceFill($accepts
            ? ['whatsapp_marketing_at' => now(), 'whatsapp_marketing_source' => $source, 'whatsapp_marketing_off_at' => null]
            : ['whatsapp_marketing_at' => null, 'whatsapp_marketing_source' => $source, 'whatsapp_marketing_off_at' => now()])->save();
        ActivityLog::record('whatsapp_marketing_changed', $u, ['accepts' => $accepts, 'source' => $source], $u->activityLabel().($accepts ? ' (aceitou)' : ' (saiu)'));
    }

    /**
     * O mesmo celular pode ter aceitado depois de assinar ou em outro cadastro: quem sai, sai de todos.
     *
     * @param  list<string>  $phones
     * @param  bool  $verified  dos cadastros, só os que confirmaram o celular
     * @return bool alguém estava na lista e saiu
     */
    protected function leave(array $phones, string $source, bool $verified = false): bool
    {
        $users = User::whereIn('phone', $phones)->whereNotNull('whatsapp_marketing_at')->when($verified, fn (Builder $q) => $q->whereNotNull('phone_verified_at'))->get();
        $subscribers = WhatsappSubscriber::whereIn('phone', $phones)->whereNotNull('accepted_at')->get();
        $users->each(fn (User $u) => $this->mark($u, false, $source));
        $subscribers->each(fn (WhatsappSubscriber $s) => $this->unsubscribe($s, $source));

        return $users->isNotEmpty() || $subscribers->isNotEmpty();
    }

    /** O convite do Início: uma vez, para quem ainda não escolheu e tem, ou consegue confirmar, o celular. */
    public function invites(User $u): bool
    {
        return $this->inviting() && $u->status === 'active' && ! self::accepts($u) && ! $u->whatsapp_marketing_off_at && ! $u->whatsapp_marketing_dismissed_at
            && ($u->phone_verified_at || app(PhoneVerification::class)->available());
    }

    /** Aceite de quem assinou, com o celular que a própria pessoa confirmou. */
    public function subscribe(string $phone, string $name, string $source): WhatsappSubscriber
    {
        return WhatsappSubscriber::updateOrCreate(['phone' => Phone::stored($phone)], ['name' => $name, 'source' => $source, 'accepted_at' => now(), 'off_at' => null]);
    }

    public function unsubscribe(WhatsappSubscriber $s, string $source): void
    {
        $s->update(['accepted_at' => null, 'off_at' => now(), 'source' => $source]);
    }

    /**
     * Webhook messages: o clique no Não quero receber de uma mensagem de marketing nossa. Do resto, nada é lido.
     *
     * @param  array<int, mixed>  $messages
     */
    public function incoming(array $messages): void
    {
        foreach ($messages as $m) {
            if (! is_array($m) || ($m['type'] ?? null) !== 'button' || ($m['button']['payload'] ?? null) !== self::OPT_OUT_PAYLOAD || ! is_string($m['context']['id'] ?? null)) {
                continue;
            }
            $message = WhatsappMessage::where('wamid', $m['context']['id'])->where('action', self::ACTION)->first();
            if ($message && $message->to !== '' && $this->optOut($message->to, 'button')) {
                ConfirmNewsOptOut::dispatch($message->to);
            }
        }
    }

    /**
     * Webhook user_preferences: a pessoa parou ou retomou as mensagens de marketing no próprio WhatsApp. Retomar lá só devolve
     * o aceite de quem tinha saído por lá: quem nunca aceitou aqui, ou saiu pelo perfil, continua fora.
     *
     * @param  array<string, mixed>  $value
     */
    public function preferences(array $value): void
    {
        foreach (is_array($value['user_preferences'] ?? null) ? $value['user_preferences'] : [] as $p) {
            if (! is_array($p) || ($p['category'] ?? null) !== 'marketing_messages' || ! is_string($p['wa_id'] ?? null)) {
                continue;
            }
            match ($p['value'] ?? null) {
                'stop' => $this->optOut($p['wa_id']),
                'resume' => $this->back($p['wa_id']),
                default => null,
            };
        }
    }

    /** @return bool alguém estava na lista e saiu */
    public function optOut(string $phone, string $source = 'whatsapp'): bool
    {
        return $this->leave(Phone::fromWhatsapp($phone), $source);
    }

    protected function back(string $phone): void
    {
        $phones = Phone::fromWhatsapp($phone);
        User::whereIn('phone', $phones)->whereNull('whatsapp_marketing_at')->where('whatsapp_marketing_source', 'whatsapp')->get()->each(fn (User $u) => $this->choose($u, true, 'whatsapp'));
        WhatsappSubscriber::whereIn('phone', $phones)->whereNull('accepted_at')->where('source', 'whatsapp')->update(['accepted_at' => now(), 'off_at' => null]);
    }

    // ---------------------------------------------------------------- público

    /** Quem tem cadastro e pode receber: cadastro ativo, celular confirmado e aceite. @return Builder<User> */
    public function reachable(): Builder
    {
        return User::query()->where('status', 'active')->whereNotNull('phone')->whereNotNull('phone_verified_at')->whereNotNull('whatsapp_marketing_at')
            ->where(fn (Builder $q) => $q->whereNull('account_id')->orWhereHas('account', fn (Builder $a) => $a->where('status', 'active')));
    }

    /**
     * @param  array{segment?: string, plan_id?: int|null, admins?: bool}  $audience
     * @return Builder<User>
     */
    public function audience(array $audience): Builder
    {
        $q = $this->reachable();
        match ($audience['segment'] ?? 'all') {
            'new' => $q->where('users.created_at', '>=', now()->subDays(30)),
            'never_sent' => $q->whereNotIn('users.id', $this->senders()),
            'inactive' => $q->whereIn('users.id', $this->senders())->whereNotIn('users.id', $this->senders()->where('sent_at', '>=', now()->subDays(30))),
            'signers' => $q->whereRaw('1 = 0'),
            default => null,
        };
        if ($plan = $audience['plan_id'] ?? null) {
            $q->whereHas('account', fn (Builder $a) => $a->where('plan_id', $plan));
        }
        if (! empty($audience['admins'])) {
            $q->where('role', 'admin');
        }

        return $q;
    }

    /**
     * Quem assinou e aceitou, sem cadastro. Plano, administrador e o que a pessoa enviou só existem em quem tem cadastro, e o
     * celular que já recebe pelo cadastro não entra de novo.
     *
     * @param  array{segment?: string, plan_id?: int|null, admins?: bool}  $audience
     * @return Builder<WhatsappSubscriber>
     */
    public function subscribers(array $audience = []): Builder
    {
        $q = WhatsappSubscriber::query()->whereNotNull('accepted_at')->whereNotIn('phone', $this->reachable()->select('phone'));

        return in_array($audience['segment'] ?? 'all', ['all', 'signers'], true) && empty($audience['plan_id']) && empty($audience['admins']) ? $q : $q->whereRaw('1 = 0');
    }

    /** Todos os que aceitaram e podem receber, os mais novos primeiro (Superadmin). @return Builder<WhatsappSubscriber> */
    public function accepted(): Builder
    {
        $users = $this->reachable()->toBase()->selectRaw("'user' as kind, users.id as id, users.name as name, users.phone as phone, users.whatsapp_marketing_source as source, users.whatsapp_marketing_at as accepted_at");
        $signers = $this->subscribers()->toBase()->selectRaw("'signer' as kind, id, name, phone, source, accepted_at");

        return WhatsappSubscriber::query()->fromSub($users->unionAll($signers), 'whatsapp_subscribers')->orderByDesc('accepted_at')->orderBy('kind')->orderByDesc('id');
    }

    /** Quantas mensagens a campanha manda: o mesmo celular em dois cadastros recebe uma. */
    public function count(array $audience): int
    {
        return $this->audience($audience)->distinct()->count('phone') + $this->subscribers($audience)->count();
    }

    /** Dos que assinaram, só o aceite conta como acontecimento. @return Builder<WhatsappSubscriber> */
    protected function dueSubscribers(WhatsappCampaign $c): Builder
    {
        $q = $this->subscribers($c->audience ?? []);

        return $c->trigger === 'welcome' ? $q->whereBetween('accepted_at', $this->window($c)) : $q->whereRaw('1 = 0');
    }

    /**
     * Quando o acontecimento tem de ter sido para o prazo vencer agora, e depois que a automação começou: ligar uma automação nunca
     * dispara para quem já passou do prazo antes.
     *
     * @return array{Carbon, Carbon}
     */
    protected function window(WhatsappCampaign $c): array
    {
        return [($c->started_at ?? now())->copy()->subDays($c->delay_days), now()->subDays($c->delay_days)];
    }

    /** @return Builder<Envelope> quem já enviou documento */
    protected function senders(): Builder
    {
        return Envelope::withoutGlobalScopes()->where('is_template', false)->whereNotNull('sent_at')->whereNotNull('sender_id')->select('sender_id');
    }

    /**
     * Quem entra na automação agora (window).
     *
     * @return Builder<User>
     */
    protected function due(WhatsappCampaign $c): Builder
    {
        [$since, $until] = $this->window($c);
        $q = $this->audience($c->audience ?? []);

        return match ($c->trigger) {
            'welcome' => $q->whereBetween('whatsapp_marketing_at', [$since, $until]),
            'first_send' => $q->whereBetween('users.created_at', [$since, $until])->whereNotIn('users.id', $this->senders()),
            'inactive' => $q->whereIn('users.id', $this->senders()->whereBetween('sent_at', [$since, $until]))
                ->whereNotIn('users.id', $this->senders()->where('sent_at', '>', $until)),
            default => $q->whereRaw('1 = 0'),
        };
    }

    // ---------------------------------------------------------------- campanhas

    /** Começa agora (scheduled com a hora de agora), na hora marcada ou, na automação, já ativa. */
    public function start(WhatsappCampaign $c, ?Carbon $at = null): void
    {
        $this->assertCanSend($c->template);
        $c->update($c->kind === 'automation'
            ? ['status' => 'active', 'started_at' => now(), 'status_detail' => null]
            : ['status' => 'scheduled', 'scheduled_at' => $at ?? now(), 'status_detail' => null]);
    }

    public function pause(WhatsappCampaign $c, ?string $why = null): void
    {
        $c->update(['status' => 'paused', 'status_detail' => $why ? mb_substr($why, 0, 500) : null]);
        $c->sends()->where('status', 'queued')->whereNull('whatsapp_message_id')->update(['status' => 'pending']);
    }

    public function resume(WhatsappCampaign $c): void
    {
        $this->assertCanSend($c->template);
        $c->update(['status_detail' => null] + match (true) {
            $c->kind === 'automation' => ['status' => 'active', 'started_at' => now()],
            (bool) $c->started_at => ['status' => 'sending'],
            default => ['status' => 'scheduled'],
        });
    }

    public function cancel(WhatsappCampaign $c): void
    {
        $c->update(['status' => 'canceled', 'finished_at' => now(), 'status_detail' => null]);
        $c->sends()->whereIn('status', ['pending', 'queued'])->update(['status' => 'skipped', 'reason' => 'Campanha cancelada.']);
    }

    /** Envio único, na hora, a uma pessoa que aceitou: sem o horário nem o intervalo das campanhas, porque alguém decidiu mandar. */
    public function single(User|WhatsappSubscriber $to, WhatsappTemplate $t, ?User $by): WhatsappCampaign
    {
        $this->assertCanSend($t);
        if (! $this->receives($to)) {
            throw new RuntimeException('Esta pessoa não aceitou receber novidades pelo WhatsApp, ou saiu da lista.');
        }
        $campaign = DB::transaction(function () use ($to, $t, $by) {
            $c = WhatsappCampaign::create(['name' => 'Envio único · '.$t->name, 'kind' => 'single', 'status' => 'sending', 'whatsapp_template_id' => $t->id, 'started_at' => now(), 'created_by' => $by?->id]);
            $c->sends()->create([$to instanceof User ? 'user_id' : 'whatsapp_subscriber_id' => $to->id, 'status' => 'queued']);

            return $c;
        });
        SendMarketingMessage::dispatch($campaign->sends()->sole()->id);

        return $campaign;
    }

    /** A pessoa ainda está na lista? */
    protected function receives(User|WhatsappSubscriber $to): bool
    {
        return $to instanceof User ? $this->reachable()->whereKey($to->id)->exists() : WhatsappSubscriber::whereKey($to->id)->whereNotNull('accepted_at')->exists();
    }

    protected function assertCanSend(?WhatsappTemplate $t): void
    {
        if ($why = $this->obstacle() ?? ($this->templateIssues($t)[0] ?? null)) {
            throw new RuntimeException($why);
        }
    }

    // ---------------------------------------------------------------- a cada minuto

    /** Põe na fila o próximo lote. @return int mensagens que foram para a fila */
    public function run(): int
    {
        if ($this->obstacle() || ! Dates::isDaytime(now())) {
            return 0;
        }
        if (! WhatsappCampaign::whereIn('status', ['scheduled', ...WhatsappCampaign::RUNNING])->exists()) {
            return 0;
        }
        foreach (WhatsappCampaign::with('template')->where('kind', 'campaign')->where('status', 'scheduled')->where('scheduled_at', '<=', now())->get() as $c) {
            if ($this->ready($c)) {
                $this->enroll($c, $this->audience($c->audience ?? []), $this->subscribers($c->audience ?? []), ['status' => 'sending', 'started_at' => now()]);
            }
        }
        foreach (WhatsappCampaign::with('template')->where('kind', 'automation')->where('status', 'active')->get() as $c) {
            if ($this->ready($c)) {
                $this->enroll($c, $this->due($c), $this->dueSubscribers($c));
            }
        }

        $n = $this->dispatchNext(min(self::BATCH, max(0, $this->dailyLimit() - $this->sentToday())));
        WhatsappCampaign::whereIn('kind', ['campaign', 'single'])->where('status', 'sending')
            ->whereDoesntHave('sends', fn (Builder $q) => $q->whereIn('status', ['pending', 'queued']))
            ->update(['status' => 'sent', 'finished_at' => now()]);

        return $n;
    }

    /** O modelo ainda serve? Senão, a campanha para com o motivo. */
    protected function ready(WhatsappCampaign $c): bool
    {
        if ($issues = $this->templateIssues($c->template)) {
            $this->pause($c, $issues[0]);
        }

        return ! $issues;
    }

    /**
     * @param  Builder<User>  $people
     * @param  Builder<WhatsappSubscriber>  $signers
     * @param  array<string, mixed>  $change  o que muda na campanha ao entrar o público
     */
    protected function enroll(WhatsappCampaign $c, Builder $people, Builder $signers, array $change = []): void
    {
        DB::transaction(function () use ($c, $people, $signers, $change) {
            // Cancelada ou pausada enquanto o público era montado: não volta a andar.
            if (WhatsappCampaign::whereKey($c->id)->lockForUpdate()->value('status') !== $c->status) {
                return;
            }
            // A janela da automação só cresce: quem já entrou não é gravado de novo a cada minuto.
            $in = fn (string $column) => WhatsappCampaignSend::where('whatsapp_campaign_id', $c->id)->whereNotNull($column)->pluck($column);
            $add = fn (string $column, iterable $ids) => collect($ids)->diff($in($column))->chunk(500)->each(fn ($chunk) => WhatsappCampaignSend::insertOrIgnore(
                $chunk->map(fn ($id) => ['whatsapp_campaign_id' => $c->id, $column => $id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()])->values()->all()
            ));
            $add('user_id', $people->orderBy('users.id')->get(['users.id', 'users.phone'])->unique('phone')->pluck('id'));
            $add('whatsapp_subscriber_id', $signers->orderBy('id')->pluck('id'));
            if ($change) {
                $c->update($change);
            }
        });
    }

    protected function dispatchNext(int $limit): int
    {
        if ($limit < 1) {
            return 0;
        }
        $ids = WhatsappCampaignSend::where('status', 'pending')->whereHas('campaign', fn (Builder $q) => $q->whereIn('status', WhatsappCampaign::RUNNING))
            ->orderBy('attempts')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            if (WhatsappCampaignSend::whereKey($id)->where('status', 'pending')->update(['status' => 'queued', 'updated_at' => now()])) {
                SendMarketingMessage::dispatch($id);
            }
        }

        return $ids->count();
    }

    /** O teto do dia protege o limite de conversas do número na Meta, dividido com os convites. */
    public function sentToday(): int
    {
        return WhatsappMessage::where('action', self::ACTION)->where('created_at', '>=', now(Dates::tz())->startOfDay()->utc())->count()
            + WhatsappCampaignSend::where('status', 'queued')->whereNull('whatsapp_message_id')->count();
    }

    // ---------------------------------------------------------------- envio

    /** Confere tudo de novo e envia. */
    public function deliver(WhatsappCampaignSend $send): void
    {
        $c = $send->campaign;
        $u = $send->person();
        $single = $c?->kind === 'single';
        if ($send->status !== 'queued' || $send->whatsapp_message_id || ! $c || ! $u) {
            return;
        }
        if ($this->obstacle() || ! in_array($c->status, WhatsappCampaign::RUNNING, true) || ! $single && ! Dates::isDaytime(now())) {
            $send->update(['status' => 'pending']);

            return;
        }
        if (! $this->ready($c)) {
            return;
        }
        if ($why = $this->skips($send, $c, $u)) {
            $send->update(['status' => 'skipped', 'reason' => $why]);
            $this->finish($c);

            return;
        }
        try {
            $image = TemplateImage::url($c->template) ? $this->images->mediaId($c->template) : null;
        } catch (MetaApiException $e) {
            // Sem a imagem, nada sai: a falha de rede espera; a do modelo vale para todos, e a campanha para.
            $retry = $e->transient() && $send->attempts + 1 < self::MAX_ATTEMPTS;
            $retry ? $send->update(['status' => 'pending', 'attempts' => $send->attempts + 1]) : $this->pause($c, $e->getMessage());

            return;
        }
        $mapping = TemplateSchema::autoMapping($c->template, self::VARIABLES);
        $values = ['nome' => str($u->name)->before(' ')->toString(), 'empresa' => $u instanceof User ? $u->account?->name : null];
        $message = $this->whatsapp->createMarketing($c->template, $u);
        $send->update(['whatsapp_message_id' => $message->id, 'attempts' => $send->attempts + 1]);
        $error = $this->whatsapp->deliver($message, TemplateSchema::components($c->template, $mapping, $values, ['image' => $image, 'replies' => [TemplateBuilder::optOutIndex($c->template) => self::OPT_OUT_PAYLOAD]]));
        if ($error?->transient() && $send->attempts < self::MAX_ATTEMPTS) {
            // Limite da Meta ou rede: nada saiu, e a pessoa volta para a espera.
            $send->update(['status' => 'pending', 'whatsapp_message_id' => null]);
            $message->delete();

            return;
        }
        if ($message->status === 'failed') {
            $this->failed($message);
        } else {
            $send->update(['status' => 'sent', 'reason' => null]);
        }
        $this->finish($c);
    }

    /** O envio único termina na hora, também à noite; a campanha, no minuto seguinte à última mensagem (run). */
    protected function finish(WhatsappCampaign $c): void
    {
        if ($c->kind === 'single') {
            WhatsappCampaign::whereKey($c->id)->where('status', 'sending')->update(['status' => 'sent', 'finished_at' => now()]);
        }
    }

    protected function skips(WhatsappCampaignSend $send, WhatsappCampaign $c, User|WhatsappSubscriber $u): ?string
    {
        if (! $this->receives($u)) {
            return 'Saiu da lista antes do envio.';
        }
        if ($u instanceof WhatsappSubscriber && in_array('empresa', TemplateSchema::autoMapping($c->template, self::VARIABLES), true)) {
            return 'O modelo fala da empresa, e quem só assinou não tem conta.';
        }
        // Quem voltou a usar o ODSign enquanto esperava não recebe o "sentimos sua falta".
        if ($u instanceof User && in_array($c->trigger, ['first_send', 'inactive'], true) && $this->senders()->where('sender_id', $u->id)->where('sent_at', '>=', $send->created_at)->exists()) {
            return 'Enviou um documento antes da mensagem.';
        }
        $recent = $c->kind !== 'single' && $this->minDays() > 0 && WhatsappMessage::where('action', self::ACTION)->where('to', Phone::stored((string) $u->phone))
            ->whereNotIn('status', ['failed', 'skipped', 'canceled'])->where('created_at', '>', now()->subDays($this->minDays()))->exists();

        return $recent ? 'Recebeu outra mensagem de marketing há menos de '.$this->minDays().' dias.' : null;
    }

    /** Falha dita na hora ou depois, pelo webhook: quem saiu sai da lista, e o problema de todos para a campanha. */
    public function failed(WhatsappMessage $message): void
    {
        $code = (int) $message->error_code;
        $send = WhatsappCampaignSend::with('campaign')->where('whatsapp_message_id', $message->id)->first();
        $send?->update(['status' => 'failed', 'reason' => mb_substr((string) $message->error, 0, 200)]);
        if (in_array($code, self::BAD_MEDIA, true) && $send?->campaign?->template) {
            $this->images->forget($send->campaign->template);
        }
        if ($code === self::OPTED_OUT) {
            $this->optOut((string) $message->to);
        } elseif (in_array($code, self::HALTS, true) && $send?->campaign && in_array($send->campaign->status, WhatsappCampaign::RUNNING, true)) {
            $this->pause($send->campaign, (string) $message->error);
        }
    }
}
