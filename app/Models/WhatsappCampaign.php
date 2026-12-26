<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Campanha, automação ou envio único de Superadmin › WhatsApp › Marketing (App\Services\WhatsApp\WhatsAppMarketing). */
class WhatsappCampaign extends Model
{
    use HasNumericKey, LogsActivity;

    public const KINDS = ['campaign' => 'Campanha', 'automation' => 'Automação', 'single' => 'Envio único'];

    public const STATUS_LABELS = [
        'draft' => 'Rascunho',
        'scheduled' => 'Agendada',
        'sending' => 'Enviando',
        'active' => 'Ativa',
        'paused' => 'Pausada',
        'sent' => 'Enviada',
        'canceled' => 'Cancelada',
    ];

    /** Situações em que as mensagens saem. */
    public const RUNNING = ['sending', 'active'];

    protected $fillable = ['name', 'kind', 'status', 'status_detail', 'whatsapp_template_id', 'audience', 'trigger', 'delay_days', 'scheduled_at', 'started_at', 'finished_at', 'created_by'];

    protected $casts = ['audience' => 'array', 'delay_days' => 'integer', 'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsappTemplate::class, 'whatsapp_template_id');
    }

    public function sends(): HasMany
    {
        return $this->hasMany(WhatsappCampaignSend::class);
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
