<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('declarations', function (Blueprint $table) {
            $table->string('external_reference', 120)->nullable()->after('submitted_at');
            $table->text('rejection_reason')->nullable()->after('external_reference');
            $table->foreignId('submitted_by')->nullable()->after('rejection_reason')
                ->constrained('users')->nullOnDelete();
        });

        Schema::create('declaration_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('declaration_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3);
            $table->timestamp('paid_at');
            $table->string('reference', 120)->nullable();
            $table->string('proof_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['declaration_id', 'currency', 'paid_at']);
        });

        Schema::create('declaration_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('declaration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 60);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['declaration_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('declaration_events');
        Schema::dropIfExists('declaration_payments');

        Schema::table('declarations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropColumn(['external_reference', 'rejection_reason']);
        });
    }
};
