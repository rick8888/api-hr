<?php

declare(strict_types=1);

namespace App\Domain\Platform\Models;

use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactRequest extends Model
{
    public const STATUSES = ['new', 'read', 'processed', 'archived'];

    protected $fillable = [
        'name',
        'email',
        'company',
        'subject',
        'message',
        'status',
        'read_at',
        'ip_address',
    ];

    public function createdCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'created_company_id');
    }

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }
}
