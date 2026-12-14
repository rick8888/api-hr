<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Shared\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalSettlement extends Model
{
    use BelongsToCompany;
    public const STATUS_DRAFT = 'draft';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_CANCELLED = 'cancelled';

    public const REASON_RESIGNATION = 'resignation';
    public const REASON_DISMISSAL = 'dismissal';
    public const REASON_MUTUAL = 'mutual_agreement';
    public const REASON_END_OF_CONTRACT = 'end_of_contract';
    public const REASON_RETIREMENT = 'retirement';
    public const REASON_DEATH = 'death';

    public const REASONS = [
        self::REASON_RESIGNATION,
        self::REASON_DISMISSAL,
        self::REASON_MUTUAL,
        self::REASON_END_OF_CONTRACT,
        self::REASON_RETIREMENT,
        self::REASON_DEATH,
    ];

    /** Préfixe des codes d'éléments variables générés à la validation. */
    public const MODIFIER_PREFIX = 'STC_';

    protected $fillable = [
        'company_id',
        'employee_id',
        'termination_date',
        'reason',
        'notice_worked',
        'payroll_period',
        'currency',
        'seniority_years',
        'average_monthly_salary',
        'daily_rate',
        'notice_days',
        'notice_indemnity',
        'leave_days',
        'leave_indemnity',
        'severance_indemnity',
        'other_amount',
        'total_gross',
        'status',
        'details',
        'notes',
        'created_by',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'termination_date' => 'date',
            'notice_worked' => 'boolean',
            'seniority_years' => 'decimal:2',
            'average_monthly_salary' => 'decimal:2',
            'daily_rate' => 'decimal:4',
            'notice_days' => 'decimal:2',
            'notice_indemnity' => 'decimal:2',
            'leave_days' => 'decimal:2',
            'leave_indemnity' => 'decimal:2',
            'severance_indemnity' => 'decimal:2',
            'other_amount' => 'decimal:2',
            'total_gross' => 'decimal:2',
            'details' => 'array',
            'validated_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
