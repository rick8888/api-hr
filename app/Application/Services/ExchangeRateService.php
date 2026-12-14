<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Currency\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Taux de change utilisés par la paie bi-devise.
 *
 * - Super-admin : gère les taux officiels plateforme (company_id NULL, ex. BCC),
 *   ou ceux d'un tenant en passant company_id.
 * - Tenant : voit les taux officiels + les siens, ne crée que les siens.
 */
final class ExchangeRateService
{
    public function __construct(private readonly TenantCompanyScope $scope) {}

    /** @param array<string, mixed> $filters */
    public function paginateForActor(User $actor, array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        $companyId = $this->scope->companyIdFor($actor, isset($filters['company_id']) ? (int) $filters['company_id'] : null);

        return ExchangeRate::query()
            ->where(function (Builder $q) use ($companyId) {
                $q->whereNull('company_id');
                if ($companyId !== null) {
                    $q->orWhere('company_id', $companyId);
                }
            })
            ->when($filters['base_currency'] ?? null, fn (Builder $q, $v) => $q->where('base_currency', strtoupper((string) $v)))
            ->when($filters['quote_currency'] ?? null, fn (Builder $q, $v) => $q->where('quote_currency', strtoupper((string) $v)))
            ->orderByDesc('rate_date')
            ->orderBy('base_currency')
            ->paginate($perPage);
    }

    /** @param array<string, mixed> $data */
    public function createForActor(User $actor, array $data): ExchangeRate
    {
        $companyId = $this->scope->companyIdFor($actor, isset($data['company_id']) ? (int) $data['company_id'] : null);

        return ExchangeRate::query()->updateOrCreate(
            [
                'company_id' => $companyId,
                'base_currency' => strtoupper((string) $data['base_currency']),
                'quote_currency' => strtoupper((string) $data['quote_currency']),
                'rate_date' => $data['rate_date'],
                'source' => $data['source'] ?? ExchangeRate::SOURCE_MANUAL,
            ],
            [
                'rate' => $data['rate'],
                'created_by' => $actor->id,
            ],
        );
    }

    public function deleteForActor(User $actor, ExchangeRate $rate): void
    {
        if ($rate->company_id === null && $actor->role !== 'super_admin') {
            throw new NotFoundHttpException('Ressource introuvable.');
        }
        if ($rate->company_id !== null) {
            $this->scope->ensureOwnsCompany($actor, $rate->company_id);
        }

        $rate->delete();
    }
}
