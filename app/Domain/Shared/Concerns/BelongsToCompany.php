<?php

declare(strict_types=1);

namespace App\Domain\Shared\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Isolation multi-tenant « en profondeur ».
 *
 * Quand un utilisateur d'entreprise est authentifié, toute requête Eloquent sur
 * le modèle est automatiquement restreinte à sa company_id (et le route model
 * binding renvoie 404 pour l'identifiant d'un autre tenant). Les services
 * continuent de filtrer explicitement : ce scope est un filet de sécurité contre
 * l'oubli, pas un remplacement.
 *
 * Sans effet pour le super-admin, en console (commandes, files d'attente,
 * seeders) et pour un utilisateur sans entreprise.
 * Contournement explicite : Model::query()->withoutGlobalScope('company').
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $companyId = self::tenantCompanyId();
            if ($companyId !== null) {
                $builder->where($builder->qualifyColumn('company_id'), $companyId);
            }
        });

        static::creating(function (Model $model): void {
            $companyId = self::tenantCompanyId();
            if ($companyId !== null && $model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', $companyId);
            }
        });
    }

    private static function tenantCompanyId(): ?int
    {
        // hasUser() ne déclenche pas de résolution d'utilisateur (pas de requête, pas de récursion).
        if (! auth()->hasUser()) {
            return null;
        }

        $user = auth()->user();
        if ($user === null || ($user->role ?? null) === 'super_admin' || $user->company_id === null) {
            return null;
        }

        return (int) $user->company_id;
    }
}
