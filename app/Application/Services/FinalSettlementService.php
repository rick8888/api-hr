<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Platform\Models\CountryRuleSet;
use App\Application\Services\Payroll\PayrollFactsProvider;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\FinalSettlement;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Engines\Exceptions\PayrollException;
use App\Engines\FormulaEngine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Décompte final (solde de tout compte).
 *
 * Calcule, selon les règles de rupture du pays (database/data/termination-rules.json) :
 *  - l'indemnité compensatrice de préavis (préavis non exécuté),
 *  - l'indemnité compensatrice de congés non pris (types de congé encaissables),
 *  - l'indemnité de licenciement (formule pays, 0 si non légale),
 * avec possibilité de forcer chaque élément (convention collective, transaction).
 *
 * À la validation, chaque indemnité devient un élément variable (PayrollModifier)
 * sur la période de sortie : la paie du dernier mois applique alors cotisations et impôt.
 */
final class FinalSettlementService
{
    private const DEFAULT_WORKING_DAYS_PER_MONTH = 26;

    private const MODIFIER_LABELS = [
        'PREAVIS' => 'Indemnité compensatrice de préavis',
        'CONGES' => 'Indemnité compensatrice de congés payés',
        'LICENCIEMENT' => 'Indemnité de licenciement',
        'AUTRES' => 'Autres éléments du solde de tout compte',
    ];

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly LeaveBalanceService $leaveBalances,
        private readonly PayrollFactsProvider $facts,
        private readonly FormulaEngine $formula,
        private readonly CountryRuleSetService $countryRules,
    ) {}

    /**
     * Calcule le décompte sans rien enregistrer.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function compute(Employee $employee, array $input): array
    {
        $employee->loadMissing(['company.country', 'country']);
        $country = $employee->country ?? $employee->company->country;
        $terminationDate = Carbon::parse((string) $input['termination_date'])->startOfDay();
        $rules = $this->rulesFor((string) $country?->code, $terminationDate->toDateString());
        $warnings = [];
        $reason = (string) $input['reason'];
        $noticeWorked = (bool) ($input['notice_worked'] ?? false);

        if ($employee->hired_at !== null && $terminationDate->lt($employee->hired_at)) {
            throw new PayrollException('La date de sortie précède la date d\'embauche.');
        }

        $seniorityMonths = $employee->hired_at !== null
            ? (float) $employee->hired_at->diffInMonths($terminationDate)
            : 0.0;
        $seniorityYears = $employee->hired_at !== null
            ? round($employee->hired_at->diffInDays($terminationDate) / 365.25, 2)
            : 0.0;

        [$averageSalary, $salarySource, $salaryBreakdown] = $this->averageMonthlySalary($employee, $terminationDate);
        if ($salarySource === 'none') {
            $warnings[] = 'Aucun historique de paie ni structure salariale : salaire de référence nul.';
        }
        if ($salaryBreakdown['excluded_months'] !== []) {
            $warnings[] = 'Mois écartés du salaire de référence : '.implode(', ', array_map(
                fn (array $m) => $m['period'].' ('.$m['reason'].')',
                $salaryBreakdown['excluded_months'],
            )).'.';
        }

        $workingDaysPerMonth = (float) ($rules['working_days_per_month'] ?? self::DEFAULT_WORKING_DAYS_PER_MONTH);
        $dailyRate = $workingDaysPerMonth > 0 ? round($averageSalary / $workingDaysPerMonth, 4) : 0.0;

        $variables = [
            'SENIORITY_YEARS' => $seniorityYears,
            'SENIORITY_MONTHS' => $seniorityMonths,
            'AVG_MONTHLY_SALARY' => $averageSalary,
            'BASE_SALARY' => $averageSalary,
            'DAILY_RATE' => $dailyRate,
            'IS_EXECUTIVE' => (float) (bool) ($input['is_executive'] ?? false),
        ];

        if ($rules === null) {
            $warnings[] = "Aucune règle de rupture paramétrée pour le pays « {$country?->code} » : "
                .'préavis et indemnité de licenciement doivent être saisis manuellement.';
        }

        // Préavis
        $noticeDays = array_key_exists('notice_days', $input) && $input['notice_days'] !== null
            ? (float) $input['notice_days']
            : $this->evaluate($rules['notice_days_formula'] ?? null, $variables);
        $noticeDue = ! $noticeWorked
            && in_array($reason, (array) ($rules['notice_applies_to'] ?? [FinalSettlement::REASON_DISMISSAL]), true);
        $noticeIndemnity = $noticeDue ? round($noticeDays * $dailyRate, 2) : 0.0;

        // Congés non pris
        $leaveBreakdown = [];
        if (array_key_exists('leave_days', $input) && $input['leave_days'] !== null) {
            $leaveDays = (float) $input['leave_days'];
        } elseif (($rules['leave_indemnity'] ?? true) !== false) {
            $leaveBreakdown = $this->leaveBalances->encashableBalances($employee, (int) $terminationDate->year);
            $leaveDays = (float) array_sum(array_column($leaveBreakdown, 'available'));
        } else {
            $leaveDays = 0.0;
        }
        $leaveIndemnity = round($leaveDays * $dailyRate, 2);

        // Indemnité de licenciement
        if (array_key_exists('severance_amount', $input) && $input['severance_amount'] !== null) {
            $severance = round((float) $input['severance_amount'], 2);
        } elseif (in_array($reason, (array) ($rules['severance_applies_to'] ?? []), true)) {
            $severance = round($this->evaluate($rules['severance_formula'] ?? null, $variables), 2);
        } else {
            $severance = 0.0;
        }

        $other = round((float) ($input['other_amount'] ?? 0), 2);

        return [
            'employee_id' => $employee->id,
            'company_id' => $employee->company_id,
            'termination_date' => $terminationDate->toDateString(),
            'reason' => $reason,
            'notice_worked' => $noticeWorked,
            'payroll_period' => $terminationDate->format('Y-m'),
            'currency' => strtoupper((string) ($country?->currency ?? $employee->company->currency)),
            'seniority_years' => $seniorityYears,
            'average_monthly_salary' => round($averageSalary, 2),
            'daily_rate' => $dailyRate,
            'notice_days' => round($noticeDays, 2),
            'notice_indemnity' => $noticeIndemnity,
            'leave_days' => round($leaveDays, 2),
            'leave_indemnity' => $leaveIndemnity,
            'severance_indemnity' => $severance,
            'other_amount' => $other,
            'total_gross' => round($noticeIndemnity + $leaveIndemnity + $severance + $other, 2),
            'notes' => $input['notes'] ?? null,
            'details' => [
                'country_code' => $country?->code,
                'rules' => $rules,
                'salary_reference_source' => $salarySource,
                'salary_reference' => $salaryBreakdown,
                'working_days_per_month' => $workingDaysPerMonth,
                'notice_due' => $noticeDue,
                'leave_breakdown' => $leaveBreakdown,
                'variables' => $variables,
                'warnings' => $warnings,
            ],
        ];
    }

    /** @return Collection<int, FinalSettlement> */
    public function listForActor(User $actor, Employee $employee): Collection
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return FinalSettlement::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('termination_date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function previewForActor(User $actor, Employee $employee, array $input): array
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return $this->compute($employee, $input);
    }

    /** @param array<string, mixed> $input */
    public function createDraftForActor(User $actor, Employee $employee, array $input): FinalSettlement
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        $active = FinalSettlement::query()
            ->where('employee_id', $employee->id)
            ->where('status', FinalSettlement::STATUS_VALIDATED)
            ->exists();
        if ($active) {
            throw new PayrollException('Un décompte final validé existe déjà pour ce salarié : annulez-le avant d\'en créer un autre.');
        }

        return FinalSettlement::query()->create($this->compute($employee, $input) + [
            'status' => FinalSettlement::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);
    }

    public function validateForActor(User $actor, FinalSettlement $settlement): FinalSettlement
    {
        $this->assertOwns($actor, $settlement);

        if ($settlement->status !== FinalSettlement::STATUS_DRAFT) {
            throw new PayrollException('Seul un décompte en brouillon peut être validé.');
        }
        $this->assertPayrollOpen($settlement);

        return DB::transaction(function () use ($actor, $settlement) {
            $amounts = [
                'PREAVIS' => (float) $settlement->notice_indemnity,
                'CONGES' => (float) $settlement->leave_indemnity,
                'LICENCIEMENT' => (float) $settlement->severance_indemnity,
                'AUTRES' => (float) $settlement->other_amount,
            ];

            $modifierIds = [];
            foreach ($amounts as $key => $amount) {
                if ($amount <= 0) {
                    continue;
                }
                $modifier = PayrollModifier::query()->create([
                    'scope' => PayrollModifier::SCOPE_EMPLOYEE,
                    'company_id' => $settlement->company_id,
                    'employee_id' => $settlement->employee_id,
                    'code' => FinalSettlement::MODIFIER_PREFIX.$key,
                    'name' => self::MODIFIER_LABELS[$key],
                    'description' => "Décompte final #{$settlement->id} du {$settlement->termination_date->toDateString()}",
                    'target' => PayrollModifier::TARGET_GROSS,
                    'type' => PayrollModifier::TYPE_FIXED,
                    'value' => round($amount, 2),
                    'sign' => '+',
                    'period_from' => $settlement->payroll_period,
                    'period_to' => $settlement->payroll_period,
                    'is_active' => true,
                    'sequence' => 900,
                ]);
                $modifierIds[] = $modifier->id;
            }

            $details = $settlement->details ?? [];
            $details['payroll_modifier_ids'] = $modifierIds;

            $settlement->update([
                'status' => FinalSettlement::STATUS_VALIDATED,
                'validated_by' => $actor->id,
                'validated_at' => now(),
                'details' => $details,
            ]);

            return $settlement->refresh();
        });
    }

    public function cancelForActor(User $actor, FinalSettlement $settlement): FinalSettlement
    {
        $this->assertOwns($actor, $settlement);

        if ($settlement->status === FinalSettlement::STATUS_CANCELLED) {
            return $settlement;
        }

        if ($settlement->status === FinalSettlement::STATUS_VALIDATED) {
            $this->assertPayrollOpen($settlement);
        }

        return DB::transaction(function () use ($settlement) {
            $ids = (array) (($settlement->details ?? [])['payroll_modifier_ids'] ?? []);
            if ($ids !== []) {
                PayrollModifier::query()
                    ->whereIn('id', $ids)
                    ->where('employee_id', $settlement->employee_id)
                    ->delete();
            }

            $settlement->update(['status' => FinalSettlement::STATUS_CANCELLED]);

            return $settlement->refresh();
        });
    }

    /**
     * Règles de rupture du pays en vigueur à la date de sortie (version datée
     * de la plateforme, sinon database/data/termination-rules.json).
     *
     * @return array<string, mixed>|null
     */
    public function rulesFor(string $countryCode, ?string $date = null): ?array
    {
        $rules = $this->countryRules->effective(
            CountryRuleSet::KIND_TERMINATION,
            $countryCode,
            $date ?? now()->toDateString(),
        );

        return $rules[1] ?? null;
    }

    /**
     * Salaire mensuel de référence du décompte.
     *
     * - Historique : moyenne des bruts des 12 derniers mois validés/payés AVANT le
     *   mois de sortie (le bulletin de sortie porte déjà les indemnités), en
     *   écartant les mois incomplets (jours payés < jours ouvrés : entrée en cours
     *   de mois, absences, pointage manquant) qui ne reflètent pas la rémunération
     *   normale. Les rubriques STC_ éventuelles sont retirées du brut.
     * - Contrat : salaire de base de la structure active, converti en devise fiscale.
     * - On retient le plus favorable au salarié : un historique ancien (avant
     *   augmentation, ou en CDF dévalué) ne doit pas minorer le préavis.
     *
     * @return array{0: float, 1: string, 2: array<string, mixed>}
     */
    private function averageMonthlySalary(Employee $employee, Carbon $terminationDate): array
    {
        $exitPeriod = $terminationDate->format('Y-m');
        $payrolls = Payroll::query()
            ->with('lines')
            ->where('employee_id', $employee->id)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->where('period', '<', $exitPeriod)
            ->orderByDesc('period')
            ->limit(12)
            ->get();

        $included = [];
        $excluded = [];
        foreach ($payrolls as $payroll) {
            $variables = (array) (($payroll->snapshot ?? [])['variables'] ?? []);
            $payable = isset($variables['PAYABLE_DAYS']) ? (float) $variables['PAYABLE_DAYS'] : null;
            $working = isset($variables['WORKING_DAYS']) ? (float) $variables['WORKING_DAYS'] : null;
            if ($payable !== null && $working !== null && $working > 0 && $payable + 0.001 < $working) {
                $excluded[] = ['period' => $payroll->period, 'reason' => sprintf('mois incomplet (%s / %s j payés)', $payable + 0, $working + 0)];

                continue;
            }

            $settlementPart = (float) $payroll->lines
                ->filter(fn ($line) => str_starts_with((string) $line->code, FinalSettlement::MODIFIER_PREFIX))
                ->sum('amount');
            $gross = (float) $payroll->gross - $settlementPart;
            if ($gross <= 0) {
                $excluded[] = ['period' => $payroll->period, 'reason' => 'brut nul'];

                continue;
            }
            $included[$payroll->period] = $gross;
        }

        $historyAverage = $included === [] ? 0.0 : round(array_sum($included) / count($included), 2);
        $contractMonthly = $this->contractMonthlySalary($employee, $terminationDate);

        $breakdown = [
            'history_average' => $historyAverage,
            'history_months' => array_keys($included),
            'excluded_months' => $excluded,
            'contract_monthly' => $contractMonthly,
        ];

        if ($historyAverage <= 0 && $contractMonthly <= 0) {
            return [0.0, 'none', $breakdown];
        }

        return $historyAverage >= $contractMonthly
            ? [$historyAverage, 'payroll_history', $breakdown]
            : [$contractMonthly, 'contract_base', $breakdown];
    }

    private function contractMonthlySalary(Employee $employee, Carbon $terminationDate): float
    {
        $structure = EmployeeSalaryStructure::query()
            ->where('employee_id', $employee->id)
            ->where('status', EmployeeSalaryStructure::STATUS_ACTIVE)
            ->where('effective_from', '<=', $terminationDate->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        $base = $structure !== null ? (float) $structure->base_salary : (float) $employee->base_salary;
        if ($base <= 0) {
            return 0.0;
        }

        $country = $employee->country ?? $employee->company->country;
        $from = (string) ($structure?->currency ?? $employee->currency ?? $employee->company->currency ?? $country->currency);
        $rate = $this->facts->exchangeRate($from, (string) ($country->currency ?: $from), $terminationDate->toDateString(), (int) $employee->company_id);

        return round($base * $rate, 2);
    }

    /** @param array<string, float> $variables */
    private function evaluate(?string $expression, array $variables): float
    {
        if ($expression === null || trim($expression) === '') {
            return 0.0;
        }

        return max(0.0, $this->formula->evaluate($expression, $variables));
    }

    private function assertOwns(User $actor, FinalSettlement $settlement): void
    {
        $this->scope->ensureOwnsCompany($actor, $settlement->company_id);
    }

    private function assertPayrollOpen(FinalSettlement $settlement): void
    {
        $payroll = Payroll::query()
            ->where('employee_id', $settlement->employee_id)
            ->where('period', $settlement->payroll_period)
            ->first();

        if ($payroll !== null && $payroll->isLocked()) {
            throw new PayrollException(
                "La paie {$settlement->payroll_period} de ce salarié est déjà validée ou payée : "
                .'rouvrez-la avant de modifier le décompte final.'
            );
        }
    }
}
