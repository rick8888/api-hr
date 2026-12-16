<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.5 — Intégration des pointeuses ZKTeco.
 *
 *  - attendance_devices : pointeuses déclarées (numéro de série, site, fuseau) ;
 *  - attendance_device_punches : pointages bruts reçus (push ADMS ou fichier),
 *    rapprochés ensuite avec les présences ;
 *  - employees.device_pin : numéro de badge / code de l'employé dans la pointeuse.
 *
 * Les tables déjà présentes sont conservées : une première version échouait sous
 * MySQL après leur création (nom d'index de plus de 64 caractères).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_devices')) {
            Schema::create('attendance_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('site_id')->nullable()->constrained('sites')->nullOnDelete();
                $table->string('name', 120);
                $table->string('serial_number', 64)->unique();
                $table->string('model', 80)->nullable();
                $table->string('timezone', 64)->nullable();
                $table->string('allowed_ips', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->dateTime('last_seen_at')->nullable();
                $table->string('last_ip', 45)->nullable();
                $table->string('last_attlog_stamp', 32)->nullable();
                $table->string('firmware', 80)->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('attendance_device_punches')) {
            Schema::create('attendance_device_punches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('attendance_device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
                $table->string('source', 10);
                $table->string('device_pin', 20);
                $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
                $table->dateTime('punched_at');
                $table->unsignedSmallInteger('punch_state')->nullable();
                $table->unsignedSmallInteger('verify_mode')->nullable();
                $table->string('work_code', 20)->nullable();
                $table->string('status', 20)->default('pending');
                $table->string('status_reason', 255)->nullable();
                $table->foreignId('attendance_record_id')->nullable()->constrained()->nullOnDelete();
                $table->string('import_batch', 36)->nullable();
                $table->timestamps();
            });
        }

        // Noms explicites : ceux générés dépassent la limite de MySQL.
        Schema::table('attendance_device_punches', function (Blueprint $table) {
            $table->unique(['company_id', 'device_pin', 'punched_at'], 'device_punches_company_pin_time_unique');
            $table->index(['company_id', 'status'], 'device_punches_company_status_index');
            $table->index(['company_id', 'employee_id', 'punched_at'], 'device_punches_company_employee_time_index');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('device_pin', 20)->nullable()->after('matricule');
            $table->unique(['company_id', 'device_pin']);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'device_pin']);
            $table->dropColumn('device_pin');
        });

        Schema::dropIfExists('attendance_device_punches');
        Schema::dropIfExists('attendance_devices');
    }
};
