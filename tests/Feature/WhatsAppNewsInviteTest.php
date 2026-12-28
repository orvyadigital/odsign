<?php

namespace Tests\Feature;

use App\Jobs\ConfirmNewsOptOut;
use App\Models\ActivityLog;
use App\Models\Envelope;
use App\Models\Feature;
use App\Models\Integration;
use App\Models\Setting;
use App\Models\Signup;
use App\Models\User;
use App\Models\WhatsappAction;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappCode;
use App\Models\WhatsappMessage;
use App\Models\WhatsappSubscriber;
use App\Models\WhatsappTemplate;
use App\Services\Auth\PhoneLogin;
use App\Services\FeatureManager;
use App\Services\IntegrationConfigurator;
use App\Services\PersonalTraces;
use App\Services\WhatsApp\TemplateBuilder;
use App\Services\WhatsApp\WhatsAppMarketing;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\LoginHelpers;
use Tests\TestCase;

/** Os convites das novidades pelo WhatsApp (Início, cadastro e depois de assinar) e a saída pelo botão da mensagem. */
class WhatsAppNewsInviteTest extends TestCase
{
    use LoginHelpers;

    protected const SECRET = 'segredo-do-app';

    protected WhatsappTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2027-01-12 14:00', 'America/Sao_Paulo')->utc());
        Integration::updateOrCreate(['type' => 'whatsapp'], ['active' => true, 'credentials' => ['token' => 'T', 'waba_id' => '111', 'phone_number_id' => '222', 'app_id' => '333', 'app_secret' => self::SECRET, 'verify_token' => 'v', 'api_version' => 'v27.0']]);
        app(IntegrationConfigurator::class)->apply();
        Setting::put('whatsapp.marketing.enabled', '1');
        Setting::put('whatsapp.marketing.invites', '1');
        $make = function (array $form, string $id): WhatsappTemplate {
            $built = TemplateBuilder::build($form + ['language' => 'pt_BR']);

            return WhatsappTemplate::create(['meta_id' => $id, 'name' => $form['name'], 'language' => 'pt_BR', 'category' => $form['category'], 'status' => 'APPROVED', 'components' => $built['payload']['components'], 'variables' => $built['variables']]);
        };
        $this->template = $make(['name' => 'novidades', 'category' => 'MARKETING', 'body' => 'Olá, {{nome}}! Há novidades no ODSign para você.', 'button_text' => 'Ver', 'button_url' => 'https://odsign.com.br/novidades'], '9');
        $code = $make(['name' => 'codigo', 'category' => 'AUTHENTICATION', 'button_text' => 'Copiar código', 'security_recommendation' => true, 'code_expiration_minutes' => 10], '10');
        WhatsappAction::updateOrCreate(['action' => 'phone_verification'], ['whatsapp_template_id' => $code->id, 'active' => true, 'mapping' => ['body.1' => 'codigo', 'button.0' => 'codigo']]);
        $n = 0;
        Http::fake(['graph.facebook.com/*/messages*' => function () use (&$n) {
            $n++;

            return Http::response(['contacts' => [['wa_id' => '55']], 'messages' => [['id' => "wamid.M{$n}", 'message_status' => 'accepted']]]);
        }]);
    }

    protected function campaign(array $audience = ['segment' => 'all']): WhatsappCampaign
    {
        return WhatsappCampaign::create(['name' => 'Janeiro', 'kind' => 'campaign', 'status' => 'scheduled', 'scheduled_at' => now(), 'whatsapp_template_id' => $this->template->id, 'audience' => $audience])->refresh();
    }

    protected function subscriber(string $phone = '5511955550001', string $name = 'Ana Lima'): WhatsappSubscriber
    {
        return app(WhatsAppMarketing::class)->subscribe($phone, $name, 'signing');
    }

    /** Envelope assinado por Ana, com um celular que o cliente digitou. @return array{0: Envelope, 1: string} */
    protected function signed(string $email = 'ana@teste.test'): array
    {
        $this->actingAs(User::factory()->create())->post(route('envelopes.store'))->assertRedirect();
        $env = Envelope::latest('id')->first();
        $this->postJson(route('documents.store', $env), ['files' => [$this->fixturePdf()]])->assertOk();
        $this->put(route('envelopes.update', $env), ['subject' => 'Contrato', 'signing_order_enabled' => false, 'send' => true,
            'recipients' => [['name' => 'Ana Lima', 'email' => $email, 'phone' => '5511977770001', 'type' => 'signer', 'routing_order' => 1, 'channel' => 'email', 'auth_method' => 'link']],
        ])->assertSessionHasNoErrors();
        $token = $env->fresh()->recipients->sole()->issueToken();
        auth()->logout();

        return [$env, $token];
    }

    protected function webhook(array $messages): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '111', 'changes' => [['field' => 'messages', 'value' => ['messages' => $messages]]]]]]);
        $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET)], $body)->assertOk();
    }

    protected function sentCode(): string
    {
        [$request] = Http::recorded(fn (HttpRequest $r) => ($r['template']['name'] ?? null) === 'codigo')->last();

        return $request['template']['components'][0]['parameters'][0]['text'];
    }

    public function test_the_home_asks_once_and_the_answer_is_the_persons(): void
    {
        $u = User::factory()->create(['phone' => '5511911110001', 'phone_verified_at' => now()]);
        $asks = fn (bool $yes) => $this->get(route('home'))->assertOk()->assertInertia(fn ($p) => $p->where('newsInvite', $yes));
        $this->actingAs($u);
        $asks(true);
        $this->post(route('home.news'), ['accept' => false])->assertRedirect();
        $asks(false);
        $this->assertNull($u->fresh()->whatsapp_marketing_at);
        $this->assertSame(0, ActivityLog::where('action', 'updated')->where('target_id', (string) $u->id)->count());

        $u->forceFill(['whatsapp_marketing_dismissed_at' => null])->save();
        $this->withSession(['impersonator_id' => User::factory()->superadmin()->create()->id])->post(route('home.news'), ['accept' => true])->assertForbidden();
        $this->flushSession()->actingAs($u)->post(route('home.news'), ['accept' => true])->assertSessionHas('success');
        $this->assertSame('home', $u->fresh()->whatsapp_marketing_source);
        $asks(false);

        // Quem saiu não é convidado de novo, e com o marketing desligado ninguém é.
        app(WhatsAppMarketing::class)->choose($u->fresh(), false, 'button');
        $this->actingAs($u->fresh());
        $asks(false);
        Setting::put('whatsapp.marketing.enabled', '0');
        $this->actingAs(User::factory()->create(['phone' => '5511911110002', 'phone_verified_at' => now()]));
        $asks(false);
        $this->post(route('home.news'), ['accept' => true])->assertStatus(422);
    }

    /** Só o interruptor dos convites desligado, como nasce: ninguém é perguntado, e Meu perfil continua valendo. */
    public function test_with_the_invites_off_nobody_is_asked_and_the_profile_still_works(): void
    {
        [, $token] = $this->signed();
        $this->post(route('signing.consent', $token));
        $this->post(route('signing.finish', $token));
        Setting::put('whatsapp.marketing.invites', null);
        $this->get(route('signing.show', $token))->assertInertia(fn ($p) => $p->where('news', null));
        $this->postJson(route('signing.news.send', $token), ['name' => 'Ana', 'phone' => '5511955550001'])->assertNotFound();

        $this->signupReady();
        $this->post(route('signup.start'), ['email' => 'nova@teste.test']);
        $this->get(route('signup'))->assertInertia(fn ($p) => $p->where('asksNews', false));

        $u = User::factory()->create(['phone' => '5511911110001', 'phone_verified_at' => now()]);
        $this->actingAs($u)->get(route('home'))->assertInertia(fn ($p) => $p->where('newsInvite', false));
        $this->post(route('home.news'), ['accept' => true])->assertStatus(422);
        $this->put(route('settings.whatsapp-marketing.update'), ['enabled' => true])->assertSessionHas('success');
        $this->assertSame(1, app(WhatsAppMarketing::class)->count([]));
    }

    public function test_accepting_without_a_confirmed_phone_goes_to_confirm_it_and_waits(): void
    {
        $u = User::factory()->create();
        WhatsappAction::updateOrCreate(['action' => 'login_code'], WhatsappAction::where('action', 'phone_verification')->sole()->only(['whatsapp_template_id', 'active', 'mapping']));
        app(FeatureManager::class)->sync();
        Feature::where('key', PhoneLogin::FEATURE)->update(['default_enabled' => true]);
        app(FeatureManager::class)->flush();
        // O convite do celular vem antes, um por vez.
        $this->actingAs($u)->get(route('home'))->assertInertia(fn ($p) => $p->where('phoneInvite', true)->where('newsInvite', false));
        $this->post(route('home.phone.dismiss'));
        $this->get(route('home'))->assertInertia(fn ($p) => $p->where('phoneInvite', false)->where('newsInvite', true));
        $this->post(route('home.news'), ['accept' => true])->assertRedirect(route('phone.show'));
        $this->assertSame(0, app(WhatsAppMarketing::class)->count([]));
        $u->forceFill(['phone' => '5511911110001', 'phone_verified_at' => now()])->save();
        $this->assertSame(1, app(WhatsAppMarketing::class)->count([]));
    }

    public function test_the_signup_box_starts_empty_and_only_the_marked_one_counts(): void
    {
        $this->signupReady();
        $details = ['first_name' => 'Nova', 'last_name' => 'Pessoa', 'password' => '123456'];
        foreach (['sim@teste.test' => true, 'nao@teste.test' => false] as $email => $marks) {
            $this->post(route('signup.start'), ['email' => $email])->assertRedirect(route('signup'));
            $this->get(route('signup'))->assertInertia(fn ($p) => $p->where('asksNews', true)->where('news', false));
            $this->post(route('signup.details'), $details + ($marks ? ['news' => true] : []))->assertSessionHasNoErrors();
            $this->assertSame($marks, Signup::where('email', $email)->sole()->whatsapp_marketing);
            $this->post(route('signup.verify'), ['code' => $this->lastSignupCode()])->assertRedirect(route('home'));
            $this->assertSame($marks ? 'signup' : null, User::where('email', $email)->sole()->whatsapp_marketing_source);
            auth()->logout();
            $this->flushSession();
        }
        $this->assertSame(0, app(WhatsAppMarketing::class)->count([]), 'sem o celular confirmado, ninguém recebe');
    }

    public function test_who_signed_accepts_with_the_own_confirmed_phone_and_never_the_typed_one(): void
    {
        [$env, $token] = $this->signed();
        $body = ['name' => 'Ana Lima', 'phone' => '(11) 95555-0001'];
        $this->get(route('signing.show', $token))->assertInertia(fn ($p) => $p->where('state', 'sign')->where('news', null));
        $this->postJson(route('signing.news.send', $token), $body)->assertNotFound();

        $this->post(route('signing.consent', $token))->assertRedirect();
        $this->post(route('signing.finish', $token))->assertRedirect();
        $page = $this->get(route('signing.show', $token))->assertInertia(fn ($p) => $p->where('news.resend_in', 0));
        $this->assertStringNotContainsString('977770001', json_encode($page->viewData('page')['props']['news']));

        $this->postJson(route('signing.news.send', $token), ['phone' => '123'] + $body)->assertJsonValidationErrorFor('phone');
        $this->postJson(route('signing.news.send', $token), $body)->assertOk()->assertJsonMissing(['phone' => '5511955550001']);
        $this->assertSame(0, WhatsappSubscriber::count(), 'sem o código, não há aceite');
        $code = $this->sentCode();
        $this->postJson(route('signing.news.confirm', $token), ['name' => 'Ana Lima', 'code' => $code === '000000' ? '111111' : '000000'])->assertJsonValidationErrorFor('code');
        $this->postJson(route('signing.news.confirm', $token), ['name' => 'Ana Lima', 'code' => $code])->assertOk();

        $s = WhatsappSubscriber::sole();
        $this->assertSame(['5511955550001', 'Ana Lima', 'signing'], [$s->phone, $s->name, $s->source]);
        $this->assertNotNull($s->accepted_at);
        $this->get(route('signing.show', $token))->assertInertia(fn ($p) => $p->where('news', null));
        // O código foi do ODSign: não aparece na conta do cliente nem conta na cota dela.
        $m = WhatsappMessage::where('to', '5511955550001')->sole();
        $this->assertSame([null, null], [$m->account_id, $m->envelope_id]);
    }

    public function test_who_has_an_account_is_not_asked_after_signing_and_a_number_gets_few_codes(): void
    {
        User::factory()->create(['email' => 'tem@conta.test']);
        [, $token] = $this->signed('tem@conta.test');
        $this->post(route('signing.consent', $token));
        $this->post(route('signing.finish', $token));
        $this->get(route('signing.show', $token))->assertInertia(fn ($p) => $p->where('news', null));

        foreach (['a', 'b', 'c', 'd'] as $i => $who) {
            [, $token] = $this->signed("{$who}@teste.test");
            $this->post(route('signing.consent', $token));
            $this->post(route('signing.finish', $token));
            $r = $this->postJson(route('signing.news.send', $token), ['name' => 'Ana', 'phone' => '5511955550001']);
            $i < 3 ? $r->assertOk() : $r->assertJsonValidationErrorFor('phone');
        }
        $this->assertSame(3, WhatsappCode::where('purpose', 'news')->count());
    }

    public function test_campaigns_reach_who_signed_once_per_phone_and_only_where_it_makes_sense(): void
    {
        $this->subscriber();
        $this->subscriber('5511911110001', 'Maria');
        $u = User::factory()->create(['name' => 'Maria Souza']);
        $u->forceFill(['phone' => '5511911110001', 'phone_verified_at' => now(), 'whatsapp_marketing_at' => now(), 'whatsapp_marketing_source' => 'home'])->save();
        $marketing = app(WhatsAppMarketing::class);
        $this->assertSame([2, 1, 0, 0], [$marketing->count([]), $marketing->count(['segment' => 'signers']), $marketing->count(['segment' => 'signers', 'admins' => true]), $marketing->count(['segment' => 'inactive'])]);

        $c = $this->campaign();
        $this->assertSame(2, $marketing->run());
        $this->assertSame([1, 1], [$c->sends()->whereNotNull('user_id')->count(), $c->sends()->whereNotNull('whatsapp_subscriber_id')->count()]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with((string) $r['to'], '55550001')
            && $r['template']['components'][0]['parameters'][0]['text'] === 'Ana'
            && collect($r['template']['components'])->contains(fn ($x) => ($x['sub_type'] ?? null) === 'quick_reply' && $x['parameters'][0]['payload'] === WhatsAppMarketing::OPT_OUT_PAYLOAD));
    }

    public function test_the_button_takes_the_person_off_every_list_and_nothing_else_is_read(): void
    {
        Queue::fake([ConfirmNewsOptOut::class]);
        $s = $this->subscriber();
        $u = User::factory()->create();
        $u->forceFill(['phone' => '5511955550001', 'phone_verified_at' => now(), 'whatsapp_marketing_at' => now(), 'whatsapp_marketing_source' => 'home'])->save();
        WhatsappMessage::create(['to' => '5511955550001', 'action' => 'marketing', 'wamid' => 'wamid.N', 'status' => 'accepted', 'counts_quota' => false, 'template_name' => 'novidades', 'language' => 'pt_BR']);
        WhatsappMessage::create(['to' => '5511955550001', 'action' => 'signature_request', 'wamid' => 'wamid.S', 'status' => 'accepted', 'counts_quota' => false, 'template_name' => 'x', 'language' => 'pt_BR']);
        $click = fn (string $wamid, string $payload = WhatsAppMarketing::OPT_OUT_PAYLOAD) => $this->webhook([['from' => '5511955550001', 'id' => 'wamid.R', 'timestamp' => (string) now()->timestamp, 'type' => 'button', 'button' => ['payload' => $payload, 'text' => 'Não quero receber'], 'context' => ['id' => $wamid]]]);

        $click('wamid.N', 'outro');
        $click('wamid.S');
        $click('wamid.desconhecida');
        $this->webhook([['from' => '5511955550001', 'id' => 'wamid.T', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Não quero receber']]]);
        $this->assertNotNull($s->fresh()->accepted_at);
        Queue::assertNothingPushed();

        $click('wamid.N');
        $click('wamid.N');
        $this->assertNull($s->fresh()->accepted_at);
        $this->assertSame([null, 'button'], [$u->fresh()->whatsapp_marketing_at, $u->fresh()->whatsapp_marketing_source]);
        Queue::assertPushed(ConfirmNewsOptOut::class, 1);
        $this->assertSame(0, app(WhatsAppMarketing::class)->count([]));
    }

    public function test_a_marketing_template_always_has_the_button_and_an_old_one_gets_a_new_version(): void
    {
        $buttons = $this->template->component('BUTTONS')['buttons'];
        $this->assertSame(['URL', 'QUICK_REPLY'], array_column($buttons, 'type'));
        $this->assertSame([], app(WhatsAppMarketing::class)->templateIssues($this->template));

        $image = ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['https://scontent.whatsapp.net/v/imagem.png?oe=1']]];
        $old = WhatsappTemplate::create(['meta_id' => '11', 'name' => 'plano', 'language' => 'pt_BR', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [$image, ['type' => 'BODY', 'text' => 'Conheça os planos do ODSign hoje.'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver planos', 'url' => 'https://odsign.com.br/planos']]]]]);
        $this->assertStringContainsString('Não quero receber', app(WhatsAppMarketing::class)->templateIssues($old)[0]);

        $sa = User::factory()->superadmin()->create();
        $form = null;
        $this->actingAs($sa)->get(route('superadmin.whatsapp.index', ['tab' => 'marketing']))->assertInertia(function ($p) use (&$form) {
            $form = collect($p->toArray()['props']['marketing']['templates'])->firstWhere('name', 'plano')['recreate'];
        });
        $this->assertSame([$old->id, 'plano_v2', 'Ver planos'], [$form['image_from'], $form['name'], $form['button_text']]);

        $img = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($img);
        Http::fake([
            'scontent.whatsapp.net/*' => Http::response((string) ob_get_clean()),
            'graph.facebook.com/*/333/uploads*' => Http::response(['id' => 'upload:1']),
            'graph.facebook.com/*/upload:1*' => Http::response(['h' => 'HANDLE']),
            'graph.facebook.com/*/111/message_templates*' => Http::response(['id' => '12', 'status' => 'PENDING', 'category' => 'MARKETING']),
            'graph.facebook.com/*/12?*' => Http::response(['error' => ['code' => 1, 'message' => 'x']], 400),
        ]);
        $this->post(route('superadmin.whatsapp.templates.store'), $form)->assertSessionHasNoErrors();
        $new = WhatsappTemplate::where('name', 'plano_v2')->sole();
        $this->assertSame(['HANDLE'], $new->component('HEADER')['example']['header_handle']);
        $this->assertSame('Não quero receber', $new->component('BUTTONS')['buttons'][1]['text']);
    }

    public function test_the_team_sees_who_accepted_removes_and_erases(): void
    {
        $s = $this->subscriber();
        $u = User::factory()->create(['name' => 'Bruno Reis']);
        $u->forceFill(['phone' => '5511911110001', 'phone_verified_at' => now(), 'whatsapp_marketing_at' => now()->subHour(), 'whatsapp_marketing_source' => 'home'])->save();
        $this->actingAs(User::factory()->superadmin()->create());
        $this->get(route('superadmin.whatsapp.index', ['tab' => 'marketing']))->assertOk()->assertInertia(fn ($p) => $p
            ->where('marketing.kpis.accepted', 2)->where('marketing.kpis.signers', 1)
            ->where('marketing.people.data.0.kind', 'signer')->where('marketing.people.data.0.source', 'Depois de assinar')
            ->where('marketing.people.data.1.name', 'Bruno Reis')->where('marketing.people.data.1.source', 'Início'));
        $this->getJson(route('superadmin.whatsapp.marketing.people', ['q' => 'lima']))->assertJsonPath('0.id', 'signer:'.$s->id)->assertJsonMissing(['phone' => '5511955550001']);
        $this->post(route('superadmin.whatsapp.marketing.single'), ['person' => 'signer:'.$s->id, 'template_id' => $this->template->id])->assertSessionHasNoErrors();
        $this->assertSame(1, WhatsappMessage::where('to', '5511955550001')->count());

        $this->post(route('superadmin.whatsapp.marketing.drop', ['user', $u->id]))->assertSessionHas('success');
        $this->post(route('superadmin.whatsapp.marketing.drop', ['signer', $s->id]))->assertSessionHas('success');
        $this->assertSame([null, null], [$u->fresh()->whatsapp_marketing_at, $s->fresh()->accepted_at]);
        $this->post(route('superadmin.whatsapp.marketing.single'), ['person' => 'signer:'.$s->id, 'template_id' => $this->template->id])->assertSessionHasErrors('person');

        $this->delete(route('superadmin.whatsapp.marketing.forget', $s->id))->assertSessionHas('success');
        $this->assertModelMissing($s);
        $this->assertSame(0, WhatsappMessage::where('to', '5511955550001')->count());
        $this->assertStringNotContainsString('5511955550001', (string) json_encode(ActivityLog::all()));
        $this->assertStringNotContainsString('Ana Lima', (string) json_encode(ActivityLog::all()));
    }

    public function test_who_left_is_kept_for_a_year_and_goes_with_the_account(): void
    {
        $gone = $this->subscriber('5511955550002');
        app(WhatsAppMarketing::class)->unsubscribe($gone, 'button');
        $stays = $this->subscriber('5511955550003');
        Carbon::setTestNow(now()->addYear()->addDay());
        $this->artisan('model:prune', ['--model' => [WhatsappSubscriber::class]]);
        $this->assertModelMissing($gone);
        $this->assertModelExists($stays);

        $u = User::factory()->create(['phone' => '5511955550003', 'phone_verified_at' => now()]);
        app(PersonalTraces::class)->user($u);
        $this->assertModelMissing($stays);
    }
}
