<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décompte final (solde de tout compte) : indemnités de préavis, de congés non
 * pris et de licenciement. À la validation, les montants sont injectés comme
 * éléments variables (payroll_modifiers) dans la paie du mois de sortie afin
 * de subir cotisations et impôt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('termination_date');
            $table->string('reason', 30); // resignation | dismissal | mutual_agreement | end_of_contract | retirement | death
            $table->boolean('notice_worked')->default(false);
            $table->string('payroll_period', 7);
            $table->string('currency', 3)->nullable();

            $table->decimal('seniority_years', 8, 2)->default(0);
            $table->decimal('average_monthly_salary', 18, 2)->default(0);
            $table->decimal('daily_rate', 18, 4)->default(0);
            $table->decimal('notice_days', 8, 2)->default(0);
            $table->decimal('notice_indemnity', 18, 2)->default(0);
            $table->decimal('leave_days', 8, 2)->default(0);
            $table->decimal('leave_indemnity', 18, 2)->default(0);
            $table->decimal('severance_indemnity', 18, 2)->default(0);
            $table->decimal('other_amount', 18, 2)->default(0);
            $table->decimal('total_gross', 18, 2)->default(0);

            $table->string('status', 20)->default('draft'); // draft | validated | cancelled
            $table->json('details')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('final_settlements');
    }
};
