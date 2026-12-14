<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clôture de période de paie et rappels rétroactifs.
 *
 * - payroll_period_closures : une ligne par clôture ; la clôture active d'un
 *   mois est celle dont reopened_at est NULL. Une réouverture est motivée et
 *   conservée (historique).
 * - payroll_retro_adjustments : recalcul d'un bulletin déjà validé / payé ; le
 *   différentiel (rappel ou trop-perçu) est injecté comme élément variable dans
 *   la paie d'une période ouverte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_period_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->timestamp('closed_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('totals')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reopen_reason')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'period']);
        });

        Schema::create('payroll_retro_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_id')->nullable()->constrained('payrolls')->nullOnDelete();
            $table->string('source_period', 7);
            $table->string('target_period', 7);
            $table->string('currency', 3)->nullable();
            $table->decimal('original_gross', 18, 2)->default(0);
            $table->decimal('recalculated_gross', 18, 2)->default(0);
            $table->decimal('original_net', 18, 2)->default(0);
            $table->decimal('recalculated_net', 18, 2)->default(0);
            $table->decimal('delta_taxable', 18, 2)->default(0);
            $table->decimal('delta_non_taxable', 18, 2)->default(0);
            $table->string('status', 20)->default('applied'); // applied | cancelled
            $table->json('modifier_ids')->nullable();
            $table->json('details')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'target_period']);
            $table->index(['employee_id', 'source_period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_retro_adjustments');
        Schema::dropIfExists('payroll_period_closures');
    }
};
