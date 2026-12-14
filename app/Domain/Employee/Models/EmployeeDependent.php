<?php

declare(strict_types=1);

namespace App\Domain\Employee\Models;

use App\Domain\Shared\Concerns\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Ayant droit d'un salarié (conjoint, enfant, autre personne à charge).
 *
 * Sert au calcul des réductions pour charges de famille (ex. IPR RDC :
 * variable de formule DEPENDENTS) et aux allocations familiales.
 */
class EmployeeDependent extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    public const RELATIONSHIP_SPOUSE = 'spouse';
    public const RELATIONSHIP_CHILD = 'child';
    public const RELATIONSHIP_OTHER = 'other';

    public const RELATIONSHIPS = [
        self::RELATIONSHIP_SPOUSE,
        self::RELATIONSHIP_CHILD,
        self::RELATIONSHIP_OTHER,
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_tax_dependent' => true,
    ];

    protected $fillable = [
        'company_id',
        'employee_id',
        'relationship',
        'first_name',
        'last_name',
        'date_of_birth',
        'gender',
        'is_tax_dependent',
        'starts_at',
        'ends_at',
        'document_path',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'starts_at' => 'date',
            'ends_at' => 'date',
            'is_tax_dependent' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Personnes à charge fiscales actives sur au moins un jour de la période.
     */
    public function scopeTaxDependentDuring(Builder $query, string $periodStart, string $periodEnd): Builder
    {
        return $query
            ->where('is_tax_dependent', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $periodEnd))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $periodStart));
    }

    public function isActiveOn(CarbonInterface $date): bool
    {
        return ($this->starts_at === null || $this->starts_at->lte($date))
            && ($this->ends_at === null || $this->ends_at->gte($date));
    }
}
