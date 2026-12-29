<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\EnvelopeSet;
use App\Models\Field;
use App\Models\IdentityDocument;
use App\Models\Recipient;
use App\Models\RecipientAttachment;
use App\Models\UserSignature;
use App\Services\AuditLogger;
use App\Services\EnvelopeSets;
use App\Services\Identity\IdDocumentService;
use App\Services\Pdf\PdfService;
use App\Services\Proofs\ProofPackage;
use App\Services\SignerAttachments;
use App\Services\SigningService;
use App\Services\SigningTestLinks;
use App\Services\SignupService;
use App\Services\Sms\SmsCodes;
use App\Services\Sms\SmsService;
use App\Services\Storage\DocumentStorage;
use App\Services\WhatsApp\SignerNews;
use App\Services\WhatsApp\WhatsAppCodes;
use App\Support\Downloads;
use App\Support\Phone;
use App\Support\Presenter;
use App\Support\ShortLink;
use App\Support\SignerInvite;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

/** Experiência de assinatura pública (link seguro enviado por e-mail, sem login). */
class SigningController extends Controller
{
    /** A pessoa já aceitou as novidades nesta sessão. */
    protected const NEWS_DONE = 'news.accepted';

    /** Maior lado aceito na foto do documento pessoal, em pixels (a página envia até 1600 px de largura). */
    public const IDENTITY_MAX_SIDE = 4000;

    /** Cabeçalho com a versão que a página mostra (resources/js/composables/useSigningVersion.ts). */
    public const VERSION_HEADER = 'X-Signing-Version';

    public function __construct(protected SigningService $signing, protected EnvelopeSets $sets) {}

    /** A pessoa do link; no conjunto, o destinatário que tem os dados dela agora. */
    protected function person(string $token): Recipient
    {
        $r = $this->signing->resolve($token);

        return $r->set_key ? $this->sets->toSign($r, $set = $r->inSet())->first() ?? $this->sets->shown($r, $set) : $r;
    }

    /** Destinatário de uma ação da página, que só vale para a versão que está na tela dele. */
    protected function acting(string $token): Recipient
    {
        return $this->actingAll($token)[0];
    }

    /**
     * O mesmo, com os documentos que ela assina juntos: os da versão conferida.
     *
     * @return array{0: Recipient, 1: Collection<int, Recipient>}
     */
    protected function actingAll(string $token): array
    {
        $r = $this->signing->resolve($token);
        $seen = request()->header(self::VERSION_HEADER);
        if (! $r->set_key) {
            $this->signing->assertShown($r, $seen);

            return [$r, $this->sets->toSign($r)];
        }
        $set = $r->inSet();
        $signing = $this->sets->toSign($r, $set);
        $this->signing->assertAllShown($signing, $seen);

        return [$signing->first() ?? $this->sets->shown($r, $set), $signing];
    }

    /** O destinatário do documento pedido no endereço (?documento=ID do envelope), entre os do mesmo conjunto; sem ele, o do link. */
    protected function ofDocument(string $token): Recipient
    {
        $r = $this->signing->resolve($token);
        $wanted = request()->query('documento');

        return $wanted === null ? $r : (is_string($wanted) ? $r->inEnvelope($wanted) : null) ?? abort(404);
    }

    public function show(string $token, WhatsAppCodes $codes, SmsCodes $smsCodes): Response
    {
        $linked = $this->signing->resolve($token);
        // Todos os da mesma pessoa no conjunto, também os que já terminaram (um só: enviado sozinho).
        $set = $linked->inSet();
        $signing = $this->sets->toSign($linked, $set);
        $r = $signing->first() ?? $this->sets->shown($linked, $set);
        $e = $this->signing->envelopeFor($r);
        $together = $signing->count() > 1;
        $state = $this->signing->state($r);
        $needsCode = $this->signing->needsAccessCode($r);
        // Código pelo celular (WhatsApp ou SMS) depois do código de acesso (quando o remetente pediu os dois).
        $needsWhatsApp = ! $needsCode && $this->signing->needsWhatsApp($r);
        $needsSms = ! $needsCode && ! $needsWhatsApp && $this->signing->needsSms($r);
        $locked = $needsCode || $needsWhatsApp || $needsSms;

        if ($state === 'sign' && ! $locked) {
            $this->signing->openAll($signing);
        }
        $shown = $together ? $signing : new Collection([$r]);

        $user = auth()->user();
        $default = $user && $user->email === $r->email ? $user->defaultSignature() : null;

        return Inertia::render('Signing/Show', [
            'token' => $token,
            'state' => $state,
            'needsCode' => $needsCode,
            'needsWhatsApp' => $needsWhatsApp,
            'whatsapp' => $needsWhatsApp ? [
                'via' => ($sent = (bool) $codes->pending('signing', $r)) ? $codes->sentVia('signing', $r) : 'whatsapp',
                'masked' => Phone::mask($r->phone),
                'sent' => $sent,
                'resend_in' => $codes->cooldown('signing', $r),
                'ttl' => WhatsAppCodes::TTL_MINUTES,
            ] : null,
            'needsSms' => $needsSms,
            'canUnlock' => ($needsWhatsApp || $needsSms) && $this->canUnlock($r),
            'sms' => $needsSms ? [
                'masked' => Phone::mask($r->phone),
                'sent' => (bool) $smsCodes->pending('signing', $r),
                'resend_in' => $smsCodes->cooldown('signing', $r),
                'ttl' => SmsCodes::TTL_MINUTES,
            ] : null,
            'needsConsent' => $shown->contains(fn (Recipient $x) => ! $x->consent_at),
            // O que a tela mostra, devolvido em cada ação: se o remetente corrigir depois, a página abre de novo (assertShown).
            'version' => $state === 'sign' && ! $locked ? $this->signing->versionOf($shown) : null,
            // Um PDF assinado para cada documento: os documentos do mesmo envio, com a situação de cada um (nulo: enviado sozinho).
            'set' => $set->count() > 1 && ! $locked ? $this->setProps($token, $set, $signing) : null,
            // Link de teste (SigningTestLinks): o ícone Começar de novo.
            'testLink' => (bool) $e->test_link,
            // Termo de uso de assinatura: links dos Termos e da Política de privacidade (LGPD, art. 9º).
            'legal' => ['terms_url' => app(SignupService::class)->termsUrl(), 'privacy_url' => app(SignupService::class)->privacyUrl()],
            // Forma de autenticação escolhida pelo remetente (null: assinatura pelos campos, envelopes antigos).
            'auth' => $state === 'sign' && ! $locked ? $this->signing->authState($r, $token) : null,
            // CPF ou CNPJ pedido antes de assinar (opção do remetente; null quando não pediu).
            'taxId' => $state === 'sign' && ! $locked ? $this->signing->taxIdState($r) : null,
            // Papel na assinatura ("assinar como") e o verbo do botão (Assinar, Aprovar, Homologar, Acusar recebimento).
            'signAs' => $r->signs() ? ['label' => $r->signAsLabel(), 'kind' => $r->signKind(), 'action' => $r->actionLabel(), 'witness' => $r->isWitness()] : null,
            // Rubrica de todas as páginas, confirmada junto com a assinatura (null quando o remetente não pediu).
            'initials' => $state === 'sign' && ! $locked ? $this->initialsOf($shown) : null,
            // Documentos pedidos pelo remetente, com os arquivos já enviados (nomes e tamanhos, nunca o conteúdo).
            'attachments' => $state === 'sign' && ! $locked ? app(SignerAttachments::class)->state($r) : [],
            'envelope' => [
                'id' => $e->id,
                'subject' => $together ? EnvelopeSet::label((string) ($e->set?->subject ?: $e->subject), $signing->count()) : $e->subject,
                'message' => $e->message,
                'sender' => ['name' => $e->sender?->name, 'email' => $e->sender?->email],
                'status' => $e->status,
                'void_reason' => $e->status === 'voided' ? $e->void_reason : null,
                'has_final' => (bool) $e->final_document_path,
                'has_signers' => $e->hasSigners(),
                // Documento assinado exibido na própria página depois da conclusão.
                'final_url' => $state === 'completed' && $e->final_document_path && ! $locked ? route('signing.final', $token) : null,
                'proofs' => $e->final_document_path ? ['package' => $e->hasIssuedProofs(), 'timestamp_issued' => (bool) $e->proof('timestamp')?->isIssued()] : null,
                'expires_at' => Presenter::date($e->deadline()),
            ],
            'recipient' => [
                'id' => $r->id,
                'name' => $r->name,
                'email' => $r->email,
                'type' => $r->type,
                'shared' => $e->sharesContact($r),
                'initials' => mb_strtoupper(collect(preg_split('/\s+/', trim((string) $r->name)))->filter()->map(fn ($p) => mb_substr($p, 0, 1))->take(3)->implode('')),
                'has_signature' => (bool) $r->signature_path,
                'signature_type' => $r->signature_type,
                // Imagens da assinatura só depois de liberar o documento (código de acesso/celular).
                'signature_image' => $state === 'sign' && ! $locked ? $this->dataUri($r->signature_path) : null,
                'initials_image' => $state === 'sign' && ! $locked ? $this->dataUri($r->initials_path) : null,
            ],
            'documents' => ! $this->signing->showsDocument($r) ? [] : $shown->flatMap(fn (Recipient $x) => $x->envelope->documents->map(fn (Document $d) => Presenter::document($d, route('signing.document', [$token, $d->id])) + ['envelope_id' => $d->envelope_id]))->values(),
            'fields' => $locked || $state !== 'sign' ? [] : $this->fieldsOf($shown),
            'savedSignature' => $default ? ['full_name' => $default->full_name, 'initials' => $default->initials, 'type' => $default->type, 'font' => $default->font] : null,
            // Depois de assinar, um convite discreto para conhecer o ODSign (só com o cadastro público ligado e para quem
            // não tem conta aberta), com a origem na UTM.
            'signupUrl' => in_array($state, ['signed', 'finalizing', 'completed'], true) && ! $user ? SignerInvite::url($r->email) : null,
            // Novidades do ODSign pelo WhatsApp, com o celular que a própria pessoa digita e confirma; some depois do aceite nesta sessão.
            'news' => $this->offersNews($r, $state) && ! session()->has(self::NEWS_DONE) ? ['resend_in' => app(SignerNews::class)->cooldown($r), 'ttl' => WhatsAppCodes::TTL_MINUTES] : null,
            // "Tecnologia ODSign" do rodapé: o site, com a campanha da página de assinatura (nunca oferta a quem assina).
            'siteUrl' => filled(config('site.domain')) ? 'https://'.config('site.domain').'/?utm_source=assinatura&utm_medium=pagina-de-assinatura&utm_campaign=tecnologia' : null,
        ]);
    }

    /** @param  Collection<int, Recipient>  $shown */
    protected function fieldsOf(Collection $shown): array
    {
        // No conjunto, o desenho é um só: os campos de assinatura dos outros documentos o recebem ao assinar (SigningService::shareProofs).
        $first = $shown->first();
        $drawn = fn (Recipient $x, Field $f) => $x->id !== $first->id && in_array($f->type, Field::DRAWN, true) ? ['value' => $first->signature_path ? 'signed' : null] : [];

        $shown->load('fields'); // lidos agora: adopt() acabou de mudar os desenhados

        return $shown->flatMap(fn (Recipient $x) => $x->fields->map(fn (Field $f) => array_merge(Presenter::field($f, true), $drawn($x, $f))))->values()->all();
    }

    /** A rubrica com as páginas de todos os documentos da tela. @param  Collection<int, Recipient>  $shown */
    protected function initialsOf(Collection $shown): ?array
    {
        $state = $this->signing->initialsState($shown->first());

        return $state ? ['pages' => (int) $shown->sum(fn (Recipient $x) => (int) $x->envelope->documents->sum('pages'))] + $state : null;
    }

    /**
     * @param  Collection<int, Recipient>  $set
     * @param  Collection<int, Recipient>  $signing
     * @return array{subject: string, signing: int, items: list<array<string, mixed>>}
     */
    protected function setProps(string $token, Collection $set, Collection $signing): array
    {
        return [
            'subject' => (string) ($set->first()->envelope->set?->subject ?: $set->first()->envelope->subject),
            'signing' => $signing->count(),
            'items' => $set->map(function (Recipient $x) use ($token) {
                $state = $x->needsAction() || $x->envelope->status === 'completed' ? $this->signing->state($x) : 'waiting';
                $open = ! $this->signing->locked($x);

                return [
                    'envelope_id' => $x->envelope_id,
                    'name' => $x->envelope->subject,
                    'state' => $state,
                    'download_url' => $open && $state === 'completed' && $x->envelope->final_document_path ? route('signing.download', [$token, 'signed', 'documento' => $x->envelope_id]) : null,
                    'original_url' => $open && in_array($state, ['sign', 'signed', 'finalizing'], true) ? route('signing.download', [$token, 'original', 'documento' => $x->envelope_id]) : null,
                ];
            })->values()->all(),
        ];
    }

    protected function offersNews(Recipient $r, string $state): bool
    {
        return in_array($state, ['signed', 'finalizing', 'completed'], true) && ! auth()->check() && app(SignerNews::class)->offers($r);
    }

    /** Novidades pelo WhatsApp, 1/2: o código para o celular que a pessoa digitou (nunca o do envelope). */
    public function newsSend(Request $request, string $token, SignerNews $news)
    {
        $r = $this->person($token);
        abort_unless($this->offersNews($r, $this->signing->state($r)), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'phone' => ['required', 'string', 'max:30', Phone::rule()]], [], ['name' => 'nome', 'phone' => 'celular']);
        $phone = (string) Phone::normalize($data['phone']);
        try {
            $news->send($r, $phone);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['phone' => $e->getMessage()]);
        }

        return response()->json(['masked' => Phone::mask($phone), 'resend_in' => $news->cooldown($r)]);
    }

    /** 2/2: com o código certo, o aceite vale. */
    public function newsConfirm(Request $request, string $token, SignerNews $news)
    {
        $r = $this->person($token);
        abort_unless($this->offersNews($r, $this->signing->state($r)), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'code' => ['required', 'string', 'max:12']], [], ['name' => 'nome', 'code' => 'código']);
        try {
            $news->confirm($r, $data['code'], trim($data['name']));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }
        session()->put(self::NEWS_DONE, true);

        return response()->json(['ok' => true]);
    }

    protected function dataUri(?string $path): ?string
    {
        try {
            return $path ? 'data:image/png;base64,'.base64_encode(app(DocumentStorage::class)->get($path)) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function accessCode(Request $request, string $token)
    {
        $r = $this->person($token);
        $request->validate(['code' => ['required', 'string', 'max:50']], [], ['code' => 'código']);
        // Sem código configurado (removido numa correção) não há o que validar: volta para a tela.
        if (! $r->access_code) {
            return redirect()->route('signing.show', $token);
        }
        // Bloqueio por destinatário (não só por IP): impede descobrir o código por tentativa e erro.
        if ($wait = $this->signing->accessCodeLockedFor($r)) {
            return back()->withErrors(['code' => 'Muitas tentativas incorretas. Tente de novo em '.max(1, (int) ceil($wait / 60)).' min.']);
        }
        if (! $this->signing->checkAccessCode($r, (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'Código de acesso incorreto.']);
        }
        $this->signing->unlockAccessCode($r);

        return redirect()->route('signing.show', $token);
    }

    /** O código pelo celular abre algo para a pessoa: a vez dela ou um documento concluído, também o de outro do mesmo conjunto. */
    protected function canUnlock(Recipient $r): bool
    {
        return in_array($this->signing->state($r), ['sign', 'completed'], true) || $r->inSet()->contains(fn (Recipient $x) => $x->envelope->status === 'completed');
    }

    /** Envia (ou reenvia) o código de 6 dígitos para o WhatsApp informado pelo remetente. */
    public function whatsappSend(string $token, WhatsAppCodes $codes, AuditLogger $audit)
    {
        $r = $this->person($token);
        abort_unless($r->whatsapp_auth && $r->phone, 404);
        if ($this->signing->needsAccessCode($r)) {
            return back()->withErrors(['whatsapp' => 'Informe primeiro o código de acesso.']);
        }
        // Assinar ou, depois de concluído, baixar o documento (os downloads também exigem o código).
        if (! $this->canUnlock($r)) {
            return back();
        }
        try {
            $e = $r->envelope;
            $codes->send('signing', $r, $r->phone, ['account_id' => $e->account_id, 'recipient_id' => $r->id, 'envelope_id' => $r->envelope_id], [
                'remetente' => $e->sender?->name, 'empresa' => $e->account?->name, 'documento' => $e->subject,
            ]);
        } catch (RuntimeException $e) {
            return back()->withErrors(['whatsapp' => $e->getMessage()]);
        }
        $via = $codes->sentVia('signing', $r);
        $this->signing->unlocks($r, 'whatsapp_auth')->each(fn (Recipient $x) => $audit->log($x->envelope, "{$via}_code_sent", 'Código de verificação enviado por '.Recipient::CHANNELS[$via]." a {$x->name} [".Phone::mask($x->phone).']', $x));

        return back();
    }

    public function whatsappVerify(Request $request, string $token, WhatsAppCodes $codes, AuditLogger $audit)
    {
        $r = $this->person($token);
        abort_unless($r->whatsapp_auth && $r->phone, 404);
        $request->validate(['code' => ['required', 'string', 'max:12']], [], ['code' => 'código']);
        $via = $codes->sentVia('signing', $r);
        // Sem código esperando, não há o que errar: a trilha não ganha uma linha por pedido.
        $asked = (bool) $codes->pending('signing', $r);
        try {
            $codes->verify('signing', $r, (string) $request->input('code'));
        } catch (RuntimeException $e) {
            $asked && $audit->log($r->envelope, "{$via}_code_failed", 'Código do '.Recipient::CHANNELS[$via]." incorreto ou expirado informado por {$r->name}", $r);

            return back()->withErrors(['code' => $e->getMessage()]);
        }
        session(["signing.whatsapp.{$r->sessionKey()}" => $r->phone]);
        foreach ($this->signing->unlocks($r, 'whatsapp_auth') as $x) {
            $x->rememberCodeVia('open', $via === 'whatsapp' ? null : $via);
            $audit->log($x->envelope, "{$via}_verified", "Identidade de {$x->name} confirmada por código enviado ".($via === 'sms' ? 'por SMS' : 'ao WhatsApp').' ['.Phone::mask($x->phone).']', $x);
        }

        return redirect()->route('signing.show', $token);
    }

    /** Envia (ou reenvia) o código de 6 dígitos por SMS para o celular informado pelo remetente. */
    public function smsSend(string $token, SmsCodes $codes, AuditLogger $audit)
    {
        $r = $this->person($token);
        abort_unless($r->sms_auth && $r->phone, 404);
        if ($this->signing->needsAccessCode($r)) {
            return back()->withErrors(['sms' => 'Informe primeiro o código de acesso.']);
        }
        if (! $this->canUnlock($r)) {
            return back();
        }
        try {
            $e = $r->envelope;
            $codes->send('signing', $r, $r->phone, ['account_id' => $e->account_id, 'recipient_id' => $r->id, 'envelope_id' => $r->envelope_id], [
                'nome' => SmsService::firstName($r->name), 'remetente' => $e->sender?->name, 'empresa' => $e->account?->name, 'documento' => $e->subject,
            ]);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sms' => $e->getMessage()]);
        }
        $this->signing->unlocks($r, 'sms_auth')->each(fn (Recipient $x) => $audit->log($x->envelope, 'sms_code_sent', "Código de verificação enviado por SMS a {$x->name} [".Phone::mask($x->phone).']', $x));

        return back();
    }

    public function smsVerify(Request $request, string $token, SmsCodes $codes, AuditLogger $audit)
    {
        $r = $this->person($token);
        abort_unless($r->sms_auth && $r->phone, 404);
        $request->validate(['code' => ['required', 'string', 'max:8192']], [], ['code' => 'código']);
        $asked = (bool) $codes->pending('signing', $r);
        try {
            $codes->verify('signing', $r, (string) $request->input('code'));
        } catch (RuntimeException $e) {
            $asked && $audit->log($r->envelope, 'sms_code_failed', "Código do SMS incorreto ou expirado informado por {$r->name}", $r);

            return back()->withErrors(['code' => $e->getMessage()]);
        }
        session(["signing.sms.{$r->sessionKey()}" => $r->phone]);
        $this->signing->unlocks($r, 'sms_auth')->each(fn (Recipient $x) => $audit->log($x->envelope, 'sms_verified', "Identidade de {$x->name} confirmada por código enviado por SMS [".Phone::mask($x->phone).']', $x));

        return redirect()->route('signing.show', $token);
    }

    public function consent(Request $request, string $token)
    {
        [$r, $signing] = $this->actingAll($token);
        $this->signing->assertCanAct($r);
        $this->signing->consentAll($signing, $request->boolean('accepted'));

        return back();
    }

    public function document(string $token, Document $document, DocumentStorage $storage, PdfService $pdf)
    {
        $r = $this->signing->resolve($token)->inEnvelope($document->envelope_id) ?? abort(404);
        abort_unless($this->signing->showsDocument($r), 403);

        return response($pdf->delivered($storage->get($document->pdf_path)), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
    }

    public function field(Request $request, string $token, Field $field)
    {
        [$signer, $signing] = $this->actingAll($token);
        // No conjunto, o campo é do documento dele; o de outra pessoa saveField recusa.
        $r = $signing->firstWhere('id', $field->recipient_id) ?? $signer;
        $request->validate(['value' => ['nullable', 'string', 'max:4000']]);
        $field = $this->signing->saveField($r, $field, $request->input('value'));

        return response()->json(['id' => $field->id, 'value' => $field->value]);
    }

    public function adopt(Request $request, string $token)
    {
        [$r, $signing] = $this->actingAll($token);
        $data = $request->validate([
            'type' => ['required', 'in:style,draw,upload'],
            'full_name' => ['required', 'string', 'max:150'],
            'initials' => ['required', 'string', 'max:10'],
            'signature' => ['required', 'string'],
            'initials_image' => ['nullable', 'string'],
            'font' => ['nullable', 'string', 'max:50'],
            'remember' => ['boolean'],
        ]);
        $this->signing->assertCanAct($r);
        $this->signing->consentAll($signing);
        $this->signing->adopt($r, $data['type'], $data['signature'], $data['initials_image'] ?? null, $data['full_name'], $data['initials']);

        // Usuário logado que é o próprio destinatário pode guardar a assinatura para reutilizar. Guardar nunca impede de assinar.
        $user = auth()->user();
        if ($user && $user->email === $r->email && ($data['remember'] ?? true)) {
            rescue(function () use ($r, $user, $data) {
                $storage = app(DocumentStorage::class);
                $r->refresh();
                UserSignature::replace($user, $data, $storage->get($r->signature_path), $r->initials_path ? $storage->get($r->initials_path) : null);
            });
        }

        return response()->json(['ok' => true, 'fields' => $this->fieldsOf($signing)]);
    }

    public function finish(Request $request, string $token)
    {
        $linked = $this->signing->resolve($token);
        $request->validate(['code' => ['nullable', 'string', 'max:8192'], 'initials' => ['nullable', 'boolean']]);
        $signed = fn (?Recipient $r) => in_array($r?->status, ['signed', 'completed'], true);
        $set = $linked->inSet();
        $signing = $this->sets->toSign($linked, $set);
        // A resposta da primeira vez se perdeu e a pessoa tocou de novo: já está assinado, e a página mostra isso.
        if ($signing->isNotEmpty() || ! $set->contains($signed)) {
            $signing = $signing->isEmpty() ? new Collection([$linked]) : $signing; // encerrado: a recusa diz por quê
            $first = $signing->first();
            try {
                // "initials": a pessoa confirmou, na janela da assinatura, a rubrica das páginas pedida pelo remetente.
                $left = $this->signing->finishAll($signing, $request->input('code'), $request->boolean('initials'), $request->header(self::VERSION_HEADER));
                if ($left > 0) {
                    return redirect()->route('signing.show', $token)->with('error', $left === 1 ? 'Um dos documentos não foi assinado. Os outros já valem: confira abaixo e assine o que falta.' : "{$left} documentos não foram assinados. Os outros já valem: confira abaixo e assine os que faltam.");
                }
            } catch (Throwable $e) {
                // A assinatura foi gravada e só o que vem depois dela falhou (um aviso, por exemplo): para quem assina, ela valeu.
                throw_unless($signed($first->fresh()), $e);
                report($e);
            }
        }

        return redirect()->route('signing.show', $token);
    }

    /** Token de assinatura (forma de autenticação "Token por e-mail", "Token por SMS" ou "Token pelo WhatsApp"): envia ou reenvia. */
    public function tokenSend(string $token)
    {
        $r = $this->acting($token);
        abort_unless((bool) $r->tokenDestination(), 404);
        try {
            $this->signing->sendToken($r);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $codes = $this->signing->tokenCodes($r);

        return response()->json(['sent' => true, 'via' => $codes->sentVia('signing', $r), 'masked' => $r->tokenDestinationMasked(), 'resend_in' => $codes->cooldown('signing', $r), 'ttl' => SmsCodes::TTL_MINUTES]);
    }

    /** CPF ou CNPJ digitado antes de assinar (com a pontuação ou sem): confere os dígitos e guarda. */
    public function taxId(Request $request, string $token)
    {
        $r = $this->acting($token);
        abort_unless($r->requiresTaxId(), 404);
        $data = $request->validate(['tax_id' => ['required', 'string', 'max:30']], ['tax_id.required' => 'Digite seu CPF ou CNPJ.'], ['tax_id' => 'CPF ou CNPJ']);
        $this->signing->saveTaxId($r, $data['tax_id']);

        return response()->json($this->signing->taxIdState($r->fresh()));
    }

    /**
     * Arquivo de um documento pedido pelo remetente (PDF, JPG ou PNG, até 10 MB), enviado antes de assinar. Volta a lista
     * dos pedidos com os arquivos.
     */
    public function attachmentStore(Request $request, string $token, SignerAttachments $attachments)
    {
        $r = $this->acting($token);
        $data = $request->validate([
            'request_id' => ['required', 'string', 'max:20'],
            'file' => ['required', 'file', 'max:'.RecipientAttachment::MAX_KB, 'mimetypes:'.implode(',', array_keys(RecipientAttachment::MIMES))],
        ], [
            'file.max' => 'O arquivo passa de 10 MB. Envie um arquivo menor (fotos do celular costumam ter 2 a 5 MB).',
            'file.mimetypes' => 'Envie o documento em PDF, JPG ou PNG.',
            'file.uploaded' => 'Não foi possível receber o arquivo. Tente de novo; o limite é de 10 MB.',
        ], ['file' => 'arquivo']);
        $this->signing->assertCanAct($r);
        // O termo avisa que os documentos ficam com o remetente: sem o aceite, nada é guardado.
        if (! $r->consent_at) {
            throw ValidationException::withMessages(['consent' => 'Aceite o termo de uso de assinatura eletrônica antes de enviar documentos.']);
        }
        $attachments->store($r, $data['request_id'], $request->file('file'));

        return response()->json(['attachments' => $attachments->state($r)]);
    }

    public function attachmentDestroy(string $token, int $attachment, SignerAttachments $attachments)
    {
        $r = $this->acting($token);
        $this->signing->assertCanAct($r);
        $attachments->delete($r, $r->attachments()->findOrFail($attachment));

        return response()->json(['attachments' => $attachments->state($r)]);
    }

    /**
     * Foto da frente ou do verso do documento pessoal, ou a selfie com o documento, tirada pela câmera do navegador (a
     * página não oferece galeria nem o aplicativo de câmera). A resposta diz se a foto foi aceita e, se não, o que
     * corrigir.
     */
    public function identityCapture(Request $request, string $token, IdDocumentService $docs)
    {
        $r = $this->acting($token);
        abort_unless((bool) array_intersect($r->authMethods(), Recipient::PHOTO_METHODS), 404);
        // Documento e selfie podem vir juntos (várias formas): o lado enviado diz qual é, e só vale o que foi pedido.
        $selfie = $r->hasAuth('selfie') && (! $r->hasAuth('document') || $request->input('side') === 'selfie');
        $data = $request->validate([
            // Documento pessoal: frente ou verso; selfie com documento: a foto única.
            'side' => ['required', Rule::in($selfie ? ['selfie'] : IdentityDocument::DOCUMENT_SIDES)],
            // A página envia o recorte da moldura com até 1600 px de largura. As medidas são lidas só do cabeçalho, antes
            // de o GD abrir a imagem: um arquivo pequeno com resolução enorme esgotaria a memória (erro 500).
            'image' => ['required', 'file', 'mimetypes:image/jpeg,image/png', 'max:8192', Rule::dimensions()->maxWidth(self::IDENTITY_MAX_SIDE)->maxHeight(self::IDENTITY_MAX_SIDE)],
            'meta' => ['nullable', 'string', 'max:6000'],
        ], ['image.dimensions' => $selfie ? 'A foto enviada tem resolução maior que a aceita. Tire a selfie de novo pela câmera desta página.' : 'A foto enviada tem resolução maior que a aceita. Fotografe de novo pela câmera desta página.'], ['image' => 'foto']);
        $this->signing->assertCanAct($r);
        // As fotos só são guardadas depois do aceite do termo, que avisa que elas vão para a trilha de assinaturas.
        if (! $r->consent_at) {
            throw ValidationException::withMessages(['consent' => $selfie ? 'Aceite o termo de uso de assinatura eletrônica antes de tirar a selfie.' : 'Aceite o termo de uso de assinatura eletrônica antes de fotografar o documento.']);
        }
        $meta = json_decode((string) ($data['meta'] ?? ''), true);
        $meta = is_array($meta) ? $meta : [];

        return response()->json($selfie
            ? $docs->captureSelfie($r, $request->file('image'), $meta)
            : $docs->capture($r, $data['side'], $request->file('image'), $meta));
    }

    /** QR Code do link pessoal (continuar a captura do documento ou da selfie no celular). */
    public function qrCode(string $token)
    {
        $r = $this->person($token);
        abort_unless((bool) array_intersect($r->authMethods(), Recipient::PHOTO_METHODS) && $this->signing->state($r) === 'sign' && ! $this->signing->locked($r), 404);
        $svg = (new \TCPDF2DBarcode(ShortLink::signing($token), 'QRCODE,M'))->getBarcodeSVGcode(5, 5, '#0E132F');

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function decline(Request $request, string $token)
    {
        [$r, $signing] = $this->actingAll($token);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            // No conjunto, os documentos recusados, pelo ID do envelope: os outros continuam para assinar.
            'documents' => ['nullable', 'array', 'max:'.EnvelopeSet::MAX],
            'documents.*' => ['string', 'uuid'],
        ], ['reason.required' => 'Informe o motivo da recusa.']);
        if ($signing->count() > 1) {
            $this->signing->declineSome($signing, $data['documents'] ?? [], $data['reason']);
        } elseif ($r->status !== 'declined') {
            $this->signing->decline($r, $data['reason']);
        }

        return redirect()->route('signing.show', $token);
    }

    /** Começar de novo (só nos links de teste). */
    public function restart(string $token, SigningTestLinks $links)
    {
        $links->restart($this->signing->resolve($token));

        return redirect()->route('signing.show', $token);
    }

    /** Documento assinado para exibir na página (pdf.js), sem registrar download. */
    public function finalDocument(string $token, DocumentStorage $storage)
    {
        $r = $this->ofDocument($token);
        $e = $r->envelope;
        abort_unless($e->status === 'completed' && $e->final_document_path, 404);
        abort_if($this->signing->locked($r), 403);

        return response($storage->get($e->final_document_path), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline', 'Cache-Control' => 'private, no-store']);
    }

    public function download(string $token, string $kind, DocumentStorage $storage)
    {
        $r = $this->ofDocument($token);
        $e = $r->envelope;
        // O original, para ler antes de assinar (na vez da pessoa, o que a página já mostra: 23/12/2026) ou guardar depois da sua
        // parte, antes de todos assinarem (o assinado sai na conclusão).
        $ownOriginal = $kind === 'original' && ($this->signing->state($r) === 'sign'
            || (in_array($r->status, ['signed', 'completed'], true) && ! in_array($e->status, ['voided', 'declined'], true)));
        abort_unless($ownOriginal || ($e->status === 'completed' && $e->final_document_path && in_array($kind, ['signed', 'original', 'package', 'combined', 'final', 'certificate', 'timestamp'], true)), 404);
        // Mesma barreira do documento e da tela: com código de acesso ou pelo celular, o link sozinho não basta. A página pede o
        // código de novo a quem ficou com ela aberta até a sessão vencer.
        if ($this->signing->locked($r)) {
            return redirect()->route('signing.show', $token);
        }
        $package = app(ProofPackage::class);
        $file = match ($kind) {
            'package' => $package->zip($e),
            'combined' => $package->combined($e),
            'signed' => $package->signed($e),
            'original' => $package->original($e),
            default => $package->file($e, $kind),
        };
        abort_unless($file, 404);
        // Até 10 registros por dia, por pessoa e arquivo: o link repetido em laço encheria a trilha de todos.
        RateLimiter::attempt("download-log:{$r->id}:{$kind}", 10, fn () => app(AuditLogger::class)->log($e, 'downloaded', "{$r->name} transferiu o documento ({$kind})", $r), 86400);

        return response($file['content'], 200, ['Content-Type' => $file['type'], 'Content-Disposition' => Downloads::disposition($file['name'])]);
    }
}
