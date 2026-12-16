<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Acquisition mensuelle des congés légaux (3.2) : un crédit par salarié, type de congé et mois. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_balance_adjustments', function (Blueprint $table) {
            $table->string('period', 7)->nullable()->after('year');
            $table->index(['employee_id', 'leave_type_id', 'type', 'period'], 'leave_adjustments_period_index');
        });
    }

    public function down(): void
    {
        Schema::table('leave_balance_adjustments', function (Blueprint $table) {
            $table->dropIndex('leave_adjustments_period_index');
            $table->dropColumn('period');
        });
    }
};
