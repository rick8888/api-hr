<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('declarations', function (Blueprint $table) {
            $table->string('preetabli_path')->nullable()->after('file_path');
            $table->json('preetabli_meta')->nullable()->after('preetabli_path');
        });
    }

    public function down(): void
    {
        Schema::table('declarations', function (Blueprint $table) {
            $table->dropColumn(['preetabli_path', 'preetabli_meta']);
        });
    }
};
