<?php

declare(strict_types=1);

namespace App\Domain\Payment\Models;

use App\Domain\Shared\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentBatch extends Model
{
    use BelongsToCompany;
    public const METHOD_BANK = 'bank';
    public const METHOD_MOBILE_MONEY = 'mobile_money';
    public const METHOD_CASH = 'cash';

    public const METHODS = [self::METHOD_BANK, self::METHOD_MOBILE_MONEY, self::METHOD_CASH];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_EXPORTED = 'exported';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id',
        'period',
        'method',
        'operator',
        'currency',
        'items_count',
        'total_amount',
        'status',
        'exported_at',
        'paid_at',
        'created_by',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'items_count' => 'integer',
            'total_amount' => 'decimal:2',
            'exported_at' => 'datetime',
            'paid_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PaymentBatchItem::class);
    }
}
