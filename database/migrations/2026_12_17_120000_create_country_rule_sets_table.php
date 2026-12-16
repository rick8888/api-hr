<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 3.2 — Règles pays datées modifiables par la plateforme : règles de rupture
 * (préavis, indemnités) et plan comptable de paie. Sans version enregistrée,
 * les fichiers database/data/*.json restent la référence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('country_rule_sets', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 2);
            // termination | accounting
            $table->string('kind', 20);
            $table->date('effective_from');
            $table->json('payload');
            $table->string('legal_reference', 255)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['country_code', 'kind', 'effective_from'], 'country_rule_sets_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('country_rule_sets');
    }
};
