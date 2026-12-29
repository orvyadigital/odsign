<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foto do documento pessoal de um signatário (frente ou verso), tirada pela câmera do navegador ou do WhatsApp e conferida
 * no servidor (luz, um documento na foto e nitidez; as medidas ficam em analysis.quality), ou a selfie com o documento
 * (side = 'selfie', forma de autenticação "Selfie com documento"), com o rosto detectado e o documento ao lado. Nada diz
 * qual é o documento nem lê o que há nele (28/12/2026: antes, quem assinava escolhia o tipo). O arquivo fica cifrado
 * (IdDocumentService::read).
 */
class IdentityDocument extends Model
{
    use HasNumericKey;

    public const SIDES = ['front' => 'Frente', 'back' => 'Verso', 'selfie' => 'Selfie com documento'];

    /** Lados do documento pessoal (forma "Documento pessoal"); a selfie é a foto única da forma "Selfie com documento". */
    public const DOCUMENT_SIDES = ['front', 'back'];

    /** Valor de document_type, que não é mais escolhido: as fotos de antes de 28/12/2026 têm rg, cnh ou other. */
    public const TYPE = 'document';

    protected $guarded = ['id'];

    protected $casts = ['analysis' => 'array'];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Recipient::class);
    }

    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    public function sideLabel(): string
    {
        return self::SIDES[$this->side] ?? $this->side;
    }

    /** A câmera como prova: "frontal" só quando o navegador disse que era (na selfie, dá para trocar de câmera). */
    public function cameraLabel(): string
    {
        $capture = $this->analysis['capture'] ?? [];

        return match (true) {
            ($capture['source'] ?? null) === 'whatsapp' => 'câmera do WhatsApp',
            $this->side === 'selfie' && ($capture['facing'] ?? null) === 'user' => 'câmera frontal do navegador',
            default => 'câmera do navegador',
        };
    }
}
