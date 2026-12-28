<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use App\Services\Ai\AiReadingFailed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Uma leitura do documento pela IA (Preencher com IA): conta no limite do mês da conta e guarda o uso e o custo estimado.
 * Nunca guarda nada do documento nem da resposta (as sugestões ficam em envelopes.ai_extraction até o envio e, nos apps, só até
 * o aparelho recebê-las: UploadedReadings).
 */
class AiReading extends Model
{
    use HasNumericKey;

    protected $guarded = ['id'];

    protected $casts = ['cost_usd' => 'float'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /**
     * A IA respondeu: o uso, o custo estimado e quantas pessoas ela sugeriu (nunca quem são).
     *
     * @param  array{result: array<string, mixed>, model: string, input_tokens: int, output_tokens: int, pages: int, pages_sent: int}  $out
     */
    public function finish(array $out, string $asked, float $started): void
    {
        $this->update([
            'status' => 'done', 'model' => $out['model'], 'pages' => $out['pages'], 'pages_sent' => $out['pages_sent'],
            'input_tokens' => $out['input_tokens'], 'output_tokens' => $out['output_tokens'],
            'cost_usd' => self::cost($out, $asked),
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'suggested' => count($out['result']['recipients']),
        ]);
    }

    /** A leitura falhou. O que a IA leu antes disso foi cobrado: fica no custo e conta no limite do mês (AiReadings::usedThisMonth). */
    public function giveUp(\Throwable $e, string $asked, float $started): void
    {
        $usage = $e instanceof AiReadingFailed ? $e->usage : null;
        $this->update([
            'status' => 'failed', 'error' => Str::limit(AiReadingFailed::reason($e), 500), 'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ...($usage ? $usage + ['cost_usd' => self::cost($usage, $asked)] : []),
        ]);
    }

    /** @param array{model: string, input_tokens: int, output_tokens: int} $usage */
    protected static function cost(array $usage, string $asked): float
    {
        [$in, $out] = config("ai.prices.{$usage['model']}") ?? config("ai.prices.{$asked}") ?? [0, 0];

        return round(($usage['input_tokens'] * $in + $usage['output_tokens'] * $out) / 1_000_000, 6);
    }
}
