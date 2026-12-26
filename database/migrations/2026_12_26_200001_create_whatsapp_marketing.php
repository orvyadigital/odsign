<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Superadmin › WhatsApp › Marketing: o aceite de cada pessoa cadastrada (quando e onde), as campanhas, as automações e os
 * envios únicos, e quem entrou em cada um. O celular não é copiado para cá: vale o confirmado do cadastro, na hora do envio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('whatsapp_marketing_at')->nullable()->index();
            $table->string('whatsapp_marketing_source', 20)->nullable();
            $table->timestamp('whatsapp_marketing_off_at')->nullable();
        });
        Schema::create('whatsapp_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('kind', 20);
            $table->string('status', 20)->index();
            $table->string('status_detail', 500)->nullable();
            $table->foreignId('whatsapp_template_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->json('audience')->nullable();
            $table->string('trigger', 20)->nullable();
            $table->unsignedSmallInteger('delay_days')->default(0);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('whatsapp_campaign_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_message_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('reason', 200)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['whatsapp_campaign_id', 'user_id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_campaign_sends');
        Schema::dropIfExists('whatsapp_campaigns');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['whatsapp_marketing_at']);
            $table->dropColumn(['whatsapp_marketing_at', 'whatsapp_marketing_source', 'whatsapp_marketing_off_at']);
        });
    }
};
