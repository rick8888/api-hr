<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Shared\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Rappel (ou trop-perçu) issu du recalcul d'un bulletin déjà validé ou payé. */
class PayrollRetroAdjustment extends Model
{
    use BelongsToCompany;

    public const STATUS_APPLIED = 'applied';
    public const STATUS_CANCELLED = 'cancelled';

    /** Préfixe des codes d'éléments variables générés (RAPPEL_202609…). */
    public const MODIFIER_PREFIX = 'RAPPEL_';

    protected $fillable = [
        'company_id',
        'employee_id',
        'payroll_id',
        'source_period',
        'target_period',
        'currency',
        'original_gross',
        'recalculated_gross',
        'original_net',
        'recalculated_net',
        'delta_taxable',
        'delta_non_taxable',
        'status',
        'modifier_ids',
        'details',
        'reason',
        'created_by',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'original_gross' => 'decimal:2',
            'recalculated_gross' => 'decimal:2',
            'original_net' => 'decimal:2',
            'recalculated_net' => 'decimal:2',
            'delta_taxable' => 'decimal:2',
            'delta_non_taxable' => 'decimal:2',
            'modifier_ids' => 'array',
            'details' => 'array',
            'cancelled_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }
}
