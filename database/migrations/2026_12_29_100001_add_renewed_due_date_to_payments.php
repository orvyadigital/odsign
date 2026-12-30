<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vencimento posto no Asaas na mensalidade vencida que trocou de forma de pagamento (PaymentMethodChange): ele não aceita a troca com
 * a data que já passou. Aqui vale o vencimento de sempre (due_date), e o atraso continua contando dele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->date('renewed_due_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('renewed_due_date');
        });
    }
};
