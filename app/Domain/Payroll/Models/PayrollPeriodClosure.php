<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Shared\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Clôture d'un mois de paie : plus aucun bulletin de la période ne peut changer. */
class PayrollPeriodClosure extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'period',
        'closed_at',
        'closed_by',
        'totals',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'totals' => 'array',
        ];
    }

    public function isActive(): bool
    {
        return $this->reopened_at === null;
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('reopened_at');
    }

    public static function isClosed(int $companyId, string $period): bool
    {
        return static::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->whereNull('reopened_at')
            ->exists();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
