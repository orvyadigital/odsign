<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Novidades pelo WhatsApp: o convite no Início (e o Agora não dele), a caixa do cadastro e quem assinou sem conta, que aceita com o
 * próprio celular, confirmado por código. Um envio passa a ser para um usuário ou para uma dessas pessoas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('whatsapp_marketing_dismissed_at')->nullable());
        Schema::table('signups', fn (Blueprint $table) => $table->boolean('whatsapp_marketing')->default(false));
        Schema::create('whatsapp_subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('name', 60);
            $table->string('source', 20);
            $table->timestamp('accepted_at')->nullable()->index();
            $table->timestamp('off_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::table('whatsapp_campaign_sends', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreignId('whatsapp_subscriber_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->unique(['whatsapp_campaign_id', 'whatsapp_subscriber_id'], 'whatsapp_campaign_sends_subscriber_unique');
        });
    }

    public function down(): void
    {
        DB::table('whatsapp_campaign_sends')->whereNull('user_id')->delete();
        Schema::table('whatsapp_campaign_sends', function (Blueprint $table) {
            $table->dropUnique('whatsapp_campaign_sends_subscriber_unique');
            $table->dropConstrainedForeignId('whatsapp_subscriber_id');
        });
        Schema::table('whatsapp_campaign_sends', fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable(false)->change());
        Schema::dropIfExists('whatsapp_subscribers');
        Schema::table('signups', fn (Blueprint $table) => $table->dropColumn('whatsapp_marketing'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('whatsapp_marketing_dismissed_at'));
    }
};
