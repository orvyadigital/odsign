<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Um PDF assinado para cada documento (docs/modulos/conjunto-de-envelopes.md): os envelopes que saíram do mesmo envio, cada um com um
 * documento, e a mesma pessoa em todos eles. Só acrescenta: nada do que existe muda, e a funcionalidade nasce desligada.
 */
return new class extends Migration
{
    protected const FEATURE = 'envelope_sets';

    public function up(): void
    {
        Schema::create('envelope_sets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('account_id')->index()->constrained()->cascadeOnDelete();
            // O assunto que a pessoa escreveu: cada envelope leva o nome do próprio documento, e as mensagens do conjunto levam este.
            $table->string('subject', 100);
            $table->unsignedSmallInteger('total');
            $table->timestamps();
        });

        Schema::table('envelopes', function (Blueprint $table) {
            $table->foreignUuid('set_id')->nullable()->index()->constrained('envelope_sets')->nullOnDelete();
            $table->unsignedSmallInteger('set_position')->nullable();
            // A escolha de Preparar, no rascunho.
            $table->boolean('split_documents')->default(false);
            // O aviso de conclusão do conjunto que já contou este envelope.
            $table->timestamp('set_announced_at')->nullable();
        });

        // Links que a pessoa recebeu e cujo envelope saiu do conjunto (excluído, ou ela trocada nele): seguem abrindo os outros. Só o hash.
        Schema::create('envelope_set_links', function (Blueprint $table) {
            $table->string('token_hash', 64)->primary();
            $table->foreignUuid('set_id')->index()->constrained('envelope_sets')->cascadeOnDelete();
            $table->uuid('set_key')->index();
        });

        // A mesma pessoa em cada envelope do conjunto. Sai quando ela é trocada numa correção.
        Schema::table('recipients', fn (Blueprint $table) => $table->uuid('set_key')->nullable()->index());

        DB::table('features')->insertOrIgnore(['key' => self::FEATURE, 'name' => 'Um PDF assinado para cada documento', 'area' => 'app', 'default_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        Cache::forget('features.data');
    }

    public function down(): void
    {
        DB::table('feature_overrides')->where('feature_key', self::FEATURE)->delete();
        DB::table('features')->where('key', self::FEATURE)->delete();
        Cache::forget('features.data');
        Schema::table('recipients', function (Blueprint $table) {
            $table->dropIndex(['set_key']);
            $table->dropColumn('set_key');
        });
        Schema::table('envelopes', function (Blueprint $table) {
            $table->dropForeign(['set_id']);
            $table->dropIndex(['set_id']);
            $table->dropColumn(['set_id', 'set_position', 'split_documents', 'set_announced_at']);
        });
        Schema::dropIfExists('envelope_set_links');
        Schema::dropIfExists('envelope_sets');
    }
};
