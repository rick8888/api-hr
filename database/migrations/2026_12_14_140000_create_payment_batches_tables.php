<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lots de paiement des salaires : virement bancaire, Mobile Money (M-Pesa,
 * Airtel Money, Orange Money…), espèces. Un lot regroupe les paies validées
 * d'une période pour un mode et une devise de paiement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->string('method', 20); // bank | mobile_money | cash
            $table->string('operator', 40)->nullable(); // mpesa | airtel_money | orange_money…
            $table->string('currency', 3);
            $table->unsignedInteger('items_count')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->string('status', 20)->default('draft'); // draft | exported | paid | cancelled
            $table->timestamp('exported_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'period', 'status']);
        });

        Schema::create('payment_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('beneficiary_name');
            $table->string('account', 64)->nullable(); // IBAN/RIB ou numéro de téléphone
            $table->string('operator', 40)->nullable();
            $table->decimal('amount', 18, 2);
            $table->string('currency', 3);
            $table->string('reference', 64);
            $table->timestamps();

            $table->index('payroll_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_batch_items');
        Schema::dropIfExists('payment_batches');
    }
};
