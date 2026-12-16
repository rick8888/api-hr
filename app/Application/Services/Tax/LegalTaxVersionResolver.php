<?php

declare(strict_types=1);

namespace App\Application\Services\Tax;

use App\Domain\Tax\Models\LegalTax;
use App\Domain\Tax\Models\LegalTaxVersion;
use App\Domain\Tax\Models\TaxBracket;
use Illuminate\Database\Eloquent\Collection;

/**
 * Paramètres d'une cotisation en vigueur à une date (3.2) : la dernière
 * version dont la date d'effet est atteinte, sinon les valeurs de la fiche.
 * Renvoie une copie non enregistrée : la fiche d'origine n'est pas modifiée.
 */
final class LegalTaxVersionResolver
{
    public function resolve(LegalTax $tax, string $date): LegalTax
    {
        $version = $this->versionAt($tax, $date);
        if ($version === null) {
            return $tax;
        }

        $resolved = clone $tax;
        foreach (LegalTaxVersion::CALCULATION_FIELDS as $field) {
            $resolved->setAttribute($field, $version->getAttribute($field));
        }
        $resolved->setRelation('brackets', new Collection(array_map(
            fn (array $b, int $i) => new TaxBracket([
                'legal_tax_id' => $tax->id,
                'min_amount' => $b['min_amount'] ?? 0,
                'max_amount' => $b['max_amount'] ?? null,
                'rate' => $b['rate'] ?? 0,
                'fixed_deduction' => $b['fixed_deduction'] ?? 0,
                'sequence' => $b['sequence'] ?? $i + 1,
            ]),
            array_values($version->brackets ?? []),
            array_keys(array_values($version->brackets ?? [])),
        )));
        $resolved->setRelation('appliedVersion', $version);

        return $resolved;
    }

    public function versionAt(LegalTax $tax, string $date): ?LegalTaxVersion
    {
        if (! $tax->relationLoaded('versions')) {
            // Cotisation construite en mémoire (simulation, tests) : pas de version.
            if (! $tax->exists) {
                return null;
            }
            $tax->load('versions');
        }

        return $tax->versions
            ->filter(fn (LegalTaxVersion $v) => $v->effective_from->toDateString() <= $date)
            ->sortByDesc(fn (LegalTaxVersion $v) => $v->effective_from->toDateString())
            ->first();
    }
}
