<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Document;
use App\Models\Envelope;
use App\Models\EnvelopeSet;
use App\Models\Field;
use App\Models\Recipient;
use App\Models\SmsMessage;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Notifications\AccountAlerts;
use App\Services\Notifications\QueuedNotices;
use App\Services\Notifications\SetNotices;
use App\Services\Storage\DocumentStorage;
use App\Support\Presenter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Um PDF assinado para cada documento (docs/modulos/conjunto-de-envelopes.md): o rascunho com vários documentos sai como um envelope por
 * documento, e cada um tem o próprio PDF, a própria trilha e a própria verificação. O que os une (EnvelopeSet) é o envio: um convite, uma
 * assinatura e um aviso de conclusão por pessoa. A mesma pessoa em cada envelope tem o mesmo `set_key`.
 */
class EnvelopeSets
{
    public const FEATURE = 'envelope_sets';

    public function __construct(
        protected EnvelopeService $envelopes,
        protected DocumentStorage $storage,
        protected AuditLogger $audit,
        protected FeatureManager $features,
    ) {}

    // ---------------------------------------------------------------- envio

    /** A opção existe para esta pessoa ou conta. A chave que o banco ainda não tem não vale. */
    public function available(User|Account|null $subject): bool
    {
        if (! $subject) {
            return false;
        }
        $why = $this->features->explain(self::FEATURE, $subject);

        return $why['enabled'] && $why['level'] !== 'unknown';
    }

    /**
     * O que impede o envio, além do que vale para qualquer envelope.
     *
     * @return list<string>
     */
    public function errors(Envelope $envelope): array
    {
        $documents = $envelope->documents;
        $errors = [];
        if (! $this->available($envelope->sender ?? $envelope->account)) {
            $errors[] = 'A opção Um PDF assinado para cada documento não está disponível nesta conta.';
        }
        if ($documents->count() > EnvelopeSet::MAX) {
            $errors[] = 'Com um PDF assinado para cada documento, o envio leva até '.EnvelopeSet::MAX.' documentos.';
        }
        if ($envelope->signing_order_enabled && $envelope->recipients->filter(fn (Recipient $r) => $r->needsAction())->pluck('routing_order')->unique()->count() > 1) {
            $errors[] = 'Um PDF assinado para cada documento não funciona com a ordem de assinatura. Desligue uma das duas opções.';
        }
        if ($envelope->sign_mode === 'whatsapp' || $envelope->recipients->contains(fn (Recipient $r) => $r->hasAuth('whatsapp_sign'))) {
            $errors[] = 'Um PDF assinado para cada documento não funciona com a assinatura pelo WhatsApp. Escolha outra forma de autenticação.';
        }
        // Quem assina pelo campo no documento, e não por uma forma de autenticação (API), precisa dele em todos.
        foreach ($envelope->recipients->whereIn('type', Recipient::SIGNER_TYPES)->reject(fn (Recipient $r) => (bool) $r->authMethods()) as $r) {
            $signed = $r->fields->where('type', 'signature')->pluck('document_id');
            foreach ($documents->whereNotIn('id', $signed) as $d) {
                $errors[] = "Falta o campo de assinatura de {$r->name} no documento {$d->name}.";
            }
        }

        return $errors;
    }

    /** @throws ValidationException nada foi enviado */
    public function send(Envelope $source): void
    {
        $source->load(['documents', 'recipients.fields', 'sender', 'account']);
        if ($errors = [...$this->errors($source), ...$this->envelopes->sendErrors($source)]) {
            throw ValidationException::withMessages(['envelope' => array_values(array_unique($errors))]);
        }
        // Ou saem todos, ou nenhum: a conta que não tem saldo para todos sabe antes de qualquer coisa mudar.
        $this->assertRoom($source, $source->documents->count());

        $written = [];
        try {
            [$set, $sent] = DB::transaction(function () use ($source, &$written) {
                $documents = $source->documents->pluck('id')->all();
                if ($source->lockStatus() !== 'created') {
                    throw ValidationException::withMessages(['envelope' => 'Este envelope já foi enviado.']);
                }
                if ($source->documents()->pluck('id')->all() !== $documents) {
                    throw ValidationException::withMessages(['envelope' => 'Os documentos mudaram durante o envio. Confira a lista e envie de novo.']);
                }
                $set = new EnvelopeSet(['subject' => $source->subject, 'total' => count($documents)]);
                $set->forceFill(['account_id' => $source->account_id])->save();
                foreach ($source->recipients as $r) {
                    $r->forceFill(['set_key' => (string) Str::uuid()])->save();
                }
                $all = [$source];
                foreach ($source->documents->slice(1)->values() as $i => $document) {
                    $all[] = $this->split($source, $document, $set, $i + 2, $written);
                }
                $source->forceFill(['subject' => self::subjectOf($source->documents->first()), 'set_id' => $set->id, 'set_position' => 1, 'split_documents' => false])->save();
                $sent = [];
                foreach ($all as $e) {
                    $e = $e->fresh(['documents', 'recipients', 'sender', 'account'])->setRelation('set', $set);
                    $this->envelopes->markSent($e, app(Proofs\ProofPackage::class)->keepOriginal($e));
                    $sent[] = $e;
                }

                return [$set, $sent];
            });
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                $this->storage->delete($path);
            }

            throw $e;
        }
        $source->refresh()->unsetRelations();

        $others = count($sent) - 1;
        app(SetNotices::class)->together(function () use ($sent, $others, $set) {
            foreach ($sent as $e) {
                $this->envelopes->announceSent($e, how: ', junto com '.($others === 1 ? 'outro documento' : "outros {$others} documentos")." do envio “{$set->subject}”, cada um com o próprio documento assinado");
            }
        });
        app(AccountAlerts::class)->usage($sent[0]->account);
    }

    /** Um envelope novo só com este documento: os ajustes, as pessoas e os campos dele, com o arquivo na própria pasta. */
    protected function split(Envelope $source, Document $document, EnvelopeSet $set, int $position, array &$written): Envelope
    {
        $envelope = $source->replicate(['ai_extraction', 'split_documents', 'original_sha256']);
        $envelope->forceFill(['account_id' => $source->account_id, 'subject' => self::subjectOf($document), 'set_id' => $set->id, 'set_position' => $position])->setRelations([])->save();
        $this->audit->log($envelope, 'created', 'O envelope foi criado por '.($source->sender?->name ?? 'quem enviou'));

        $people = [];
        foreach ($source->recipients as $r) {
            $copy = $r->replicate(['phone_draft']);
            $copy->forceFill(['envelope_id' => $envelope->id])->setRelations([])->save();
            $people[$r->id] = $copy->id;
        }

        $old = [$document->pdf_path, $document->original_path];
        $base = "envelopes/{$envelope->account_id}/{$envelope->id}/".Str::random(12);
        $extension = pathinfo($document->original_path, PATHINFO_EXTENSION);
        $written[] = $this->storage->put("{$base}.pdf", $this->storage->get($document->pdf_path));
        $written[] = $this->storage->put("{$base}-original.{$extension}", $this->storage->get($document->original_path));
        $document->forceFill(['envelope_id' => $envelope->id, 'order' => 1, 'pdf_path' => "{$base}.pdf", 'original_path' => "{$base}-original.{$extension}"])->save();
        foreach ($people as $from => $to) {
            Field::where('document_id', $document->id)->where('recipient_id', $from)->update(['envelope_id' => $envelope->id, 'recipient_id' => $to]);
        }
        Field::where('document_id', $document->id)->whereNull('recipient_id')->update(['envelope_id' => $envelope->id]);
        DB::afterCommit(fn () => rescue(function () use ($old) {
            foreach ($old as $path) {
                $this->storage->delete($path);
            }
        }));

        return $envelope;
    }

    /** Cada envelope leva o nome do próprio documento, sem a extensão. */
    protected static function subjectOf(Document $document): string
    {
        return Str::limit($document->baseName(), 100, '') ?: 'Documento';
    }

    /** @throws ValidationException o mês não comporta todos os envelopes do conjunto */
    protected function assertRoom(Envelope $source, int $needed): void
    {
        $this->envelopes->assertMonthlyLimit($source); // plano parado ou mês sem saldo nenhum: a frase é a de sempre
        $left = $this->envelopes->remainingThisMonth($source->account);
        if ($left !== null && $left < $needed) {
            throw ValidationException::withMessages(['envelope' => "Este envio usa {$needed} envelopes, um para cada documento, e a conta ".($left === 1 ? 'só tem mais 1' : "só tem mais {$left}").' neste mês. Nenhum foi enviado.']);
        }
    }

    // ---------------------------------------------------------------- quem assina

    /**
     * Os documentos do conjunto que ainda esperam esta pessoa (fora de um conjunto, só o dela).
     *
     * @return Collection<int, Recipient>
     */
    public function waiting(Recipient $r): Collection
    {
        return $r->set_key
            ? $r->inSet()->filter(fn (Recipient $x) => $x->id === $r->id || ($x->needsAction() && in_array($x->status, ['sent', 'delivered'], true) && app(SigningService::class)->state($x) === 'sign'))->values()
            : new Collection([$r]);
    }

    /**
     * Os documentos que a pessoa lê e assina juntos, na ordem do envio. O primeiro responde pelos dados dela (código, CPF, fotos, desenho).
     * O que uma correção deixou diferente dos outros (outra forma de autenticação, por exemplo) fica para depois, sozinho. Vazio: nada
     * espera por ela.
     *
     * @param  Collection<int, Recipient>|null  $set  `$r->inSet()`, quando quem chama já o tem
     * @return Collection<int, Recipient>
     */
    public function toSign(Recipient $r, ?Collection $set = null): Collection
    {
        $signing = app(SigningService::class);
        if (! $r->set_key) {
            return new Collection($signing->state($r) === 'sign' ? [$r] : []);
        }
        $pending = ($set ?? $r->inSet())->filter(fn (Recipient $x) => $x->needsAction() && $signing->state($x) === 'sign')->values();
        $like = $pending->firstWhere('id', $r->id) ?? $pending->first();

        return $pending->filter(fn (Recipient $x) => self::asked($x) === self::asked($like))->values();
    }

    /** Sem nada a assinar, o documento do conjunto que a página do link mostra: o que ainda vai concluir, os assinados e, por fim, os encerrados. @param  Collection<int, Recipient>|null  $set  como em toSign */
    public function shown(Recipient $r, ?Collection $set = null): Recipient
    {
        $signing = app(SigningService::class);
        $order = ['finalizing', 'signed', 'completed', 'correcting', 'waiting', 'sign', 'expired', 'declined', 'voided'];

        return $r->set_key ? ($set ?? $r->inSet())->sortBy(fn (Recipient $x) => [array_search($signing->state($x), $order, true), $x->id === $r->id ? 0 : 1])->first() ?? $r : $r;
    }

    /** O que se pede à pessoa neste envelope. */
    protected static function asked(Recipient $r): string
    {
        return serialize([$r->name, mb_strtolower((string) $r->email), $r->phone, $r->channel(), $r->type, $r->authMethods(), $r->requiresTaxId(), $r->signAs(), $r->sign_as_label,
            $r->initialsAllPages(), $r->access_code, (bool) $r->whatsapp_auth, (bool) $r->sms_auth, SignerAttachments::requests($r)]);
    }

    /**
     * Os envelopes do mesmo envio que esta pessoa pode abrir, na ordem dos documentos (vazio: enviado sozinho).
     *
     * @return list<array{id: string, subject: string, position: int, status: string, status_label: string}>
     */
    public function siblings(Envelope $envelope, User $user): array
    {
        return ! $envelope->set_id ? [] : Envelope::envelopes()->visibleFor($user)->where('set_id', $envelope->set_id)->orderBy('set_position')->orderBy('id')->get()
            ->map(fn (Envelope $e) => ['id' => $e->id, 'subject' => (string) $e->subject, 'position' => (int) $e->set_position, 'status' => $e->status, 'status_label' => $e->statusLabel()])->all();
    }

    /** `set` na API: o conjunto e os envelopes dele. */
    public function present(Envelope $envelope, User $user): ?array
    {
        $set = Presenter::set($envelope);

        return $set ? $set + ['envelopes' => $this->siblings($envelope, $user)] : null;
    }

    // ---------------------------------------------------------------- fim

    /** Anula este e os outros do mesmo envio que ainda estão em curso, com um aviso só por pessoa. Devolve quantos foram anulados. */
    public function void(Envelope $envelope, string $reason): int
    {
        return app(SetNotices::class)->together(function () use ($envelope, $reason) {
            $this->envelopes->void($envelope, $reason);
            $count = 1;
            foreach (Envelope::where('set_id', $envelope->set_id)->whereKeyNot($envelope->id)->whereIn('status', Envelope::IN_PROGRESS)->orderBy('set_position')->get() as $e) {
                try {
                    $this->envelopes->void($e, $reason);
                    $count++;
                } catch (ValidationException) {
                    // Terminou agora mesmo (a última assinatura, por exemplo): fica como está.
                }
            }

            return $count;
        });
    }

    /** Este envelope terminou (concluído, recusado, anulado ou expirado): se era o último em curso, sai o aviso de conclusão do conjunto. */
    public function settled(Envelope $envelope): void
    {
        if ($envelope->set_id) {
            app(CompletionService::class)->announceSet($envelope->set_id);
        }
    }

    /** Antes de excluir um envelope do conjunto: quem ainda tem outros documentos para assinar ou baixar continua entrando pelo mesmo link. */
    public function handOverLinks(Envelope $envelope): void
    {
        if ($envelope->set_id) {
            $envelope->recipients()->whereNotNull('set_key')->get()->each(fn (Recipient $r) => $this->handOver($r));
        }
    }

    /**
     * A pessoa sai deste envelope do conjunto (excluído, ou ela trocada ou retirada numa correção). O convite é um só e pode ser o dele:
     * os links que ela recebeu passam a abrir os outros, e o convite que ainda espera na fila do celular sai por um deles. Falso: não há
     * outro.
     */
    public function handOver(Recipient $r): bool
    {
        if (! $r->set_key) {
            return false;
        }
        $heir = Recipient::heirOf($r->set_key, $r->id);
        if (! $heir) {
            DB::table('envelope_set_links')->where('set_key', $r->set_key)->delete();

            return false;
        }
        DB::table('envelope_set_links')->insertOrIgnore(array_map(
            fn (string $hash) => ['token_hash' => $hash, 'set_id' => $heir->envelope->set_id, 'set_key' => $r->set_key],
            array_values(array_filter([$r->token_hash, $r->share_token_hash, $r->previous_token_hash])),
        ));
        foreach ([WhatsappMessage::class, SmsMessage::class] as $messages) {
            $messages::where('recipient_id', $r->id)->where('status', 'queued')->whereIn('action', QueuedNotices::ASKS)
                ->update(['recipient_id' => $heir->id, 'envelope_id' => $heir->envelope_id]);
        }

        return true;
    }

    /** Depois de excluir: o conjunto sai com o último envelope dele. */
    public function forgetEmpty(?string $setId): void
    {
        if ($setId && ! Envelope::withoutGlobalScopes()->where('set_id', $setId)->exists()) {
            EnvelopeSet::withoutGlobalScopes()->whereKey($setId)->delete();
        }
    }
}
