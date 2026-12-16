<?php

declare(strict_types=1);

namespace App\Domain\Integration\Models;

use Illuminate\Database\Eloquent\Model;

/** Clé d'accès à l'API publique d'une société ; seul son empreinte SHA-256 est conservée. */
class ApiKey extends Model
{
    /** Droits disponibles. */
    public const SCOPES = [
        'employees.read' => 'Lire les salariés',
        'payroll.read' => 'Lire les bulletins validés et payés',
        'leave.read' => 'Lire les soldes de congés',
    ];

    protected $fillable = ['company_id', 'name', 'prefix', 'token_hash', 'scopes', 'last_used_at', 'expires_at', 'revoked_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
