<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conjunto: os envelopes de um envio com a opção "Um PDF assinado para cada documento" (App\Services\EnvelopeSets). Cada um tem o próprio
 * documento assinado, a própria trilha e a própria verificação; o conjunto só junta os convites, a página de assinatura e os avisos.
 */
class EnvelopeSet extends Model
{
    use BelongsToAccount, HasUuids;

    /** Documentos por conjunto. */
    public const MAX = 20;

    protected $guarded = ['id', 'account_id'];

    protected $casts = ['total' => 'integer'];

    public function envelopes(): HasMany
    {
        return $this->hasMany(Envelope::class, 'set_id')->orderBy('set_position')->orderBy('id');
    }

    /** O nome nas mensagens: "Termos de setembro (10 documentos)". */
    public static function label(string $subject, int $documents): string
    {
        return "{$subject} ({$documents} documentos)";
    }
}
