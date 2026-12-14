<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Models;

use App\Domain\Shared\Concerns\BelongsToCompany;
use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Declaration extends Model
{
    use BelongsToCompany;
    use HasFactory;

    protected $fillable = [
        'company_id',
        'compliance_obligation_id',
        'period',
        'status',
        'file_path',
        'preetabli_path',
        'preetabli_meta',
        'payload',
        'generated_at',
        'submitted_at',
        'paid_at',
        'paid_by',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'preetabli_meta' => 'array',
            'generated_at' => 'datetime',
            'submitted_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function obligation(): BelongsTo
    {
        return $this->belongsTo(ComplianceObligation::class, 'compliance_obligation_id');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(DeclarationPayment::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeclarationEvent::class);
    }
}
