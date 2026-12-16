<?php

declare(strict_types=1);

namespace App\Domain\Integration\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Adresse abonnée aux événements d'une société. */
class WebhookEndpoint extends Model
{
    /** Événements publiés. */
    public const EVENTS = [
        'employee.created' => 'Salarié créé',
        'employee.updated' => 'Fiche salarié modifiée',
        'payroll.validated' => 'Bulletin validé',
        'payroll.paid' => 'Bulletin payé',
        'leave_request.approved' => 'Congé approuvé',
    ];

    protected $fillable = ['company_id', 'url', 'secret', 'events', 'is_active', 'description', 'created_by'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['events' => 'array', 'is_active' => 'boolean', 'secret' => 'encrypted'];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
