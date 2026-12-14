<?php

declare(strict_types=1);

namespace App\Domain\Payment\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentBatchItem extends Model
{
    protected $fillable = [
        'payment_batch_id',
        'payroll_id',
        'employee_id',
        'beneficiary_name',
        'account',
        'operator',
        'amount',
        'currency',
        'reference',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class, 'payment_batch_id');
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
