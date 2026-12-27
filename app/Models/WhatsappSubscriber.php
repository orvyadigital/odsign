<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Quem assinou, não tem cadastro e aceitou as novidades do ODSign na tela depois de assinar, com o celular que a própria pessoa
 * digitou e confirmou por código (App\Services\WhatsApp\SignerNews). Nada vem do envelope nem do cliente que o enviou.
 *
 * Quem saiu fica por 1 ano, sem receber: é a prova do aceite das mensagens que já saíram, pelo mesmo prazo do histórico delas.
 */
class WhatsappSubscriber extends Model
{
    use MassPrunable;

    protected $fillable = ['phone', 'name', 'source', 'accepted_at', 'off_at'];

    protected $casts = ['accepted_at' => 'datetime', 'off_at' => 'datetime'];

    protected function phone(): Attribute
    {
        return Attribute::make(set: fn ($value) => Phone::stored(is_string($value) ? $value : null));
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::whereNull('accepted_at')->where('off_at', '<', now()->subYear());
    }
}
