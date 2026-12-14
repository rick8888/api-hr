<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le matricule est un identifiant interne à chaque entreprise (tenant) :
 * deux sociétés doivent pouvoir utiliser « EMP001 ». L'unicité globale
 * héritée de la création de table contredisait déjà la validation applicative
 * (Store/UpdateEmployeeRequest, scopées par company_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['matricule']);
            $table->unique(['company_id', 'matricule']);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'matricule']);
            $table->unique('matricule');
        });
    }
};
