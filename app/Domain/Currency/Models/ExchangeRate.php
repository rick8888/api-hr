<?php

declare(strict_types=1);

namespace App\Domain\Currency\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 1 base_currency = rate quote_currency, à la date rate_date.
 * company_id NULL = taux officiel plateforme (BCC, BCEAO, BEAC…).
 */
class ExchangeRate extends Model
{
    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'company_id',
        'base_currency',
        'quote_currency',
        'rate',
        'rate_date',
        'source',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'rate_date' => 'date',
        ];
    }
}
