<?php

declare(strict_types=1);

namespace App\Domain\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Version datée d'un jeu de règles pays (3.2). */
class CountryRuleSet extends Model
{
    public const KIND_TERMINATION = 'termination';

    public const KIND_ACCOUNTING = 'accounting';

    /** Congés légaux : droit annuel, majorations, types de congés à créer. */
    public const KIND_LEAVE = 'leave';

    public const KINDS = [self::KIND_TERMINATION, self::KIND_ACCOUNTING, self::KIND_LEAVE];

    protected $fillable = [
        'country_code',
        'kind',
        'effective_from',
        'payload',
        'legal_reference',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'payload' => 'array',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
