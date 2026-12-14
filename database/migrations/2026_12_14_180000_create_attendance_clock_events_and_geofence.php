<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.6 (étapes C et D) — pointage hors-ligne et contrôles anti-fraude.
 *
 *  - attendance_clock_events : trace brute de chaque pointage (heure déclarée
 *    par le téléphone, heure de réception, GPS, hors-ligne, anomalies) ;
 *  - attendance_records : drapeau « à vérifier » posé par les anomalies ;
 *  - sites : coordonnées et rayon de la zone de pointage autorisée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_clock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('attendance_record_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->string('type', 20);
            $table->string('client_event_id', 64)->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('device_captured_at')->nullable();
            $table->dateTime('received_at');
            $table->boolean('offline')->default(false);
            $table->unsignedInteger('sync_delay_minutes')->default(0);
            $table->integer('clock_skew_seconds')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->string('gps_error', 30)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->json('flags')->nullable();
            $table->string('status', 20)->default('accepted');
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'client_event_id']);
            $table->index(['company_id', 'employee_id', 'occurred_at']);
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->boolean('needs_review')->default(false)->after('status');
            $table->json('review_flags')->nullable()->after('needs_review');
            $table->dateTime('reviewed_at')->nullable()->after('review_flags');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();
            $table->index(['company_id', 'needs_review']);
        });

        Schema::table('sites', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->after('address');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->unsignedInteger('geofence_radius_m')->nullable()->after('longitude');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'geofence_radius_m']);
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'needs_review']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['needs_review', 'review_flags', 'reviewed_at']);
        });

        Schema::dropIfExists('attendance_clock_events');
    }
};
