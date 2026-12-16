<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.5 — Origine d'une pause : « device » = déduite des pointages de la
 * pointeuse (recalculée avec la journée), null = pointage mobile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_breaks', function (Blueprint $table) {
            $table->string('source', 10)->nullable()->after('attendance_record_id');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_breaks', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
