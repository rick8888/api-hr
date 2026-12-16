<?php

declare(strict_types=1);

namespace App\Application\Services\Tax;

use App\Application\Services\AuditLogger;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Tax\Models\LegalTax;
use App\Domain\Tax\Models\LegalTaxVersion;
use App\Engines\Exceptions\FormulaException;
use App\Engines\Exceptions\PayrollException;
use App\Engines\FormulaEngine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Versions datées d'une cotisation (3.2) : un nouveau taux, plafond ou barème
 * s'applique à partir d'un mois, sans réécrire les paies des mois précédents.
 */
final class LegalTaxVersionService
{
    public function __construct(
        private readonly LegalTaxVersionResolver $resolver,
        private readonly FormulaEngine $formulas,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function history(LegalTax $tax): array
    {
        $tax->load(['brackets', 'versions.author:id,name']);
        $today = now()->toDateString();
        $current = $this->resolver->versionAt($tax, $today);

        return [
            'tax' => [
                'id' => $tax->id,
                'code' => $tax->code,
                'name' => $tax->name,
                'type' => $tax->type,
                'description' => $tax->description,
            ],
            'initial' => $this->values($tax, $tax->brackets->map(fn ($b) => [
                'min_amount' => (float) $b->min_amount,
                'max_amount' => $b->max_amount !== null ? (float) $b->max_amount : null,
                'rate' => (float) $b->rate,
                'fixed_deduction' => (float) $b->fixed_deduction,
            ])->values()->all()) + ['is_current' => $current === null],
            'versions' => $tax->versions
                ->sortByDesc(fn (LegalTaxVersion $v) => $v->effective_from->toDateString())
                ->map(fn (LegalTaxVersion $v) => $this->values($v, $v->brackets ?? []) + [
                    'id' => $v->id,
                    'effective_from' => $v->effective_from->toDateString(),
                    'legal_reference' => $v->legal_reference,
                    'note' => $v->note,
                    'created_by' => $v->author?->name,
                    'created_at' => $v->created_at?->toIso8601String(),
                    'is_current' => $current?->id === $v->id,
                    'is_future' => $v->effective_from->toDateString() > $today,
                    'locked' => $this->lockedPayrolls($tax, $v->effective_from->toDateString()) > 0,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{version: LegalTaxVersion, locked_payrolls: int}
     */
    public function create(User $actor, LegalTax $tax, array $data): array
    {
        $from = (string) $data['effective_from'];
        if ($tax->versions()->whereDate('effective_from', $from)->exists()) {
            throw new PayrollException("Une version commence déjà le {$from} : supprimez-la ou choisissez un autre mois.");
        }
        $brackets = $this->brackets($tax, $data['brackets'] ?? []);
        foreach (['formula', 'employer_formula', 'applies_if'] as $field) {
            $expression = trim((string) ($data[$field] ?? ''));
            if ($expression !== '' && ! $this->isValidFormula($expression)) {
                throw new PayrollException("Formule invalide ({$field}) : {$expression}");
            }
        }

        $version = DB::transaction(function () use ($actor, $tax, $data, $from, $brackets) {
            $version = $tax->versions()->create([
                'effective_from' => $from,
                'employer_rate' => (float) ($data['employer_rate'] ?? 0),
                'employee_rate' => (float) ($data['employee_rate'] ?? 0),
                'ceiling' => $data['ceiling'] ?? null,
                'floor' => $data['floor'] ?? null,
                'formula' => $this->blankToNull($data['formula'] ?? null),
                'employer_formula' => $this->blankToNull($data['employer_formula'] ?? null),
                'applies_if' => $this->blankToNull($data['applies_if'] ?? null),
                'brackets' => $brackets,
                'legal_reference' => $this->blankToNull($data['legal_reference'] ?? null),
                'note' => $this->blankToNull($data['note'] ?? null),
                'created_by' => $actor->id,
            ]);
            $this->audit->log('legal_tax.version_created', $tax, [
                'code' => $tax->code,
                'effective_from' => $from,
                'values' => $version->only([...LegalTaxVersion::CALCULATION_FIELDS, 'brackets', 'legal_reference']),
            ], 'legal_tax.version', $actor->id);

            return $version;
        });

        // Paies déjà validées concernées : elles ne sont pas recalculées automatiquement.
        return ['version' => $version, 'locked_payrolls' => $this->lockedPayrolls($tax, $from)];
    }

    public function delete(User $actor, LegalTaxVersion $version): void
    {
        $tax = $version->legalTax;
        $from = $version->effective_from->toDateString();
        $locked = $this->lockedPayrolls($tax, $from);
        if ($locked > 0) {
            throw new PayrollException(
                "Version déjà utilisée par {$locked} bulletin(s) validé(s) ou payé(s) : créez plutôt une nouvelle version."
            );
        }

        DB::transaction(function () use ($actor, $version, $tax, $from) {
            $version->delete();
            $this->audit->log('legal_tax.version_deleted', $tax, [
                'code' => $tax->code,
                'effective_from' => $from,
            ], 'legal_tax.version', $actor->id);
        });
    }

    /** Bulletins validés ou payés du pays dont le mois se termine à partir de cette date. */
    private function lockedPayrolls(LegalTax $tax, string $from): int
    {
        return Payroll::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('country_id', $tax->country_id)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->whereDate('period_end', '>=', $from)
            ->count();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function brackets(LegalTax $tax, array $rows): array
    {
        if ($tax->isProgressive() && $rows === []) {
            throw new PayrollException('Un impôt progressif doit avoir au moins une tranche.');
        }
        usort($rows, fn (array $a, array $b) => (float) $a['min_amount'] <=> (float) $b['min_amount']);
        $previousMax = null;
        $result = [];
        foreach (array_values($rows) as $i => $row) {
            $min = (float) $row['min_amount'];
            $max = isset($row['max_amount']) && $row['max_amount'] !== '' ? (float) $row['max_amount'] : null;
            if ($max !== null && $max <= $min) {
                throw new PayrollException('Tranche '.($i + 1).' : le maximum doit dépasser le minimum.');
            }
            if ($i > 0 && $previousMax === null) {
                throw new PayrollException('Seule la dernière tranche peut être sans maximum.');
            }
            $previousMax = $max;
            $result[] = [
                'min_amount' => $min,
                'max_amount' => $max,
                'rate' => (float) $row['rate'],
                'fixed_deduction' => (float) ($row['fixed_deduction'] ?? 0),
                'sequence' => $i + 1,
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $brackets
     * @return array<string, mixed>
     */
    private function values(LegalTax|LegalTaxVersion $source, array $brackets): array
    {
        return [
            'employer_rate' => (float) $source->employer_rate,
            'employee_rate' => (float) $source->employee_rate,
            'ceiling' => $source->ceiling !== null ? (float) $source->ceiling : null,
            'floor' => $source->floor !== null ? (float) $source->floor : null,
            'formula' => $source->formula,
            'employer_formula' => $source->employer_formula,
            'applies_if' => $source->applies_if,
            'brackets' => $brackets,
        ];
    }

    /** Formule complète (opérandes et parenthèses), variables non renseignées comptées à 0. */
    private function isValidFormula(string $expression): bool
    {
        if (! $this->formulas->isValid($expression)) {
            return false;
        }
        try {
            $this->formulas->evaluate($expression);
        } catch (FormulaException) {
            return false;
        } catch (\Throwable) {
            // Division par zéro avec des variables à 0 : la syntaxe est correcte.
        }

        return true;
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
