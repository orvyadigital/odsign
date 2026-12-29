<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappCampaignSend;
use App\Models\WhatsappMessage;
use App\Models\WhatsappSubscriber;
use App\Models\WhatsappTemplate;
use App\Services\PersonalTraces;
use App\Services\WhatsApp\TemplateBuilder;
use App\Services\WhatsApp\TemplateSchema;
use App\Services\WhatsApp\WhatsAppMarketing;
use App\Support\Dates;
use App\Support\ListPage;
use App\Support\NameSearch;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Superadmin › WhatsApp › Marketing: campanhas, automações e envio único, só a quem confirmou o celular e aceitou
 * receber. As regras de quem recebe e de quando sai ficam em App\Services\WhatsApp\WhatsAppMarketing.
 */
class WhatsAppMarketingController extends Controller
{
    /** O que ainda dá para editar: nada saiu, ou é uma automação, que muda para quem ainda vai entrar. */
    protected const EDITABLE = ['draft', 'scheduled'];

    public function __construct(protected WhatsAppMarketing $marketing) {}

    /** @return array<string, mixed> a aba, na página do WhatsApp (WhatsAppController::index) */
    public function props(): array
    {
        $since = now()->subDays(30);
        $sent = WhatsappMessage::where('action', WhatsAppMarketing::ACTION)->where('created_at', '>=', $since)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $page = ListPage::of(WhatsappCampaign::with('template')->latest('id'), 25, 'campanhas');
        $people = ListPage::of($this->marketing->accepted(), 25, 'pessoas');
        $results = $this->results(collect($page->items())->pluck('id')->all());

        return [
            'enabled' => $this->marketing->enabled(),
            'obstacle' => $this->marketing->enabled() ? $this->marketing->obstacle() : null,
            'invites' => (bool) Setting::get('whatsapp.marketing.invites', false),
            'daily_limit' => $this->marketing->dailyLimit(),
            'min_days' => $this->marketing->minDays(),
            'sent_today' => $this->marketing->sentToday(),
            'hours' => [Dates::DAY_STARTS, Dates::DAY_ENDS],
            'kpis' => [
                'accepted' => $people->total(),
                'signers' => $this->marketing->subscribers()->count(),
                // Aceitaram no cadastro ou no Início e ainda não confirmaram o celular.
                'waiting' => User::where('status', 'active')->whereNotNull('whatsapp_marketing_at')->whereNull('phone_verified_at')->count(),
                'people' => User::where('status', 'active')->whereNotNull('phone_verified_at')->count(),
                'left' => User::whereNotNull('whatsapp_marketing_off_at')->where('whatsapp_marketing_off_at', '>=', $since)->count() + WhatsappSubscriber::where('off_at', '>=', $since)->count(),
                'sent' => (int) $sent->except(['failed', 'skipped', 'canceled'])->sum(),
                'delivered' => (int) (($sent['delivered'] ?? 0) + ($sent['read'] ?? 0)),
                'read' => (int) ($sent['read'] ?? 0),
            ],
            'segments' => $this->options(WhatsAppMarketing::SEGMENTS),
            'triggers' => $this->options(WhatsAppMarketing::TRIGGERS),
            'plans' => Plan::query()->orderBy('name')->get(['id', 'name'])->map(fn (Plan $p) => ['value' => $p->id, 'label' => $p->name])->values(),
            'templates' => $this->templates(),
            'people' => ['meta' => ListPage::meta($people), 'data' => collect($people->items())->map(fn (WhatsappSubscriber $p) => [
                'kind' => $p->getAttribute('kind'), 'id' => $p->id, 'name' => $p->name, 'phone' => Phone::mask($p->phone),
                'source' => WhatsAppMarketing::SOURCES[$p->source] ?? null, 'at' => $p->accepted_at?->toIso8601String(),
            ])->values()->all()],
            'campaigns' => ['meta' => ListPage::meta($page), 'data' => collect($page->items())->map(fn (WhatsappCampaign $c) => $this->row($c, $results[$c->id] ?? []))->values()->all()],
        ];
    }

    /**
     * Todos os modelos de marketing, os que dá para enviar primeiro e os que saíram da Meta por último, cada um com o que impede.
     *
     * @return list<array<string, mixed>>
     */
    protected function templates(): array
    {
        return WhatsappTemplate::where('category', 'MARKETING')->orderBy('name')->orderBy('id')->get()->map(fn (WhatsappTemplate $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'status' => $t->status,
            'status_label' => WhatsappTemplate::STATUS_LABELS[$t->status] ?? $t->status,
            'preview' => TemplateSchema::preview($t),
            'issue' => $this->marketing->templateIssues($t)[0] ?? null,
            'recreate' => $t->status === 'DELETED' || TemplateBuilder::optOutIndex($t) === null ? TemplateBuilder::recreation($t) : null,
        ])->sortBy(fn (array $t) => $t['issue'] === null ? 0 : ($t['status'] === 'DELETED' ? 2 : 1))->values()->all();
    }

    /** @return list<array{value: string, label: string}> */
    protected function options(array $labels): array
    {
        return array_map(fn ($value) => ['value' => $value, 'label' => $labels[$value]], array_keys($labels));
    }

    /**
     * Resultado de cada campanha, pelas situações que a Meta devolveu.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, int>>
     */
    protected function results(array $ids): array
    {
        $out = [];
        $rows = WhatsappCampaignSend::query()->whereIn('whatsapp_campaign_id', $ids)->leftJoin('whatsapp_messages', 'whatsapp_messages.id', '=', 'whatsapp_campaign_sends.whatsapp_message_id')
            ->selectRaw('whatsapp_campaign_id, whatsapp_campaign_sends.status as send_status, whatsapp_messages.status as message_status, count(*) as total')
            ->groupBy('whatsapp_campaign_id', 'whatsapp_campaign_sends.status', 'whatsapp_messages.status')->toBase()->get();
        foreach ($rows as $r) {
            $c = &$out[(int) $r->whatsapp_campaign_id];
            $c ??= ['waiting' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'skipped' => 0];
            $n = (int) $r->total;
            $c[match ($r->send_status) {
                'pending', 'queued' => 'waiting',
                default => $r->send_status,
            }] += $n;
            $c['delivered'] += $r->send_status === 'sent' && in_array($r->message_status, ['delivered', 'read'], true) ? $n : 0;
            $c['read'] += $r->send_status === 'sent' && $r->message_status === 'read' ? $n : 0;
            unset($c);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    protected function row(WhatsappCampaign $c, array $result): array
    {
        $at = Dates::local($c->scheduled_at);

        return [
            'id' => $c->id,
            'name' => $c->name,
            'kind' => $c->kind,
            'kind_label' => WhatsappCampaign::KINDS[$c->kind] ?? $c->kind,
            'status' => $c->status,
            'status_label' => WhatsappCampaign::STATUS_LABELS[$c->status] ?? $c->status,
            'status_detail' => $c->status_detail,
            'template_id' => $c->whatsapp_template_id,
            'template' => $c->template?->name,
            'segment' => $c->audience['segment'] ?? 'all',
            'plan_id' => $c->audience['plan_id'] ?? null,
            'admins' => (bool) ($c->audience['admins'] ?? false),
            'trigger' => $c->trigger,
            'trigger_label' => $c->trigger ? (WhatsAppMarketing::TRIGGERS[$c->trigger] ?? null) : null,
            'delay_days' => $c->delay_days,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(),
            'date' => $at?->toDateString(),
            'hour' => $at?->hour,
            'at' => ($c->finished_at ?? $c->started_at ?? $c->created_at)?->toIso8601String(),
            'editable' => $this->editable($c),
            'results' => $result ?: null,
        ];
    }

    protected function editable(WhatsappCampaign $c): bool
    {
        return in_array($c->status, self::EDITABLE, true) || $c->kind === 'automation' && $c->status === 'paused';
    }

    public function settings(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'invites' => ['required', 'boolean'],
            'daily_limit' => ['required', 'integer', 'min:1', 'max:10000'],
            'min_days' => ['required', 'integer', 'min:1', 'max:90'],
        ], [], ['daily_limit' => 'limite por dia', 'min_days' => 'intervalo']);
        Setting::logged('WhatsApp › Marketing', function () use ($data) {
            Setting::put('whatsapp.marketing.enabled', $data['enabled'] ? '1' : '0');
            Setting::put('whatsapp.marketing.invites', $data['invites'] ? '1' : '0');
            Setting::put('whatsapp.marketing.daily_limit', (string) $data['daily_limit']);
            Setting::put('whatsapp.marketing.min_days', (string) $data['min_days']);
        });

        return back()->with('success', 'Ajustes do marketing salvos.');
    }

    /** Quantas pessoas a escolha alcança agora (JSON, enquanto a campanha é montada). */
    public function audience(Request $request)
    {
        return response()->json(['total' => $this->marketing->count($this->validAudience($request))]);
    }

    /** Pessoas que aceitaram receber, para o envio único (JSON). */
    public function people(Request $request)
    {
        $q = NameSearch::typed($request);
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $digits = (string) preg_replace('/\D+/', '', $q);
        $signers = $this->marketing->subscribers()->where(fn (Builder $w) => $w->where(fn (Builder $n) => NameSearch::apply($n, $q))
            ->when(strlen($digits) >= 3 && ! preg_match('/[\p{L}@_]/u', $q), fn (Builder $p) => $p->orWhereLike('phone', "%{$digits}%")));

        return response()->json($this->marketing->reachable()->search($q)->orderBy('name')->orderBy('id')->limit(8)->get()
            ->map(fn (User $u) => ['id' => 'user:'.$u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => Phone::mask((string) $u->phone)])->toBase()
            ->concat($signers->orderBy('name')->orderBy('id')->limit(8)->get()->map(fn (WhatsappSubscriber $s) => ['id' => 'signer:'.$s->id, 'name' => $s->name, 'email' => null, 'phone' => Phone::mask($s->phone)]))
            ->take(8)->values());
    }

    public function single(Request $request)
    {
        $data = $request->validate(['person' => ['required', 'string', 'regex:/^(user|signer):\d{1,18}$/'], 'template_id' => ['required', 'integer']], [], ['person' => 'pessoa', 'template_id' => 'modelo']);
        [$kind, $id] = explode(':', $data['person']);
        // Fora do attempt: "não encontrado" responde 404 com a frase da página, e não o erro interno.
        $person = $this->person($kind, $id);
        $template = WhatsappTemplate::findOrFail($data['template_id']);
        $this->attempt('person', fn () => $this->marketing->single($person, $template, $request->user()));

        return back()->with('success', 'Mensagem na fila. O resultado aparece na lista.');
    }

    protected function person(string $kind, string $id): User|WhatsappSubscriber
    {
        return $kind === 'user' ? User::findOrFail($id) : WhatsappSubscriber::findOrFail($id);
    }

    /** Pedido feito por outro canal (Fale conosco, privacidade): a pessoa sai da lista, e só ela pode voltar. */
    public function drop(string $kind, string $id)
    {
        $person = $this->person($kind, $id);
        if ($person instanceof User) {
            $this->marketing->choose($person, false, 'team');
        } else {
            // A saída vale para o celular, em todos os cadastros.
            $this->marketing->optOut($person->phone, 'team');
            ActivityLog::record('whatsapp_marketing_changed', null, ['signer' => $person->id, 'accepts' => false, 'source' => 'team'], 'quem assinou sem cadastro (saiu)');
        }

        return back()->with('success', 'Saiu da lista: não recebe mais novidades.');
    }

    /** Apaga os dados de quem assinou, sem cadastro, e aceitou. */
    public function forget(string $id, PersonalTraces $traces)
    {
        $traces->subscriber(WhatsappSubscriber::findOrFail($id));
        ActivityLog::record('whatsapp_marketing_deleted', null, ['signer' => (int) $id]);

        return back()->with('success', 'Dados excluídos.');
    }

    public function store(Request $request)
    {
        [$data, $at] = $this->valid($request);
        $c = WhatsappCampaign::create($data + ['status' => 'draft', 'created_by' => $request->user()->id]);

        return $this->started($request, $c, $at);
    }

    public function update(Request $request, WhatsappCampaign $whatsappCampaign)
    {
        abort_unless($this->editable($whatsappCampaign), 422, 'Esta campanha já começou e não pode mais ser editada. Duplique para criar outra.');
        [$data, $at] = $this->valid($request);
        unset($data['kind']);
        $whatsappCampaign->update($data + ['status' => 'draft', 'scheduled_at' => null]);

        return $this->started($request, $whatsappCampaign->fresh(), $at);
    }

    protected function started(Request $request, WhatsappCampaign $c, ?Carbon $at)
    {
        if ($request->input('when') === 'draft') {
            return back()->with('success', 'Rascunho salvo.');
        }
        try {
            $this->marketing->start($c, $at);
        } catch (RuntimeException $e) {
            // O que foi montado fica como rascunho, com o motivo.
            return back()->with('error', 'Salva como rascunho. '.$e->getMessage());
        }

        return back()->with('success', match (true) {
            $c->kind === 'automation' => 'Automação ativa.',
            $at !== null => 'Campanha agendada para '.Dates::dateTime($at).'.',
            Dates::isDaytime(now()) => 'Campanha iniciada: as mensagens saem aos poucos.',
            default => 'Campanha pronta: começa a sair às '.Dates::DAY_STARTS.'h.',
        });
    }

    public function move(WhatsappCampaign $whatsappCampaign, string $move)
    {
        $c = $whatsappCampaign;
        [$from, $done] = match ($move) {
            'pausar' => [['scheduled', 'sending', 'active'], 'Pausada: nada mais sai até você retomar.'],
            'retomar' => [['paused'], 'Retomada.'],
            default => [['scheduled', 'sending', 'active', 'paused'], 'Cancelada: quem ainda esperava não recebe.'],
        };
        abort_unless(in_array($c->status, $from, true), 422, 'A situação mudou. Atualize a página e confira.');
        try {
            match ($move) {
                'pausar' => $this->marketing->pause($c),
                'retomar' => $this->marketing->resume($c),
                default => $this->marketing->cancel($c),
            };
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $done);
    }

    public function destroy(WhatsappCampaign $whatsappCampaign)
    {
        abort_if(in_array($whatsappCampaign->status, ['scheduled', ...WhatsappCampaign::RUNNING], true), 422, 'Cancele ou pause antes de excluir.');
        $whatsappCampaign->delete();

        return back()->with('success', 'Excluída.');
    }

    /** @return array{0: array<string, mixed>, 1: Carbon|null} os dados da campanha e a hora marcada */
    protected function valid(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['campaign', 'automation'])],
            'name' => ['required', 'string', 'max:120'],
            'template_id' => ['required', Rule::exists('whatsapp_templates', 'id')->where('category', 'MARKETING')],
            'trigger' => ['nullable', 'required_if:kind,automation', Rule::in(array_keys(WhatsAppMarketing::TRIGGERS))],
            'delay_days' => ['nullable', 'required_if:kind,automation', 'integer', 'min:0', 'max:365'],
            'when' => ['required', Rule::in(['draft', 'now', 'schedule'])],
            'date' => ['nullable', 'required_if:when,schedule', 'date_format:Y-m-d'],
            'hour' => ['nullable', 'required_if:when,schedule', 'integer', 'min:'.Dates::DAY_STARTS, 'max:'.(Dates::DAY_ENDS - 1)],
        ], [], ['name' => 'nome', 'template_id' => 'modelo', 'trigger' => 'gatilho', 'delay_days' => 'dias', 'date' => 'data', 'hour' => 'hora']);
        $automation = $data['kind'] === 'automation';
        $at = ! $automation && $data['when'] === 'schedule' ? Carbon::createFromFormat('Y-m-d H:i', sprintf('%s %02d:00', $data['date'], $data['hour']), Dates::tz())->utc() : null;
        if ($at?->isPast()) {
            throw ValidationException::withMessages(['date' => 'Escolha uma data e hora no futuro.']);
        }

        return [[
            'kind' => $data['kind'],
            'name' => $data['name'],
            'whatsapp_template_id' => $data['template_id'],
            'audience' => $this->validAudience($request),
            'trigger' => $automation ? $data['trigger'] : null,
            'delay_days' => $automation ? $data['delay_days'] : 0,
        ], $at];
    }

    /** @return array{segment: string, plan_id: int|null, admins: bool} */
    protected function validAudience(Request $request): array
    {
        $data = $request->validate([
            'segment' => ['nullable', Rule::in(array_keys(WhatsAppMarketing::SEGMENTS))],
            'plan_id' => ['nullable', 'integer', Rule::exists('plans', 'id')],
            'admins' => ['nullable', 'boolean'],
        ], [], ['segment' => 'público', 'plan_id' => 'plano']);

        return ['segment' => $data['segment'] ?? 'all', 'plan_id' => isset($data['plan_id']) ? (int) $data['plan_id'] : null, 'admins' => (bool) ($data['admins'] ?? false)];
    }

    protected function attempt(string $field, callable $do): void
    {
        try {
            $do();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }
}
