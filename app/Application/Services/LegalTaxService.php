<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTO\Tax\LegalTaxData;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Tax\Models\LegalTax;
use App\Domain\Tax\Repositories\LegalTaxRepositoryInterface;
use App\Domain\Tax\Repositories\TaxBracketRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LegalTaxService
{
    public function __construct(
        private readonly LegalTaxRepositoryInterface $repository,
        private readonly TaxBracketRepositoryInterface $bracketRepository,
        private readonly AuditLogger $audit,
    ) {
    }

    public function paginate(int $perPage = 15, ?int $countryId = null): LengthAwarePaginator
    {
        return $this->repository->paginate($perPage, $countryId);
    }

    public function find(int $id): ?LegalTax
    {
        return $this->repository->find($id);
    }

    public function create(LegalTaxData $data): LegalTax
    {
        return DB::transaction(function () use ($data) {
            $tax = $this->repository->create($data->toModelArray());

            if ($data->brackets !== []) {
                $this->bracketRepository->createMany($tax, $data->brackets);
            }

            $this->audit->log('legal_tax.created', $tax, ['code' => $tax->code]);

            return $this->repository->find($tax->id) ?? $tax;
        });
    }

    public function update(LegalTax $tax, LegalTaxData $data): LegalTax
    {
        return DB::transaction(function () use ($tax, $data) {
            $updated = $this->repository->update($tax, $data->toModelArray());

            if ($data->type === LegalTax::TYPE_PROGRESSIVE) {
                $this->bracketRepository->replaceForTax($updated, $data->brackets);
            } else {
                $this->bracketRepository->deleteForTax($updated);
            }

            $this->audit->log('legal_tax.updated', $updated, ['code' => $updated->code]);

            return $this->repository->find($updated->id) ?? $updated;
        });
    }

    /** @param array<string, mixed> $validated */
    public function updateFromValidated(LegalTax $tax, array $validated): LegalTax
    {
        $tax = $this->repository->find($tax->id) ?? $tax;
        $reason = trim((string) ($validated['correction_reason'] ?? ''));
        unset($validated['correction_reason']);
        $before = $this->modelToArray($tax) + ['brackets' => $this->bracketsOf($tax)];
        $payload = array_merge($this->modelToArray($tax), $validated);

        if (! array_key_exists('brackets', $validated)) {
            $payload['brackets'] = $before['brackets'];
        }

        $changed = $this->changedCalculationFields($before, $payload);
        if ($changed !== []) {
            $locked = $this->lockedPayrollsUsingBaseValues($tax);
            if ($locked > 0 && $reason === '') {
                throw ValidationException::withMessages([
                    'correction_reason' => "Ces paramètres ont servi à {$locked} bulletin(s) validé(s) ou payé(s) : "
                        .'pour un changement de loi, créez une nouvelle version datée (bouton « Versions »). '
                        .'S\'il s\'agit de corriger une erreur de saisie, indiquez le motif de la correction.',
                ]);
            }
        }

        $updated = $this->update($tax, LegalTaxData::fromArray($payload));

        if ($changed !== []) {
            $this->audit->log('legal_tax.calculation_corrected', $updated, [
                'code' => $updated->code,
                'reason' => $reason !== '' ? $reason : null,
                'before' => array_intersect_key($before, array_flip($changed)),
                'after' => array_intersect_key($payload, array_flip($changed)),
            ]);
        }

        return $updated;
    }

    /** Champs qui changent le montant calculé d'un bulletin. */
    private const CALCULATION_FIELDS = ['type', 'base_target', 'employer_rate', 'employee_rate', 'ceiling', 'floor', 'formula', 'employer_formula', 'applies_if', 'brackets'];

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    private function changedCalculationFields(array $before, array $after): array
    {
        $norm = function (mixed $value): mixed {
            if (is_array($value)) {
                return array_map(fn ($row) => array_map(fn ($v) => is_numeric($v) ? round((float) $v, 6) : $v, array_intersect_key((array) $row, array_flip(['min_amount', 'max_amount', 'rate', 'fixed_deduction']))), array_values($value));
            }
            if (is_numeric($value)) {
                return round((float) $value, 6);
            }

            return $value === '' ? null : $value;
        };

        return array_values(array_filter(
            self::CALCULATION_FIELDS,
            fn (string $field) => array_key_exists($field, $after) && $norm($before[$field] ?? null) !== $norm($after[$field]),
        ));
    }

    /**
     * Bulletins validés ou payés calculés avec les valeurs de la fiche, c'est-à-dire
     * antérieurs à la première version datée (toutes périodes s'il n'y en a pas).
     */
    private function lockedPayrollsUsingBaseValues(LegalTax $tax): int
    {
        $firstVersion = $tax->versions()->min('effective_from');

        return Payroll::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('country_id', $tax->country_id)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->when($firstVersion, fn ($q) => $q->whereDate('period_end', '<', (string) $firstVersion))
            ->count();
    }

    /** @return list<array<string, mixed>> */
    private function bracketsOf(LegalTax $tax): array
    {
        return $tax->brackets
            ->map(fn ($b) => [
                'min_amount' => $b->min_amount,
                'max_amount' => $b->max_amount,
                'rate' => $b->rate,
                'fixed_deduction' => $b->fixed_deduction,
                'sequence' => $b->sequence,
            ])
            ->values()
            ->all();
    }

    public function delete(LegalTax $tax): bool
    {
        return DB::transaction(function () use ($tax) {
            $this->bracketRepository->deleteForTax($tax);
            $this->audit->log('legal_tax.deleted', $tax, ['code' => $tax->code]);

            return $this->repository->delete($tax);
        });
    }

    /** @return array<string, mixed> */
    private function modelToArray(LegalTax $tax): array
    {
        return [
            'country_id' => $tax->country_id,
            'code' => $tax->code,
            'name' => $tax->name,
            'description' => $tax->description,
            'category' => $tax->category,
            'type' => $tax->type,
            'base_target' => $tax->base_target,
            'employer_rate' => $tax->employer_rate,
            'employee_rate' => $tax->employee_rate,
            'ceiling' => $tax->ceiling,
            'floor' => $tax->floor,
            'formula' => $tax->formula,
            'employer_formula' => $tax->employer_formula,
            'applies_if' => $tax->applies_if,
            'reduces_taxable' => $tax->reduces_taxable,
            'is_active' => $tax->is_active,
            'sequence' => $tax->sequence,
            'effective_from' => optional($tax->effective_from)->toDateString(),
            'effective_to' => optional($tax->effective_to)->toDateString(),
        ];
    }
}
