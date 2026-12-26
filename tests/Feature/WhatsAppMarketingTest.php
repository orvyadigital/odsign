<?php

namespace Tests\Feature;

use App\Jobs\SendMarketingMessage;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Envelope;
use App\Models\Integration;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappCampaignSend;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Services\IntegrationConfigurator;
use App\Services\WhatsApp\TemplateBuilder;
use App\Services\WhatsApp\WhatsAppMarketing;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Superadmin › WhatsApp › Marketing: só a quem tem cadastro e aceitou, com teto, intervalo, horário e parada sozinha. */
class WhatsAppMarketingTest extends TestCase
{
    protected const SECRET = 'segredo-do-app';

    protected User $sa;

    protected WhatsappTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2027-01-12 14:00', 'America/Sao_Paulo')->utc());
        Integration::create(['type' => 'whatsapp', 'active' => true, 'credentials' => ['token' => 'T', 'waba_id' => '111', 'phone_number_id' => '222', 'app_id' => '333', 'app_secret' => self::SECRET, 'verify_token' => 'v', 'api_version' => 'v27.0']]);
        app(IntegrationConfigurator::class)->apply();
        Setting::put('whatsapp.marketing.enabled', '1');
        $built = TemplateBuilder::build(['name' => 'novidades', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Olá, {{nome}}! Há novidades no ODSign para você.', 'footer' => 'Para sair: Meu perfil.', 'button_text' => 'Ver', 'button_url' => 'https://odsign.com.br/novidades']);
        $this->template = WhatsappTemplate::create(['meta_id' => '9', 'name' => 'novidades', 'language' => 'pt_BR', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => $built['payload']['components'], 'variables' => $built['variables']]);
        $this->sa = User::factory()->superadmin()->create();
    }

    protected function person(string $phone, array $data = []): User
    {
        $u = User::factory()->create(['name' => 'Maria Souza']);
        $u->forceFill($data + ['phone' => $phone, 'phone_verified_at' => now(), 'whatsapp_marketing_at' => now()->subDay(), 'whatsapp_marketing_source' => 'profile'])->save();

        return $u;
    }

    protected function meta(array $response = [], int $status = 200): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*/messages*' => function () use (&$n, $response, $status) {
            $n++;

            return Http::response($response ?: ['contacts' => [['wa_id' => '55']], 'messages' => [['id' => "wamid.M{$n}", 'message_status' => 'accepted']]], $status);
        }]);
    }

    protected function campaign(array $data = []): WhatsappCampaign
    {
        return WhatsappCampaign::create($data + ['name' => 'Janeiro', 'kind' => 'campaign', 'status' => 'scheduled', 'scheduled_at' => now(), 'whatsapp_template_id' => $this->template->id, 'audience' => ['segment' => 'all']])->refresh();
    }

    protected function envelope(User $u): Envelope
    {
        return Envelope::forceCreate(['account_id' => $u->account_id, 'sender_id' => $u->id, 'subject' => 'Contrato', 'status' => 'sent', 'sent_at' => now()]);
    }

    protected function run_(): int
    {
        return app(WhatsAppMarketing::class)->run();
    }

    protected function webhook(string $field, array $value): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '111', 'changes' => [['field' => $field, 'value' => $value]]]]]);
        $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET)], $body)->assertOk();
    }

    public function test_only_registered_people_who_accepted_receive_and_never_the_numbers_customers_typed(): void
    {
        $this->meta();
        $yes = $this->person('5511911110001');
        $this->person('5511911110002', ['whatsapp_marketing_at' => null]);
        $this->person('5511911110003', ['phone_verified_at' => null]);
        $this->person('5511911110004', ['status' => 'inactive']);
        Contact::create(['account_id' => $yes->account_id, 'name' => 'Contato do cliente', 'phone' => '5511922220001']);
        $e = $this->envelope($yes);
        $e->recipients()->create(['name' => 'Signatário', 'phone' => '5511922220002', 'channel' => 'whatsapp', 'role' => 'signer', 'routing_order' => 1]);

        $c = $this->campaign();
        $this->assertSame(1, $this->run_());
        $this->run_();

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with((string) $r['to'], '11110001') && $r['template']['components'][0]['parameters'][0]['text'] === 'Maria');
        $this->assertSame('sent', $c->fresh()->status);
        $m = WhatsappMessage::sole();
        $this->assertSame(['marketing', false, $yes->id], [$m->action, $m->counts_quota, $m->user_id]);
    }

    public function test_nothing_leaves_while_off_at_night_or_with_the_number_in_bad_standing(): void
    {
        $this->meta();
        $this->person('5511911110001');
        $c = $this->campaign();

        Setting::put('whatsapp.marketing.enabled', '0');
        $this->assertSame(0, $this->run_());
        Setting::put('whatsapp.marketing.enabled', '1');
        Carbon::setTestNow(Carbon::parse('2027-01-12 21:00', 'America/Sao_Paulo')->utc());
        $this->assertSame(0, $this->run_());
        Carbon::setTestNow(Carbon::parse('2027-01-13 09:00', 'America/Sao_Paulo')->utc());
        Setting::put('whatsapp.snapshot', json_encode(['numbers' => [['id' => '222', 'quality_rating' => 'RED']]]));
        $red = app(WhatsAppMarketing::class)->obstacle();
        Setting::put('whatsapp.snapshot', null);

        Http::assertNothingSent();
        $this->assertSame('scheduled', $c->fresh()->status);
        $this->assertSame(1, $this->run_());
        $this->assertStringContainsString('qualidade', (string) $red);
    }

    public function test_the_daily_limit_the_interval_and_one_message_per_phone(): void
    {
        $this->meta();
        Setting::put('whatsapp.marketing.daily_limit', '2');
        foreach (['5511911110001', '5511911110002', '5511911110003', '5511911110001'] as $phone) {
            $this->person($phone);
        }
        $first = $this->campaign();
        $this->assertSame(2, $this->run_());
        $this->assertSame(0, $this->run_());
        $this->assertSame(3, $first->sends()->count(), 'o mesmo celular em dois cadastros entra uma vez');

        Carbon::setTestNow(now()->addDay());
        $this->assertSame(1, $this->run_());
        Setting::put('whatsapp.marketing.daily_limit', '100');
        $second = $this->campaign(['name' => 'Outra']);
        $this->run_();
        $this->assertSame(3, $second->sends()->where('status', 'skipped')->count());
        Http::assertSentCount(3);
    }

    public function test_an_automation_never_fires_for_the_past_and_drops_who_came_back(): void
    {
        $this->meta();
        $old = $this->person('5511911110001', ['created_at' => now()->subDays(40)]);
        $new = $this->person('5511911110002', ['created_at' => now()]);
        $back = $this->person('5511911110003', ['created_at' => now()]);
        $c = $this->campaign(['kind' => 'automation', 'status' => 'draft', 'scheduled_at' => null, 'trigger' => 'first_send', 'delay_days' => 3]);
        app(WhatsAppMarketing::class)->start($c);
        $this->assertSame(0, $this->run_());

        Carbon::setTestNow(now()->addDays(3)->addHour());
        $this->envelope($back);
        $this->assertSame(1, $this->run_());
        $this->assertSame([$new->id], $c->sends()->pluck('user_id')->all());
        $this->assertSame(0, $this->run_(), 'uma vez por pessoa');
        $this->assertSame('active', $c->fresh()->status);
        $this->assertNotContains($old->id, $c->sends()->pluck('user_id')->all());
    }

    public function test_a_quality_problem_stops_the_campaign_and_an_opt_out_removes_the_person(): void
    {
        $a = $this->person('5511911110001');
        $b = $this->person('5511911110002');
        $this->meta(['error' => ['code' => 131050, 'message' => 'User has stopped marketing']], 400);
        $c = $this->campaign();
        Setting::put('whatsapp.marketing.daily_limit', '1');
        $this->run_();
        $this->assertNull($a->fresh()->whatsapp_marketing_at);
        $this->assertSame('sending', $c->fresh()->status);

        $m = WhatsappMessage::sole();
        $m->update(['wamid' => 'wamid.X', 'status' => 'accepted']);
        $this->webhook('messages', ['statuses' => [['id' => 'wamid.X', 'status' => 'failed', 'timestamp' => (string) now()->timestamp, 'errors' => [['code' => 131048, 'title' => 'Spam rate limit hit']]]]]);
        $this->assertSame('paused', $c->fresh()->status);
        $this->assertStringContainsString('131048', (string) $c->fresh()->status_detail);
        $this->assertSame(1, $c->sends()->where('status', 'pending')->where('user_id', $b->id)->count());
    }

    public function test_the_person_leaves_and_returns_by_whatsapp_and_resume_never_opts_in_who_did_not_accept(): void
    {
        $u = $this->person('5511911110001');
        $never = $this->person('5511911110002', ['whatsapp_marketing_at' => null, 'whatsapp_marketing_source' => null]);
        $pref = fn (string $phone, string $value) => $this->webhook('user_preferences', ['user_preferences' => [['wa_id' => $phone, 'category' => 'marketing_messages', 'value' => $value, 'timestamp' => now()->timestamp]]]);

        $pref('551111110001', 'stop'); // sem o nono dígito, como a Meta às vezes manda
        $pref('5511911110001', 'stop');
        $this->assertNull($u->fresh()->whatsapp_marketing_at);
        $this->assertNotNull($u->fresh()->whatsapp_marketing_off_at);
        $pref('5511911110001', 'resume');
        $pref('5511911110002', 'resume');
        $this->assertNotNull($u->fresh()->whatsapp_marketing_at);
        $this->assertNull($never->fresh()->whatsapp_marketing_at);
    }

    public function test_the_profile_choice_is_the_persons_own_and_logged(): void
    {
        $u = $this->person('5511911110001', ['whatsapp_marketing_at' => null]);
        $this->actingAs($u)->put(route('settings.whatsapp-marketing.update'), ['enabled' => true])->assertSessionHas('success');
        $this->assertSame('profile', $u->fresh()->whatsapp_marketing_source);
        $this->assertTrue(ActivityLog::where('action', 'whatsapp_marketing_changed')->exists());
        $this->actingAs($u)->put(route('settings.whatsapp-marketing.update'), ['enabled' => false]);
        $this->assertNull($u->fresh()->whatsapp_marketing_at);

        Setting::put('whatsapp.marketing.enabled', '0');
        $this->actingAs($u)->put(route('settings.whatsapp-marketing.update'), ['enabled' => true])->assertStatus(422);
        $this->actingAs($u)->get(route('settings.profile'))->assertInertia(fn ($p) => $p->where('marketing', null));
    }

    public function test_the_team_builds_schedules_and_sends_one(): void
    {
        $this->meta();
        $u = $this->person('5511911110001');
        $no = $this->person('5511911110002', ['whatsapp_marketing_at' => null]);
        $this->actingAs($this->sa);
        $base = ['kind' => 'campaign', 'name' => 'Janeiro', 'template_id' => $this->template->id, 'segment' => 'all'];

        $this->getJson(route('superadmin.whatsapp.marketing.audience', ['segment' => 'never_sent']))->assertOk()->assertJson(['total' => 1]);
        $this->getJson(route('superadmin.whatsapp.marketing.people', ['q' => 'Maria']))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $u->id)->assertJsonMissing(['phone' => '5511911110001']);
        $this->post(route('superadmin.whatsapp.marketing.store'), $base + ['when' => 'schedule', 'date' => '2027-01-20', 'hour' => 9])->assertSessionHas('success');
        $c = WhatsappCampaign::sole();
        $this->assertSame('2027-01-20T12:00:00+00:00', $c->scheduled_at->toIso8601String());
        $this->put(route('superadmin.whatsapp.marketing.update', $c), ['name' => 'Outro nome'] + $base + ['when' => 'draft'])->assertSessionHas('success');
        $this->assertSame(['Outro nome', 'draft'], [$c->fresh()->name, $c->fresh()->status]);
        $this->post(route('superadmin.whatsapp.marketing.move', [$c, 'pausar']))->assertStatus(422);

        $this->post(route('superadmin.whatsapp.marketing.single'), ['user_id' => $no->id, 'template_id' => $this->template->id])->assertSessionHasErrors('user_id');
        $this->post(route('superadmin.whatsapp.marketing.single'), ['user_id' => $u->id, 'template_id' => $this->template->id])->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $this->assertSame('sent', WhatsappCampaign::where('kind', 'single')->sole()->status);

        $this->get(route('superadmin.whatsapp.index', ['tab' => 'marketing']))->assertOk()->assertInertia(fn ($p) => $p
            ->where('marketing.kpis.accepted', 1)->where('marketing.campaigns.data.0.results.sent', 1)->has('marketing.templates', 1));
        $this->delete(route('superadmin.whatsapp.marketing.destroy', $c))->assertSessionHas('success');
        $this->assertModelMissing($c);
    }

    public function test_a_transient_error_waits_and_a_deleted_person_leaves_nothing(): void
    {
        $this->meta(['error' => ['code' => 130429, 'message' => 'Rate limit hit']], 400);
        $u = $this->person('5511911110001');
        $c = $this->campaign();
        $this->run_();
        $send = $c->sends()->sole();
        $this->assertSame(['pending', 1, null], [$send->status, $send->attempts, $send->whatsapp_message_id]);
        $this->assertSame(0, WhatsappMessage::count());
        $u->delete();
        $this->assertSame(0, WhatsappCampaignSend::count());
    }

    public function test_the_queue_waits_when_the_campaign_is_paused_meanwhile(): void
    {
        $this->meta();
        $this->person('5511911110001');
        $c = $this->campaign(['status' => 'paused']);
        $send = $c->sends()->create(['user_id' => User::where('phone', '5511911110001')->sole()->id, 'status' => 'queued']);
        SendMarketingMessage::dispatchSync($send->id);
        Http::assertNothingSent();
        $this->assertSame('pending', $send->fresh()->status);
    }
}
