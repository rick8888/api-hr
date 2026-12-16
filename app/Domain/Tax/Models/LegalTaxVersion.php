<?php

declare(strict_types=1);

namespace App\Domain\Tax\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Version datée des paramètres de calcul d'une cotisation (3.2). */
class LegalTaxVersion extends Model
{
    /** Champs de calcul portés par une version (le reste reste sur la fiche). */
    public const CALCULATION_FIELDS = [
        'employer_rate',
        'employee_rate',
        'ceiling',
        'floor',
        'formula',
        'employer_formula',
        'applies_if',
    ];

    protected $fillable = [
        'legal_tax_id',
        'effective_from',
        'employer_rate',
        'employee_rate',
        'ceiling',
        'floor',
        'formula',
        'employer_formula',
        'applies_if',
        'brackets',
        'legal_reference',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'employer_rate' => 'decimal:4',
            'employee_rate' => 'decimal:4',
            'ceiling' => 'decimal:2',
            'floor' => 'decimal:2',
            'brackets' => 'array',
        ];
    }

    public function legalTax(): BelongsTo
    {
        return $this->belongsTo(LegalTax::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
