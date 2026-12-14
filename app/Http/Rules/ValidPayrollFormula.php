<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Engines\FormulaEngine;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Vérifie qu'une formule de paie est syntaxiquement valide pour le FormulaEngine
 * (variables inconnues tolérées : elles valent 0 à l'évaluation).
 */
final class ValidPayrollFormula implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || trim((string) $value) === '') {
            return;
        }

        if (! app(FormulaEngine::class)->isValid((string) $value)) {
            $fail('La formule :attribute est invalide.');
        }
    }
}
