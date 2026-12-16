<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 3.1 — Tableaux de bord RH.
 *
 *  - employees.site_id : site d'affectation du salarié (Kinshasa, Lubumbashi, site minier…) ;
 *  - payrolls.site_id / payrolls.department : affectation figée au calcul du bulletin,
 *    pour que le coût par site ou par département d'un mois passé ne change pas
 *    quand le salarié est muté.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('site_id')->nullable()->after('department')->constrained('sites')->nullOnDelete();
        });

        Schema::table('payrolls', function (Blueprint $table) {
            $table->foreignId('site_id')->nullable()->after('country_id')->constrained('sites')->nullOnDelete();
            $table->string('department', 160)->nullable()->after('site_id');
        });

        // Bulletins existants : département actuel du salarié (seule information disponible).
        DB::table('payrolls')->update([
            'department' => DB::raw('(SELECT employees.department FROM employees WHERE employees.id = payrolls.employee_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('site_id');
            $table->dropColumn('department');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
