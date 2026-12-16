<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 3.2 — Versions datées des cotisations et impôts (taux, plafond, plancher,
 * formules, barème). La fiche legal_taxes garde l'identité de la cotisation
 * (code, nom, assiette, ordre) et les valeurs d'origine ; une version
 * s'applique aux paies dont le mois se termine à partir de sa date d'effet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_tax_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_tax_id')->constrained('legal_taxes')->cascadeOnDelete();
            $table->date('effective_from');
            $table->decimal('employer_rate', 8, 4)->default(0);
            $table->decimal('employee_rate', 8, 4)->default(0);
            $table->decimal('ceiling', 18, 2)->nullable();
            $table->decimal('floor', 18, 2)->nullable();
            $table->text('formula')->nullable();
            $table->text('employer_formula')->nullable();
            $table->string('applies_if', 255)->nullable();
            $table->json('brackets')->nullable();
            // Texte de référence (arrêté, décret, circulaire) et commentaire.
            $table->string('legal_reference', 255)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['legal_tax_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_tax_versions');
    }
};
