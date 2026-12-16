<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Engines\Exceptions\PayrollException;
use App\Engines\PayrollEngine;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Simulateur brut ↔ net sur hypothèse (embauche, négociation salariale).
 *
 * Le calcul passe par le vrai moteur de paie, avec la configuration réelle de
 * la société (rubriques, cotisations, barème IPR, éléments variables globaux,
 * taux de change) : un salarié fictif et sa structure sont créés dans une
 * transaction systématiquement annulée, rien n'est jamais enregistré.
 *
 *  - brut → net : le salaire de base saisi donne net, charges et coût employeur ;
 *  - net → brut : recherche du salaire de base qui produit le net visé (dans la
 *    devise du contrat), par itérations sécantes sur le moteur.
 */
final class PayrollSimulationService
{
    public const MODE_GROSS_TO_NET = 'gross_to_net';
    public const MODE_NET_TO_GROSS = 'net_to_gross';

    private const MAX_ITERATIONS = 40;
    private const TOLERANCE = 0.01;

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollEngine $engine,
    ) {}

    /**
     * @return list<array{id: int, code: string, name: string, calculation_type: ?string, default_value: float, is_taxable: bool}>
     */
    public function componentsForActor(User $actor, ?int $requestedCompanyId): array
    {
        $company = $this->company($actor, $requestedCompanyId);

        return SalaryComponent::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->where('is_statutory', false)
            ->orderBy('sequence')
            ->get()
            ->map(fn (SalaryComponent $c) => [
                'id' => (int) $c->id,
                'code' => (string) $c->code,
                'name' => (string) $c->name,
                'calculation_type' => $c->calculation_type,
                'default_value' => (float) $c->default_value,
                'is_taxable' => (bool) $c->is_taxable,
            ])
            ->values()
            ->all();
    }

    /**
     * @param array{
     *     mode: string,
     *     amount: float,
     *     currency?: ?string,
     *     period?: ?string,
     *     dependents?: int,
     *     is_expatriate?: bool,
     *     seniority_years?: float,
     *     components?: list<array{id: int, amount?: ?float, rate?: ?float}>
     * } $input
     * @return array<string, mixed>
     */
    public function simulateForActor(User $actor, ?int $requestedCompanyId, array $input): array
    {
        $company = $this->company($actor, $requestedCompanyId);
        $period = $input['period'] ?? now()->format('Y-m');
        $currency = strtoupper((string) ($input['currency'] ?? $company->currency ?? $company->country?->currency));
        $amount = (float) $input['amount'];
        if ($amount <= 0) {
            throw new PayrollException('Le montant à simuler doit être positif.');
        }

        DB::beginTransaction();
        try {
            [$employee, $structure] = $this->sandbox($company, $period, $currency, $input);

            if (($input['mode'] ?? self::MODE_GROSS_TO_NET) === self::MODE_NET_TO_GROSS) {
                [$result, $iterations] = $this->solveForNet($employee, $structure, $period, $amount);
            } else {
                $structure->update(['base_salary' => round($amount, 2)]);
                $result = $this->engine->run($employee->fresh(), $period, true);
                $iterations = 1;
            }
            $base = (float) $structure->fresh()->base_salary;
        } finally {
            DB::rollBack();
        }

        $summary = $result->summary();
        $rate = $result->exchangeRate > 0 ? $result->exchangeRate : 1.0;
        $employerCost = round($result->gross + $result->totalEmployerCharges, 2);

        return [
            'mode' => $input['mode'] ?? self::MODE_GROSS_TO_NET,
            'period' => $period,
            'contract_currency' => $currency,
            'fiscal_currency' => $result->currency,
            'exchange_rate' => $rate,
            'base_salary' => round($base, 2),
            'net_payment' => round($result->netPayment, 2),
            'employer_cost' => $employerCost,
            'employer_cost_contract' => round($employerCost / $rate, 2),
            'gross_contract' => round($result->gross / $rate, 2),
            'iterations' => $iterations,
            'summary' => $summary,
            'lines' => array_map(fn ($l) => $l->toArray(), $result->lines),
            'notes' => [
                __('Simulation indicative sur un mois complet, avec la configuration de paie actuelle de la société.'),
                __('Paramètres légaux RDC [À VALIDER] : barème IPR, CNSS, INPP, ONEM, IERE.'),
            ],
        ];
    }

    /**
     * Simulation au format PDF, à remettre à un candidat. Le calcul est refait
     * côté serveur ; le coût employeur n'y figure que sur demande.
     *
     * @param array<string, mixed> $input
     */
    public function pdfForActor(User $actor, ?int $requestedCompanyId, array $input): Response
    {
        $data = $this->documentForActor($actor, $requestedCompanyId, $input);

        return Pdf::loadView('payroll.simulation', ['s' => $data])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->download($data['filename'].'.pdf');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function documentForActor(User $actor, ?int $requestedCompanyId, array $input): array
    {
        $company = $this->company($actor, $requestedCompanyId);
        $result = $this->simulateForActor($actor, $requestedCompanyId, $input);
        $candidate = trim((string) ($input['candidate_name'] ?? ''));

        return $result + [
            'company' => [
                'name' => (string) ($company->legal_name ?: $company->name),
                'address' => (string) ($company->address ?? ''),
            ],
            'candidate_name' => $candidate,
            'job_title' => trim((string) ($input['job_title'] ?? '')),
            'dependents' => (int) ($input['dependents'] ?? 0),
            'seniority_years' => (float) ($input['seniority_years'] ?? 0),
            'is_expatriate' => (bool) ($input['is_expatriate'] ?? false),
            'show_employer_cost' => (bool) ($input['show_employer_cost'] ?? false),
            'period_label' => Carbon::createFromFormat('Y-m-d', $result['period'].'-01')->locale(app()->getLocale())->translatedFormat('F Y'),
            'issued_at' => now()->format('d/m/Y'),
            'filename' => rtrim('simulation-salaire-'.Str::slug($candidate), '-').'-'.$result['period'],
        ];
    }

    /**
     * Recherche du salaire de base donnant le net visé (devise du contrat).
     *
     * @return array{0: \App\Application\DTO\Payroll\PayrollResult, 1: int}
     */
    private function solveForNet(Employee $employee, EmployeeSalaryStructure $structure, string $period, float $targetNet): array
    {
        $run = function (float $base) use ($employee, $structure, $period) {
            $structure->update(['base_salary' => round($base, 2)]);

            return $this->engine->run($employee->fresh(), $period, true);
        };

        $x0 = $targetNet;
        $r0 = $run($x0);
        $f0 = $r0->netPayment - $targetNet;
        if (abs($f0) <= self::TOLERANCE) {
            return [$r0, 1];
        }
        $x1 = $targetNet * 1.5;
        $best = [$r0, abs($f0), $x0];

        for ($i = 2; $i <= self::MAX_ITERATIONS; $i++) {
            $r1 = $run($x1);
            $f1 = $r1->netPayment - $targetNet;
            if (abs($f1) < $best[1]) {
                $best = [$r1, abs($f1), $x1];
            }
            if (abs($f1) <= self::TOLERANCE) {
                return [$r1, $i];
            }
            $slope = ($f1 - $f0) / (($x1 - $x0) ?: 1.0);
            if ($slope <= 0.0) {
                // Barème non monotone sur ce palier : repli par dichotomie simple.
                $slope = 0.5;
            }
            [$x0, $f0] = [$x1, $f1];
            $x1 = max(0.01, $x1 - $f1 / $slope);
        }

        if ($best[1] > 1.0) {
            throw new PayrollException('Impossible d\'atteindre le net visé avec la configuration actuelle (écart '.round($best[1], 2).').');
        }

        // Écart résiduel d'arrondi (< 1 unité) : on retient le meilleur essai.
        $structure->update(['base_salary' => round($best[2], 2)]);

        return [$best[0], self::MAX_ITERATIONS];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: Employee, 1: EmployeeSalaryStructure}
     */
    private function sandbox(Company $company, string $period, string $currency, array $input): array
    {
        $periodStart = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();
        $hiredAt = $periodStart->copy()->subMonths((int) round(((float) ($input['seniority_years'] ?? 0)) * 12));

        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'country_id' => $company->country_id,
            'matricule' => 'SIMULATION-'.bin2hex(random_bytes(4)),
            'first_name' => 'Simulation',
            'last_name' => 'Simulation',
            'hired_at' => $hiredAt->toDateString(),
            'currency' => $currency,
            'is_expatriate' => (bool) ($input['is_expatriate'] ?? false),
        ]);

        $structure = EmployeeSalaryStructure::query()->create([
            'employee_id' => $employee->id,
            'name' => 'Simulation',
            'base_salary' => 0,
            'currency' => $currency,
            'effective_from' => $hiredAt->toDateString(),
            'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
        ]);

        $allowed = SalaryComponent::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->pluck('id')
            ->all();
        foreach ((array) ($input['components'] ?? []) as $i => $component) {
            $id = (int) ($component['id'] ?? 0);
            if (! in_array($id, $allowed, true)) {
                throw new PayrollException("Rubrique #{$id} inconnue pour cette société.");
            }
            $structure->lines()->create([
                'salary_component_id' => $id,
                'amount_override' => isset($component['amount']) ? (float) $component['amount'] : null,
                'rate_override' => isset($component['rate']) ? (float) $component['rate'] : null,
                'sequence' => $i,
                'is_active' => true,
            ]);
        }

        for ($d = 0; $d < (int) ($input['dependents'] ?? 0); $d++) {
            EmployeeDependent::query()->create([
                'company_id' => $company->id,
                'employee_id' => $employee->id,
                'relationship' => EmployeeDependent::RELATIONSHIP_CHILD,
                'first_name' => 'Enfant '.($d + 1),
                'last_name' => 'Simulation',
                'is_tax_dependent' => true,
            ]);
        }

        return [$employee, $structure];
    }

    private function company(User $actor, ?int $requestedCompanyId): Company
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id).');
        }

        return Company::query()->with('country')->findOrFail($companyId);
    }
}
