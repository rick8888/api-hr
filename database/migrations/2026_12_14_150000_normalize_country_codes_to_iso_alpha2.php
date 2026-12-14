<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Codes pays alignés sur ISO 3166-1 alpha-2 (référentiel partagé avec le front
 * et les échanges officiels) : la Côte d'Ivoire passe de « CIV » à « CI ».
 */
return new class extends Migration
{
    private const RENAMES = ['CIV' => 'CI'];

    public function up(): void
    {
        foreach (self::RENAMES as $legacy => $iso) {
            if (! DB::table('countries')->where('code', $iso)->exists()) {
                DB::table('countries')->where('code', $legacy)->update(['code' => $iso]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::RENAMES as $legacy => $iso) {
            if (! DB::table('countries')->where('code', $legacy)->exists()) {
                DB::table('countries')->where('code', $iso)->update(['code' => $legacy]);
            }
        }
    }
};
