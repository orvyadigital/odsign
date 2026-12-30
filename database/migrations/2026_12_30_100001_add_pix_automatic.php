<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pix Automático nas mensalidades (docs/integracoes/asaas.md): a autorização da assinatura no banco de quem paga e o débito de cada
 * cobrança. Só acrescenta, e a funcionalidade nasce desligada.
 */
return new class extends Migration
{
    protected const FEATURE = 'billing.pix_automatic';

    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('pix_auto_id', 64)->nullable();
            $table->string('pix_auto_status', 10)->nullable();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->string('pix_debit_id', 64)->nullable();
            $table->string('pix_debit', 10)->nullable();
        });
        DB::table('features')->insertOrIgnore(['key' => self::FEATURE, 'name' => 'Pix Automático', 'area' => 'app', 'default_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        Cache::forget('features.data');
    }

    public function down(): void
    {
        DB::table('feature_overrides')->where('feature_key', self::FEATURE)->delete();
        DB::table('features')->where('key', self::FEATURE)->delete();
        Cache::forget('features.data');
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn(['pix_debit_id', 'pix_debit']));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn(['pix_auto_id', 'pix_auto_status']));
    }
};
