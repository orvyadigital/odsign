<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma pessoa numa campanha, uma vez só por campanha: pending (espera a vez), queued (na fila), sent (entregue à Meta; o que
 * houve depois está na mensagem), failed ou skipped (com o motivo).
 */
class WhatsappCampaignSend extends Model
{
    protected $fillable = ['whatsapp_campaign_id', 'user_id', 'whatsapp_subscriber_id', 'whatsapp_message_id', 'status', 'reason', 'attempts'];

    protected $casts = ['attempts' => 'integer'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WhatsappCampaign::class, 'whatsapp_campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Quem assinou e aceitou, sem ter cadastro. */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(WhatsappSubscriber::class, 'whatsapp_subscriber_id');
    }

    public function person(): User|WhatsappSubscriber|null
    {
        return $this->user ?? $this->subscriber;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsappMessage::class, 'whatsapp_message_id');
    }
}
