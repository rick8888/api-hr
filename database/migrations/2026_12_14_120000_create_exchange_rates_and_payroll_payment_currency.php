<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paie bi-devise (ex. RDC : contrat en USD, déclarations CNSS/DGI en CDF).
 *
 * exchange_rates : 1 base_currency = rate quote_currency à rate_date.
 * company_id NULL = taux officiel plateforme (ex. BCC) ; sinon taux propre
 * au tenant, prioritaire sur le taux plateforme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('base_currency', 3);
            $table->string('quote_currency', 3);
            $table->decimal('rate', 20, 8);
            $table->date('rate_date');
            $table->string('source', 40)->default('manual'); // BCC | BCEAO | BEAC | manual
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'base_currency', 'quote_currency', 'rate_date', 'source'], 'exchange_rates_unique');
            $table->index(['base_currency', 'quote_currency', 'rate_date']);
        });

        Schema::table('payrolls', function (Blueprint $table) {
            $table->string('payment_currency', 3)->nullable()->after('currency');
            $table->decimal('exchange_rate', 20, 8)->nullable()->after('payment_currency');
            $table->decimal('net_payment', 18, 2)->nullable()->after('exchange_rate');
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropColumn(['payment_currency', 'exchange_rate', 'net_payment']);
        });

        Schema::dropIfExists('exchange_rates');
    }
};
