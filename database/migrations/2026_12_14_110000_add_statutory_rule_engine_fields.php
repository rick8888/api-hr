<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 — paramétrage légal générique (multi-pays) :
 *  - legal_taxes.employer_formula : part patronale calculée par formule
 *    (ex. INPP RDC selon l'effectif : variable HEADCOUNT).
 *  - legal_taxes.applies_if : condition d'application (ex. IERE : IS_EXPAT).
 *  - salary_components.excluded_tax_codes : matrice d'assujettissement
 *    (codes des cotisations dont l'assiette BASE/GROSS exclut ce composant).
 *  - salary_components.exemption_cap_formula : plafond d'exonération
 *    (ex. logement exonéré jusqu'à 30 % du salaire de base).
 *  - employees : statut expatrié, nationalité, situation familiale, Mobile Money.
 *  - employee_dependents : ayants droit (personnes à charge fiscales).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_taxes', function (Blueprint $table) {
            $table->text('employer_formula')->nullable()->after('formula');
            $table->text('applies_if')->nullable()->after('employer_formula');
        });

        Schema::table('salary_components', function (Blueprint $table) {
            $table->json('excluded_tax_codes')->nullable()->after('depends_on');
            $table->text('exemption_cap_formula')->nullable()->after('excluded_tax_codes');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('nationality', 2)->nullable()->after('country_id');
            $table->boolean('is_expatriate')->default(false)->after('nationality');
            $table->string('marital_status', 20)->nullable()->after('is_expatriate');
            $table->string('mobile_money_operator', 40)->nullable()->after('bank_account');
            $table->string('mobile_money_number', 40)->nullable()->after('mobile_money_operator');
        });

        Schema::create('employee_dependents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('relationship', 20); // spouse | child | other
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 1)->nullable();
            $table->boolean('is_tax_dependent')->default(true);
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->string('document_path')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'is_tax_dependent']);
            $table->index('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_dependents');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['nationality', 'is_expatriate', 'marital_status', 'mobile_money_operator', 'mobile_money_number']);
        });

        Schema::table('salary_components', function (Blueprint $table) {
            $table->dropColumn(['excluded_tax_codes', 'exemption_cap_formula']);
        });

        Schema::table('legal_taxes', function (Blueprint $table) {
            $table->dropColumn(['employer_formula', 'applies_if']);
        });
    }
};
