<?php

namespace Tests\Feature;

use App\Mail\EnvelopeNotification;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Envelope;
use App\Models\EnvelopeSet;
use App\Models\Feature;
use App\Models\IdentityDocument;
use App\Models\Plan;
use App\Models\Recipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\WhatsappMessage;
use App\Services\Billing\UsageBilling;
use App\Services\CompletionService;
use App\Services\ContactBook;
use App\Services\EnvelopeService;
use App\Services\EnvelopeSets;
use App\Services\FeatureManager;
use App\Services\Identity\IdDocumentService;
use App\Services\Notifications\NotificationCenter;
use App\Services\Notifications\QueuedNotices;
use App\Services\SigningService;
use App\Services\Storage\DocumentStorage;
use App\Support\MobileApp;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MatchesOpenApi;
use Tests\Concerns\SendsEnvelopes;
use Tests\TestCase;

/**
 * Um PDF assinado para cada documento (docs/modulos/conjunto-de-envelopes.md): um envio, um convite e uma assinatura, com um envelope, uma
 * trilha e uma verificação para cada documento.
 */
class EnvelopeSetTest extends TestCase
{
    use MatchesOpenApi, SendsEnvelopes;

    protected const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Feature::where('key', EnvelopeSets::FEATURE)->update(['default_enabled' => true]);
    }

    /** Rascunho com um documento para cada nome, com a opção ligada ao enviar. @return array{0: Envelope, 1: \Illuminate\Testing\TestResponse} */
    protected function sendSet(array $recipients, array $names = ['RH.pdf', 'Vendas.pdf', 'TI.pdf'], ?User $sender = null, array $extra = []): array
    {
        $env = $this->draft($sender ?? User::factory()->create(), 0);
        foreach ($names as $name) {
            $this->postJson(route('documents.store', $env), ['files' => [$this->fixturePdf($name)]])->assertOk();
        }

        return [$env, $this->sendFromScreen($env, $recipients, array_replace(['subject' => 'Termos por setor', 'split_documents' => true], $extra))];
    }

    /** @return Collection<int, Envelope> */
    protected function envelopesOf(Envelope $env)
    {
        return Envelope::withoutGlobalScopes()->where('set_id', $env->fresh()->set_id)->orderBy('set_position')->with(['documents', 'recipients', 'fields'])->get();
    }

    public function test_each_document_leaves_as_its_own_envelope_with_one_invitation(): void
    {
        [$env, $res] = $this->sendSet([$this->person('Ana', 'ana@teste.test'), $this->person('Beto', 'beto@teste.test')]);
        $res->assertSessionHasNoErrors()->assertRedirect(route('envelopes.index', ['conjunto' => $env->fresh()->set_id, 'date' => 'all']));

        $all = $this->envelopesOf($env);
        $this->assertSame(['RH', 'Vendas', 'TI'], $all->pluck('subject')->all());
        $this->assertSame([$env->id], $all->take(1)->modelKeys());
        $storage = app(DocumentStorage::class);
        foreach ($all as $e) {
            $this->assertSame('sent', $e->status);
            $this->assertCount(1, $e->documents);
            $this->assertSame(['Ana', 'Beto'], $e->recipients->pluck('name')->all());
            $this->assertNotNull($e->original_sha256);
            $this->assertStringContainsString("/{$e->id}/", $e->documents[0]->pdf_path);
            $this->assertTrue($storage->exists($e->documents[0]->pdf_path));
            $sent = AuditEvent::where('envelope_id', $e->id)->where('action', 'sent')->whereNull('recipient_id')->sole();
            $this->assertStringContainsString('junto com outros 2 documentos do envio “Termos por setor”', $sent->description);
        }
        $this->assertCount(3, $all->pluck('recipients.0.id')->unique());
        $this->assertCount(1, $all->pluck('recipients.0.set_key')->unique());

        foreach (['ana@teste.test', 'beto@teste.test'] as $to) {
            $mails = $this->mailsTo($to);
            $this->assertCount(1, $mails);
            $this->assertStringContainsString('Termos por setor (3 documentos)', $mails[0]->mailSubject);
        }
        // Cada envelope conta no mês, e o convite fica registrado na trilha de cada um.
        $this->assertSame(3, app(UsageBilling::class)->standing($env->fresh()->account)['sent']);
        foreach ($all as $e) {
            $this->assertSame(2, AuditEvent::where('envelope_id', $e->id)->where('action', 'sent')->whereNotNull('recipient_id')->count());
        }
    }

    public function test_one_confirmation_signs_every_document_and_each_one_keeps_its_own_proof(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test', null, ['require_tax_id' => true, 'auth_method' => 'signature', 'auth_methods' => ['signature']])]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());

        auth()->logout();
        $props = $this->get(route('signing.show', $t))->assertOk()->viewData('page')['props'];
        $this->assertCount(3, $props['documents']);
        $this->assertSame(3, $props['set']['signing']);
        $page = ['X-Signing-Version' => $props['version']];
        foreach ($props['documents'] as $d) {
            $this->get($d['url'])->assertOk();
        }
        $this->post(route('signing.consent', $t), ['accepted' => true], $page)->assertSessionHasNoErrors();
        $this->postJson(route('signing.tax-id', $t), ['tax_id' => '529.982.247-25'], $page)->assertOk();
        $this->postJson(route('signing.adopt', $t), ['type' => 'draw', 'full_name' => 'Ana', 'initials' => 'A', 'signature' => self::PNG], $page)->assertOk();
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasNoErrors()->assertRedirect(route('signing.show', $t));

        $all = $this->envelopesOf($env);
        foreach ($all as $e) {
            $r = $e->recipients[0];
            $this->assertSame('completed', $e->status, $e->subject);
            $this->assertSame('52998224725', $r->tax_id);
            $this->assertNotNull($r->consent_at);
            $this->assertStringContainsString("/{$e->id}/", $r->signature_path);
            $actions = AuditEvent::where('envelope_id', $e->id)->pluck('action');
            foreach (['opened', 'consented', 'tax_id_informed', 'signed', 'signed_together', 'completed'] as $action) {
                $this->assertSame(1, $actions->filter(fn ($a) => $a === $action)->count(), "{$e->subject}: {$action}");
            }
            $this->assertNotNull($e->final_sha256);
        }
        $this->assertCount(3, $all->pluck('recipients.0.signature_hash')->unique());
        $this->assertCount(3, $all->pluck('final_document_path')->unique());

        // Um aviso de conclusão a quem assinou e um a quem enviou.
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
        $this->assertSame(['Ana visualizou: Termos por setor (3 documentos)', 'Concluído: Termos por setor (3 documentos)'], $this->mailsTo($env->sender->email)->pluck('mailSubject')->all());

        // O link do convite mostra os três concluídos, e cada um baixa o próprio arquivo.
        $props = $this->get(route('signing.show', $t))->assertOk()->viewData('page')['props'];
        $this->assertSame('completed', $props['state']);
        $files = collect($props['set']['items'])->map(fn ($i) => $this->get($i['download_url'])->assertOk()->baseResponse->getContent() ?: $this->get($i['download_url'])->streamedContent());
        $this->assertCount(3, $files->map(fn ($c) => hash('sha256', $c))->unique());

        // Tocar de novo em Assinar (a resposta se perdeu) não faz nada.
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasNoErrors();
    }

    public function test_the_same_photos_and_the_same_code_serve_every_document(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test', null, ['auth_method' => 'document', 'auth_methods' => ['document', 'email']])], ['A.pdf', 'B.pdf']);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $lead = $this->envelopesOf($env)[0]->recipients[0];
        foreach (['front', 'back'] as $side) {
            $path = "envelopes/{$env->account_id}/{$env->id}/identity/{$lead->id}-{$side}-teste.jpg.enc";
            app(DocumentStorage::class)->put($path, Crypt::encryptString("foto {$side}"));
            IdentityDocument::create(['envelope_id' => $env->id, 'recipient_id' => $lead->id, 'side' => $side, 'document_type' => 'document', 'path' => $path, 'sha256' => hash('sha256', $side), 'width' => 1600, 'height' => 1000, 'bytes' => 1000]);
        }
        $this->postJson(route('signing.token.send', $t), [], $page)->assertOk()->assertJsonPath('sent', true);
        $code = null;
        Mail::assertSent(EnvelopeNotification::class, function (EnvelopeNotification $m) use (&$code) {
            $code = $m->code;

            return $m->icon === 'codigo';
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);
        // Código errado: nada é assinado, e a segunda tentativa não duplica as fotos.
        $this->post(route('signing.finish', $t), ['code' => $code === '000000' ? '111111' : '000000'], $page)->assertSessionHasErrors();
        $this->assertSame(['sent', 'sent'], $this->envelopesOf($env)->map(fn ($e) => $e->status === 'delivered' ? 'sent' : $e->status)->all());
        $this->post(route('signing.finish', $t), ['code' => $code], $page)->assertSessionHasNoErrors();

        foreach ($this->envelopesOf($env) as $e) {
            $this->assertSame('completed', $e->status);
            $photos = $e->recipients[0]->identityDocuments()->get();
            $this->assertSame(['back', 'front'], $photos->pluck('side')->sort()->values()->all());
            foreach ($photos as $p) {
                $this->assertStringContainsString("/{$e->id}/", $p->path);
                $this->assertSame("foto {$p->side}", app(IdDocumentService::class)->read($p));
            }
            $this->assertSame(1, AuditEvent::where('envelope_id', $e->id)->where('action', 'signature_token_verified')->count());
        }
    }

    public function test_declining_one_document_leaves_the_others_to_sign(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test', null, ['require_tax_id' => true])]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $this->postJson(route('signing.tax-id', $t), ['tax_id' => '529.982.247-25'], $page)->assertOk();
        $all = $this->envelopesOf($env);

        $this->post(route('signing.decline', $t), ['reason' => 'Setor errado'], $page)->assertSessionHasErrors('documents');
        // O recusado é o que tem os dados dela: passam ao próximo, e ela não digita o CPF de novo.
        $this->post(route('signing.decline', $t), ['reason' => 'Setor errado', 'documents' => [$all[0]->id]], $page)->assertSessionHasNoErrors();
        $this->assertSame(['declined', 'delivered', 'delivered'], $this->envelopesOf($env)->pluck('status')->all());

        // A página aberta antes da recusa mostrava três documentos: lê de novo antes de assinar.
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasErrors('version');
        $page = $this->openPage($t);
        $this->assertSame('sign', $this->pageState($t));
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasNoErrors();
        $this->assertSame(['declined', 'completed', 'completed'], $this->envelopesOf($env)->pluck('status')->all());
        $this->assertSame('52998224725', $this->envelopesOf($env)[2]->recipients[0]->tax_id);

        // Quem enviou: um aviso da leitura, um da recusa e um da conclusão dos outros dois.
        $this->assertSame(['Ana visualizou: Termos por setor (3 documentos)', 'Ana recusou: RH', 'Concluído: Termos por setor (2 documentos)'], $this->mailsTo($env->sender->email)->pluck('mailSubject')->all());
    }

    public function test_a_failure_in_one_document_keeps_the_others(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $bad = $this->envelopesOf($env)[1]->id;
        $broken = true;
        Recipient::updating(function (Recipient $r) use ($bad, &$broken) {
            throw_if($broken && $r->envelope_id === $bad && $r->isDirty('signed_at'), new \RuntimeException('falha no segundo'));
        });

        $this->post(route('signing.finish', $t), [], $page)->assertRedirect(route('signing.show', $t))->assertSessionHas('error', fn ($m) => str_contains($m, 'Um dos documentos não foi assinado'));
        $this->assertSame(['completed', 'delivered', 'completed'], $this->envelopesOf($env)->pluck('status')->all());
        // Nada avisado ainda: o conjunto não terminou.
        $this->assertCount(1, $this->mailsTo('ana@teste.test'));

        $broken = false;
        $this->assertSame('sign', $this->pageState($t));
        $this->signAs($t);
        $this->assertSame(['completed', 'completed', 'completed'], $this->envelopesOf($env)->pluck('status')->all());
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
    }

    public function test_nothing_leaves_when_the_month_does_not_have_room_for_all(): void
    {
        $sender = User::factory()->create();
        $plan = Plan::factory()->create(['max_envelopes_month' => 2]);
        Account::withoutGlobalScopes()->whereKey($sender->account_id)->update(['plan_id' => $plan->id]);
        [$env, $res] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], sender: $sender->fresh());
        $res->assertSessionHasErrors(['envelope']);
        $this->assertStringContainsString('Este envio usa 3 envelopes', session('errors')->first('envelope'));
        $this->assertSame('created', $env->fresh()->status);
        $this->assertSame(3, $env->documents()->count());
        $this->assertSame(0, EnvelopeSet::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->mailsTo('ana@teste.test'));
    }

    public function test_what_does_not_combine_with_the_option_is_refused_before_anything_leaves(): void
    {
        $order = ['signing_order_enabled' => true];
        [$env, $res] = $this->sendSet([$this->person('Ana', 'ana@teste.test'), $this->person('Beto', 'beto@teste.test', null, ['routing_order' => 2])], extra: $order);
        $res->assertSessionHasErrors('envelope');
        $this->assertStringContainsString('ordem de assinatura', session('errors')->first('envelope'));
        $this->assertSame('created', $env->fresh()->status);

        // Com um documento só, o envio é o de sempre, com a opção ligada ou não.
        [$env, $res] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], ['RH.pdf']);
        $res->assertSessionHasNoErrors();
        $this->assertNull($env->fresh()->set_id);
        $this->assertSame('Termos por setor', $env->fresh()->subject);
    }

    public function test_without_the_feature_the_documents_leave_together_as_before(): void
    {
        Feature::where('key', EnvelopeSets::FEATURE)->update(['default_enabled' => false]);
        app(FeatureManager::class)->flush();
        [$env, $res] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $res->assertSessionHasNoErrors();
        $this->assertNull($env->fresh()->set_id);
        $this->assertSame(3, $env->documents()->count());
    }

    public function test_a_reminder_and_a_resend_are_one_message_for_the_set(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $this->travel(10)->minutes();
        app(EnvelopeService::class)->remind($env->fresh(), $env->recipients()->first());
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
        $this->travel(10)->minutes();
        $other = $this->envelopesOf($env)[2];
        app(EnvelopeService::class)->resend($other);
        $this->assertCount(3, $this->mailsTo('ana@teste.test'));
        // O link do primeiro convite segue valendo.
        $this->assertSame('sign', $this->pageState($this->tokenFrom($this->mailsTo('ana@teste.test')[0])));
    }

    public function test_the_scheduled_routine_reminds_and_expires_the_set_with_one_message(): void
    {
        $this->startInTheMorning();
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], extra: ['reminder_enabled' => true, 'reminder_delay_days' => 2, 'reminder_frequency_days' => 2, 'expire_enabled' => true, 'expire_after_days' => 5, 'expire_warn_days' => 0]);
        $this->travel(49)->hours();
        $this->artisan('envelopes:process-schedules');
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
        foreach ($this->envelopesOf($env) as $e) {
            $this->assertSame(1, AuditEvent::where('envelope_id', $e->id)->where('action', 'reminder_sent')->count());
        }
        $this->travel(6)->days();
        $this->artisan('envelopes:process-schedules');
        $this->assertSame(['expired', 'expired', 'expired'], $this->envelopesOf($env)->pluck('status')->all());
        $this->assertSame('expired', $this->pageState($this->tokenFrom($this->mailsTo('ana@teste.test')[0])));
    }

    public function test_completed_documents_wait_a_day_for_who_is_late(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], ['A.pdf', 'B.pdf']);
        $all = $this->envelopesOf($env);
        // Só o primeiro termina: o segundo entrou em correção.
        app(EnvelopeService::class)->correct($all[1]);
        $this->signAs($this->tokenFrom($this->mailsTo('ana@teste.test')[0]));
        $this->assertSame(['completed', 'correct'], $this->envelopesOf($env)->pluck('status')->all());
        $this->assertCount(1, $this->mailsTo('ana@teste.test'));
        $this->travel(CompletionService::SET_WAIT_HOURS + 1)->hours();
        $this->artisan('envelopes:process-schedules');
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
        $this->artisan('envelopes:process-schedules');
        $this->assertCount(2, $this->mailsTo('ana@teste.test'));
    }

    public function test_voiding_and_deleting_keep_the_link_of_the_others(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $all = $this->envelopesOf($env);
        $this->actingAs($env->sender)->post(route('envelopes.void', $all[0]), ['reason' => 'Enviado errado'])->assertSessionHasNoErrors();
        $this->assertSame('sign', $this->pageState($t));
        $this->actingAs($env->sender)->delete(route('envelopes.destroy', $all[0]));
        $this->assertNull(Envelope::withoutGlobalScopes()->find($all[0]->id));
        $this->assertSame('sign', $this->pageState($t));

        $this->actingAs($env->sender)->post(route('envelopes.void', $all[1]), ['reason' => 'Cancelado', 'whole_set' => true])->assertSessionHas('success', '2 envelopes foram anulados.');
        $this->assertSame(['voided', 'voided'], $this->envelopesOf($all[1])->pluck('status')->all());
        foreach ([$all[1], $all[2]] as $e) {
            $this->actingAs($env->sender)->delete(route('envelopes.destroy', $e));
        }
        $this->assertSame(0, EnvelopeSet::withoutGlobalScopes()->count());
    }

    public function test_a_person_changed_in_a_correction_no_longer_opens_the_other_documents(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], ['A.pdf', 'B.pdf']);
        $second = $this->envelopesOf($env)[1];
        $this->actingAs($env->sender)->post(route('envelopes.correct', $second))->assertSessionHasNoErrors();
        $this->sendFromScreen($second, $this->screenPayload($second, [$second->recipients[0]->id => ['name' => 'Caio', 'email' => 'caio@teste.test']]), ['subject' => 'B'])->assertSessionHasNoErrors();
        $caio = $this->tokenFrom($this->mailsTo('caio@teste.test')->sole());
        auth()->logout();
        $props = $this->get(route('signing.show', $caio))->assertOk()->viewData('page')['props'];
        $this->assertNull($props['set']);
        $this->assertCount(1, $props['documents']);
        $first = $this->envelopesOf($env)[0];
        $this->get(route('signing.document', [$caio, $first->documents[0]->id]))->assertNotFound();
        $this->get(route('signing.download', [$caio, 'original', 'documento' => $first->id]))->assertNotFound();
        // E Ana assina só o dela.
        $this->signAs($this->tokenFrom($this->mailsTo('ana@teste.test')[0]));
        $this->assertSame(['completed', 'sent'], $this->envelopesOf($env)->map(fn ($e) => $e->status === 'delivered' ? 'sent' : $e->status)->all());
    }

    /** Quem enviou corrige um dos envelopes: $changes por destinatário, como em screenPayload, ou a lista inteira. */
    protected function fix(Envelope $e, array $people): void
    {
        $this->actingAs($e->sender)->post(route('envelopes.correct', $e))->assertSessionHasNoErrors();
        $this->sendFromScreen($e, $people, ['subject' => $e->subject])->assertSessionHasNoErrors();
        auth()->logout();
    }

    /** @return list<string> os documentos que o link mostra para assinar */
    protected function opens(string $token): array
    {
        $props = $this->get(route('signing.show', $token))->assertOk()->viewData('page')['props'];

        return $props['state'] === 'sign' ? array_column($props['documents'], 'name') : [];
    }

    public function test_changing_or_removing_the_person_in_the_first_envelope_keeps_the_invitation_of_the_others(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test'), $this->person('Beto', 'beto@teste.test')]);
        [$ana, $beto] = [$this->tokenFrom($this->mailsTo('ana@teste.test')->sole()), $this->tokenFrom($this->mailsTo('beto@teste.test')->sole())];
        $first = $this->envelopesOf($env)[0];
        // O convite é o link do primeiro envelope: Ana sai dele para Caio entrar, e Beto só tem o nome corrigido.
        $this->fix($first, $this->screenPayload($first, [
            $first->recipients[0]->id => ['name' => 'Caio', 'email' => 'caio@teste.test'],
            $first->recipients[1]->id => ['name' => 'Beto Lima'],
        ]));
        $this->assertSame(['Vendas.pdf', 'TI.pdf'], $this->opens($ana));
        $this->assertSame(['Vendas.pdf', 'TI.pdf'], $this->opens($beto));
        $this->assertSame(['RH.pdf'], $this->opens($this->tokenFrom($this->mailsTo('caio@teste.test')->sole())));
        $this->assertSame(['RH.pdf'], $this->opens($this->tokenFrom($this->mailsTo('beto@teste.test')->last())));

        // Retirada do segundo, que agora responde pelo link dela: ainda abre o terceiro.
        $second = $this->envelopesOf($env)[1];
        $this->fix($second, array_slice($this->screenPayload($second), 1));
        $this->assertSame(['TI.pdf'], $this->opens($ana));
        $this->signAs($ana);
        $this->assertSame('signed', $this->envelopesOf($env)[2]->recipients[0]->status);
        // Fora do conjunto, o documento do outro não abre pelo link dela.
        $this->get(route('signing.document', [$ana, $first->documents[0]->id]))->assertNotFound();
    }

    public function test_every_link_survives_deleting_the_envelopes_one_after_the_other(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $this->travel(10)->minutes();
        app(EnvelopeService::class)->remind($env->fresh(), $env->recipients()->first());
        $links = $this->mailsTo('ana@teste.test')->map(fn ($m) => $this->tokenFrom($m))->unique();
        $this->assertCount(2, $links);
        $all = $this->envelopesOf($env);
        foreach ([$all[0], $all[1]] as $e) {
            $this->actingAs($env->sender)->post(route('envelopes.void', $e), ['reason' => 'Enviado errado'])->assertSessionHasNoErrors();
            $this->actingAs($env->sender)->delete(route('envelopes.destroy', $e))->assertSessionHasNoErrors();
            $links->each(fn ($t) => $this->assertSame('sign', $this->pageState($t)));
        }
        $this->signAs($links[0]);
        $links->each(fn ($t) => $this->assertSame('completed', $this->pageState($t)));
        // Depois do prazo do documento concluído, o link herdado vence como o dele.
        $this->travel(200)->days();
        $links->each(fn ($t) => $this->assertSame('410', $this->pageState($t)));
        $this->actingAs($env->sender)->delete(route('envelopes.destroy', $all[2]));
        $links->each(fn ($t) => $this->assertSame('404', $this->pageState($t)));
        $this->assertSame(0, DB::table('envelope_set_links')->count());
    }

    public function test_the_invitation_waiting_in_the_queue_follows_the_documents_that_stayed(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $mail = $this->mailsTo('ana@teste.test')->sole();
        [$first, $second] = $this->envelopesOf($env)->all();
        $r = $first->recipients[0];
        $waiting = WhatsappMessage::create(['account_id' => $env->account_id, 'recipient_id' => $r->id, 'envelope_id' => $first->id, 'action' => 'signing_invite', 'to' => '+5511999990000', 'status' => 'queued']);
        $this->fix($first, $this->screenPayload($first, [$r->id => ['name' => 'Caio', 'email' => 'caio@teste.test']]));

        $this->assertSame([$second->id, $second->recipients[0]->id, 'queued'], array_values($waiting->fresh()->only(['envelope_id', 'recipient_id', 'status'])));
        $about = app(QueuedNotices::class)->current($mail->about);
        $this->assertSame([$second->id, $second->recipients[0]->id], [$about['envelope'], $about['recipient']]);
        $this->assertNull(app(QueuedNotices::class)->obsoleteMail($about, 'ana@teste.test'));
    }

    public function test_the_terms_are_accepted_for_every_document_before_signing(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        // O segundo voltou de uma correção que desfez o aceite.
        Recipient::whereKey($this->envelopesOf($env)[1]->recipients[0]->id)->update(['consent_at' => null]);
        $this->assertTrue($this->get(route('signing.show', $t))->viewData('page')['props']['needsConsent']);
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasErrors('consent');
        $this->assertNotContains('completed', $this->envelopesOf($env)->pluck('status')->all());
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasNoErrors();
        foreach ($this->envelopesOf($env) as $i => $e) {
            $this->assertSame('completed', $e->status);
            $this->assertSame($i === 1 ? 2 : 1, AuditEvent::where('envelope_id', $e->id)->where('action', 'consented')->count());
        }
    }

    public function test_the_opening_code_is_proved_in_every_document_it_opens(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test', null, ['access_code' => '4821ab'])]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        auth()->logout();
        $this->post(route('signing.code', $t), ['code' => '4821ab'])->assertSessionHasNoErrors();
        foreach ($this->envelopesOf($env) as $e) {
            $this->assertSame(1, AuditEvent::where('envelope_id', $e->id)->where('recipient_id', $e->recipients[0]->id)->where('action', 'access_code_verified')->count(), $e->subject);
        }
    }

    public function test_the_trail_says_what_was_confirmed_and_never_a_signature_that_did_not_happen(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test', null, ['auth_method' => 'selfie', 'auth_methods' => ['selfie']])]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $all = $this->envelopesOf($env);
        $lead = $all[0]->recipients[0];
        $path = "envelopes/{$env->account_id}/{$env->id}/identity/{$lead->id}-selfie-teste.jpg.enc";
        app(DocumentStorage::class)->put($path, Crypt::encryptString('selfie'));
        IdentityDocument::create(['envelope_id' => $env->id, 'recipient_id' => $lead->id, 'side' => 'selfie', 'document_type' => 'document', 'path' => $path, 'sha256' => hash('sha256', 'selfie'), 'width' => 1600, 'height' => 1000, 'bytes' => 1000]);
        // Recusa o que tinha a selfie: ela passa ao próximo, sem dizer que o primeiro foi assinado.
        $this->post(route('signing.decline', $t), ['reason' => 'Setor errado', 'documents' => [$all[0]->id]], $page)->assertSessionHasNoErrors();
        $text = fn (Envelope $e, string $action) => AuditEvent::where('envelope_id', $e->id)->where('action', $action)->sole()->description;
        $this->assertStringContainsString('com a mesma foto enviada para “RH”, do mesmo envio', $text($all[1], 'identity_document_captured'));
        $this->post(route('signing.finish', $t), [], $this->openPage($t))->assertSessionHasNoErrors();
        foreach ([$all[1], $all[2]] as $e) {
            $this->assertSame('Ana confirmou de uma só vez, na mesma página, 2 documentos do mesmo envio: “Vendas” e “TI”', $text($e, 'signed_together'));
        }
        $this->assertSame(0, AuditEvent::where('envelope_id', $all[0]->id)->whereIn('action', ['signed', 'signed_together'])->count());
    }

    public function test_a_failure_after_the_first_signature_does_not_stop_the_others(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $this->partialMock(ContactBook::class, fn ($m) => $m->shouldReceive('signed')->times(3)->andThrow(new \RuntimeException('agenda fora do ar')));
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(['signed', 'signed', 'signed'], $this->envelopesOf($env)->pluck('recipients.0.status')->all());
    }

    public function test_a_swallowed_failure_does_not_undo_the_transaction_around_it(): void
    {
        DB::transaction(function () {
            rescue(fn () => NotificationCenter::apart(fn () => DB::table('tabela_que_nao_existe')->get()), report: false);
            $this->assertSame(0, EnvelopeSet::withoutGlobalScopes()->count());
        });
    }

    public function test_an_open_page_never_signs_a_document_corrected_after_it_was_read(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')], ['A.pdf', 'B.pdf']);
        $t = $this->tokenFrom($this->mailsTo('ana@teste.test')->sole());
        $page = $this->openPage($t);
        $this->post(route('signing.consent', $t), ['accepted' => true], $page);
        $second = $this->envelopesOf($env)[1];
        $this->actingAs($env->sender)->post(route('envelopes.correct', $second));
        auth()->logout();
        $this->post(route('signing.finish', $t), [], $page)->assertSessionHasErrors(['version' => SigningService::OUTDATED_SET]);
        $this->assertNotContains('completed', $this->envelopesOf($env)->pluck('status')->all());
    }

    public function test_the_list_and_the_page_of_the_envelope_show_the_set_only_to_who_can_see_it(): void
    {
        [$env] = $this->sendSet([$this->person('Ana', 'ana@teste.test')]);
        $set = $env->fresh()->set_id;
        $this->actingAs($env->sender)->get(route('envelopes.index', ['conjunto' => $set, 'date' => 'all']))->assertInertia(fn ($p) => $p->has('envelopes.data', 3)->where('set', 'Termos por setor'));
        $this->actingAs($env->sender)->get(route('envelopes.show', $env))->assertInertia(fn ($p) => $p->has('setItems', 3)->where('envelope.set.total', 3));
        $this->actingAs(User::factory()->create())->get(route('envelopes.index', ['conjunto' => $set, 'date' => 'all']))->assertInertia(fn ($p) => $p->has('envelopes.data', 0)->where('set', null));
        $this->actingAs($env->sender)->get(route('envelopes.index', ['conjunto' => 'nada disso', 'date' => 'all']))->assertOk();
    }

    public function test_the_api_creates_one_envelope_per_file(): void
    {
        $user = User::factory()->create();
        [, $plain] = ApiToken::issue($user, 'integração');
        $body = ['subject' => 'Termos por setor', 'split_documents' => 1, 'send' => 1, 'files' => [$this->fixturePdf('RH.pdf'), $this->fixturePdf('TI.pdf')],
            'recipients' => [['name' => 'Ana', 'email' => 'ana@teste.test', 'auth_method' => 'link']]];
        $api = fn () => $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json']);
        $this->assertTrue($api()->getJson('/api/v1/account')->assertOk()->json('data.capabilities.split_documents'));
        $data = $api()->post('/api/v1/envelopes', $body)->assertCreated()->json('data');
        $this->assertSame([], $this->contractErrors($data, 'Envelope'));
        $this->assertSame(['Termos por setor', 1, 2], [$data['set']['subject'], $data['set']['position'], $data['set']['total']]);
        $this->assertSame(['RH', 'TI'], array_column($data['set']['envelopes'], 'subject'));
        $this->assertSame(['sent', 'sent'], array_column($data['set']['envelopes'], 'status'));
        $list = $api()->getJson('/api/v1/envelopes?set_id='.$data['set']['id'])->assertOk()->json();
        $this->assertSame(2, $list['meta']['total']);
        $this->assertSame([$data['set']['id']], array_values(array_unique(array_column($list['data'], 'set_id'))));
        $api()->getJson('/api/v1/envelopes?set_id=outro')->assertStatus(422);
        $this->assertCount(1, $this->mailsTo('ana@teste.test'));

        // Sem a função, o pedido é recusado: juntar os arquivos num PDF só não é o que ele pediu.
        Feature::where('key', EnvelopeSets::FEATURE)->update(['default_enabled' => false]);
        app(FeatureManager::class)->flush();
        $body['files'] = [$this->fixturePdf('RH.pdf'), $this->fixturePdf('TI.pdf')];
        $api()->post('/api/v1/envelopes', $body)->assertStatus(422)->assertJsonValidationErrors('envelope');
        $this->assertSame(2, Envelope::withoutGlobalScopes()->count());
    }

    public function test_the_apps_send_the_set_once(): void
    {
        $user = User::factory()->create();
        [$token, $plain] = ApiToken::issue($user, 'App do celular (iPhone)', 'device');
        UserDevice::create(['user_id' => $user->id, 'api_token_id' => $token->id, 'name' => 'iPhone']);
        $send = fn () => $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json', 'Idempotency-Key' => 'conjunto-0123456789'])
            ->post('/api/app/envelopes', ['subject' => 'Termos', 'split_documents' => 1, 'files' => [$this->fixturePdf('RH.pdf'), $this->fixturePdf('TI.pdf')], 'recipients' => [['name' => 'Ana', 'email' => 'ana@teste.test']]]);
        $this->assertTrue($this->withHeaders(['Authorization' => "Bearer {$plain}"])->getJson('/api/app/me')->assertOk()->json('data.capabilities.split_documents'));
        $first = $send()->assertCreated()->json('data');
        $this->assertCount(2, $first['set']['envelopes']);
        // A resposta se perdeu e o app mandou de novo: volta o mesmo envio.
        $this->assertSame($first['id'], $send()->assertSuccessful()->json('data.id'));
        $this->assertSame(2, Envelope::withoutGlobalScopes()->count());
        $this->assertSame($first['id'], MobileApp::envelopeIdFromUrl('/envelopes?conjunto='.$first['set']['id'].'&date=all'));
    }
}
