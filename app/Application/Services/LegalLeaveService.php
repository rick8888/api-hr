<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveBalanceAdjustment;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Platform\Models\CountryRuleSet;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Congés légaux du pays (3.2) : calcule le droit annuel de chaque salarié selon
 * les règles du pays (jours par mois de service, jeunes travailleurs, ancienneté)
 * et l'applique aux soldes de l'année. Un solde n'est jamais baissé : un droit
 * supérieur (convention, contrat) est conservé.
 *
 * Deux modes par société (settings.leave.legal_accrual) :
 *  - « annual » : le droit de l'année est crédité en une fois (bouton « Appliquer ») ;
 *  - « monthly » : chaque mois entier de service crédite rate + ancienneté / 12
 *    (commande quotidienne hr:accrue-legal-leave, rattrapage des mois manquants).
 */
final class LegalLeaveService
{
    public function __construct(
        private readonly CountryRuleSetService $countryRules,
        private readonly AuditLogger $audit,
    ) {}

    public const MODE_ANNUAL = 'annual';

    public const MODE_MONTHLY = 'monthly';

    public const ADJUSTMENT_ANNUAL = 'legal_entitlement';

    public const ADJUSTMENT_MONTHLY = 'legal_accrual';

    public function mode(Company $company): string
    {
        return (($company->settings ?? [])['leave']['legal_accrual'] ?? null) === self::MODE_MONTHLY
            ? self::MODE_MONTHLY
            : self::MODE_ANNUAL;
    }

    /**
     * Change le mode d'acquisition ; en mensuel, crédite tout de suite les mois écoulés.
     *
     * @return array<string, mixed>
     */
    public function setMode(User $actor, string $mode, int $year): array
    {
        [$company] = $this->context($actor, $year);
        $settings = $company->settings ?? [];
        $settings['leave'] = array_merge((array) ($settings['leave'] ?? []), ['legal_accrual' => $mode]);
        $company->forceFill(['settings' => $settings])->save();
        $this->audit->log('leave.legal_accrual_mode', $company, ['mode' => $mode], 'leave', $actor->id);

        $credited = $mode === self::MODE_MONTHLY ? $this->accrueCompany($company, CarbonImmutable::today(), $actor->id) : 0;

        return ['credited' => $credited, 'preview' => $this->preview($actor, $year)];
    }

    /** Sociétés en acquisition mensuelle : crédite les mois entiers écoulés de l'année. */
    public function accrueAll(CarbonImmutable $asOf): int
    {
        $credited = 0;
        Company::query()->with('country')->whereNotNull('settings')->each(function (Company $company) use ($asOf, &$credited) {
            if ($this->mode($company) === self::MODE_MONTHLY) {
                $credited += $this->accrueCompany($company, $asOf);
            }
        });

        return $credited;
    }

    /**
     * Crédite chaque mois entier de service, de janvier au dernier mois achevé, une seule fois.
     * Une année déjà créditée en une fois (mode annuel) n'est pas recréditée.
     */
    public function accrueCompany(Company $company, CarbonImmutable $asOf, ?int $actorId = null): int
    {
        $last = $asOf->startOfMonth()->subMonth();
        $year = $last->year;
        $code = (string) $company->country?->code;
        $credited = 0;

        foreach ($this->employees($company->id, $year) as $employee) {
            $cumulative = 0.0;
            $creditedDays = 0.0;
            for ($month = 1; $month <= $last->month; $month++) {
                $start = CarbonImmutable::create($year, $month, 1);
                $rules = $this->countryRules->effective(CountryRuleSet::KIND_LEAVE, $code, $start->toDateString())[1] ?? null;
                if ($rules === null || ! $this->servedFullMonth($employee, $start)) {
                    continue;
                }
                $annual = $rules['annual'];
                $type = $this->leaveType($company->id, (string) $annual['code']) ?? $this->createType($company->id, $annual, true, (string) $code);
                if ($this->alreadyCreditedForYear($employee->id, $type->id, $year)) {
                    break;
                }
                // Cumul exact : 12 mois donnent exactement le droit annuel, sans écart d'arrondi.
                $entitlement = $this->annualEntitlement($employee, $year, $annual);
                $seniority = $this->seniorityDays($employee, $start->endOfMonth(), $annual);
                $cumulative += $entitlement['rate'] + $seniority / 12;
                $credit = round(round($cumulative, 2) - $creditedDays, 2);
                $creditedDays = round($cumulative, 2);
                $period = $start->format('Y-m');

                if ($this->hasMonthlyCredit($employee->id, $type->id, $period)) {
                    continue;
                }
                DB::transaction(function () use ($company, $employee, $type, $year, $period, $credit, $entitlement, $seniority, $actorId) {
                    $balance = LeaveBalance::query()->firstOrCreate(
                        ['company_id' => $company->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
                        ['entitled' => 0, 'carried_forward' => 0, 'additional' => 0],
                    );
                    $before = (float) $balance->entitled;
                    $balance->update(['entitled' => round($before + $credit, 2)]);
                    LeaveBalanceAdjustment::query()->create([
                        'leave_balance_id' => $balance->id,
                        'company_id' => $company->id,
                        'employee_id' => $employee->id,
                        'leave_type_id' => $type->id,
                        'adjusted_by' => $actorId,
                        'year' => $year,
                        'period' => $period,
                        'type' => self::ADJUSTMENT_MONTHLY,
                        'days' => $credit,
                        'balance_before' => $before,
                        'balance_after' => round($before + $credit, 2),
                        'reason' => "Acquisition légale {$period} : {$entitlement['rate']} j".($seniority > 0 ? " + {$seniority} j d'ancienneté / 12" : ''),
                    ]);
                });
                $credited++;
            }
        }

        return $credited;
    }

    private function servedFullMonth(Employee $employee, CarbonImmutable $monthStart): bool
    {
        $hiredOk = $employee->hired_at === null || CarbonImmutable::parse($employee->hired_at)->lessThanOrEqualTo($monthStart);
        $notLeft = $employee->terminated_at === null
            || CarbonImmutable::parse($employee->terminated_at)->greaterThanOrEqualTo($monthStart->endOfMonth()->startOfDay());

        return $hiredOk && $notLeft;
    }

    /** @param array<string, mixed> $annual */
    private function seniorityDays(Employee $employee, CarbonImmutable $at, array $annual): float
    {
        $every = (int) $annual['seniority_every_years'];
        if ($every <= 0 || $employee->hired_at === null) {
            return 0.0;
        }
        $years = (int) floor(CarbonImmutable::parse($employee->hired_at)->diffInYears($at->addDay()->startOfDay()));

        return intdiv(max(0, $years), $every) * (float) $annual['seniority_extra_days'];
    }

    private function alreadyCreditedForYear(int $employeeId, int $typeId, int $year): bool
    {
        return LeaveBalanceAdjustment::query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('year', $year)
            ->where('type', self::ADJUSTMENT_ANNUAL)
            ->exists();
    }

    private function hasMonthlyCredit(int $employeeId, int $typeId, string $period): bool
    {
        return LeaveBalanceAdjustment::query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('type', self::ADJUSTMENT_MONTHLY)
            ->where('period', $period)
            ->exists();
    }

    /** @param array<string, mixed> $definition */
    private function createType(int $companyId, array $definition, bool $isAnnual, string $countryCode): LeaveType
    {
        return LeaveType::query()->create([
            'company_id' => $companyId,
            'code' => $definition['code'],
            'name' => $definition['name'],
            'description' => "Congé légal ({$countryCode})",
            'proof_required' => (bool) ($definition['proof_required'] ?? false),
            'enable_automatic_accrual' => false,
            'accrual_rate' => $isAnnual ? (float) $definition['days_per_month'] : 0,
            'allow_carry_forward' => $isAnnual && (bool) $definition['allow_carry_forward'],
            'allow_encashment' => $isAnnual && (bool) $definition['allow_encashment'],
            'is_active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    public function preview(User $actor, int $year): array
    {
        [$company, $rules] = $this->context($actor, $year);
        $mode = $this->mode($company);
        $annual = $rules['annual'];
        $type = $this->leaveType($company->id, (string) $annual['code']);
        $balances = $type === null ? collect() : LeaveBalance::query()
            ->where('company_id', $company->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->get()
            ->keyBy('employee_id');

        $accrued = $type === null ? collect() : LeaveBalanceAdjustment::query()
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->where('type', self::ADJUSTMENT_MONTHLY)
            ->selectRaw('employee_id, SUM(days) as days')
            ->groupBy('employee_id')
            ->pluck('days', 'employee_id');

        $rows = $this->employees($company->id, $year)->map(function (Employee $employee) use ($annual, $year, $balances, $mode, $accrued) {
            $legal = $this->annualEntitlement($employee, $year, $annual);
            $current = $balances->get($employee->id)?->entitled;
            $status = match (true) {
                $mode === self::MODE_MONTHLY => 'monthly',
                $current === null || (float) $current < $legal['days'] => 'raise',
                abs((float) $current - $legal['days']) < 0.001 => 'ok',
                default => 'above',
            };

            return [
                'employee_id' => $employee->id,
                'matricule' => $employee->matricule,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'hired_at' => $employee->hired_at?->toDateString(),
                'current' => $current !== null ? (float) $current : null,
                'status' => $status,
                'accrued' => round((float) ($accrued[$employee->id] ?? 0), 2),
            ] + $legal;
        })->values();

        $existingCodes = LeaveType::query()->where('company_id', $company->id)->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $missingTypes = collect([$annual, ...$rules['other_types']])
            ->reject(fn (array $t) => in_array(strtoupper((string) $t['code']), $existingCodes, true))
            ->map(fn (array $t) => ['code' => $t['code'], 'name' => $t['name']])
            ->values()
            ->all();

        return [
            'year' => $year,
            'mode' => $mode,
            'country_code' => $company->country?->code,
            'description' => $rules['description'] ?? null,
            'annual' => $annual,
            'missing_types' => $missingTypes,
            'rows' => $rows->all(),
            'to_raise' => $rows->where('status', 'raise')->count(),
        ];
    }

    /**
     * Crée les types de congés légaux manquants et relève au minimum légal les soldes inférieurs.
     *
     * @return array<string, mixed>
     */
    public function apply(User $actor, int $year): array
    {
        $preview = $this->preview($actor, $year);
        $companyId = (int) $actor->company_id;
        $annual = $preview['annual'];
        [, $rules] = $this->context($actor, $year);

        $created = DB::transaction(function () use ($actor, $companyId, $year, $annual, $rules, $preview) {
            $created = [];
            foreach ($preview['missing_types'] as $missing) {
                $isAnnual = $missing['code'] === $annual['code'];
                $definition = $isAnnual ? $annual : collect($rules['other_types'])->firstWhere('code', $missing['code']);
                $created[] = $this->createType($companyId, $definition, $isAnnual, (string) $preview['country_code'])->code;
            }

            $type = $this->leaveType($companyId, (string) $annual['code']);
            $raised = 0;
            foreach ($preview['rows'] as $row) {
                if ($row['status'] !== 'raise') {
                    continue;
                }
                $before = (float) ($row['current'] ?? 0);
                $balance = LeaveBalance::query()->updateOrCreate(
                    ['company_id' => $companyId, 'employee_id' => $row['employee_id'], 'leave_type_id' => $type->id, 'year' => $year],
                    ['entitled' => $row['days']],
                );
                LeaveBalanceAdjustment::query()->create([
                    'leave_balance_id' => $balance->id,
                    'company_id' => $companyId,
                    'employee_id' => $row['employee_id'],
                    'leave_type_id' => $type->id,
                    'adjusted_by' => $actor->id,
                    'year' => $year,
                    'type' => self::ADJUSTMENT_ANNUAL,
                    'days' => $row['days'] - $before,
                    'balance_before' => $before,
                    'balance_after' => $row['days'],
                    'reason' => "Droit légal {$preview['country_code']} {$year} : {$row['months']} mois × {$row['rate']} j + {$row['seniority_days']} j d'ancienneté",
                ]);
                $raised++;
            }

            $this->audit->log('leave_balance.legal_applied', $type, [
                'year' => $year,
                'raised' => $raised,
                'created_types' => $created,
            ], 'leave', $actor->id);

            return ['created_types' => $created, 'raised' => $raised];
        });

        $company = Company::query()->with('country')->findOrFail($companyId);
        $created['credited'] = $this->mode($company) === self::MODE_MONTHLY
            ? $this->accrueCompany($company, CarbonImmutable::today(), $actor->id)
            : 0;

        return $created + ['preview' => $this->preview($actor, $year)];
    }

    /**
     * Droit annuel : mois entiers de service dans l'année (prorata à l'embauche ou à la sortie)
     * × jours par mois, plus la majoration d'ancienneté atteinte en fin d'année.
     *
     * @param  array<string, mixed>  $annual
     * @return array{days: float, months: int, rate: float, minor: bool, seniority_years: int, seniority_days: float}
     */
    public function annualEntitlement(Employee $employee, int $year, array $annual): array
    {
        $yearStart = CarbonImmutable::create($year, 1, 1);
        $yearEnd = $yearStart->endOfYear()->startOfDay();
        $hired = $employee->hired_at ? CarbonImmutable::parse($employee->hired_at) : $yearStart;
        $start = $hired->greaterThan($yearStart) ? $hired : $yearStart;
        $end = $employee->terminated_at && CarbonImmutable::parse($employee->terminated_at)->lessThan($yearEnd)
            ? CarbonImmutable::parse($employee->terminated_at)
            : $yearEnd;
        $months = $end->lessThan($start) ? 0 : min(12, (int) floor($start->diffInMonths($end->addDay())));

        $minor = $employee->date_of_birth !== null
            && (int) $annual['minor_age'] > 0
            && CarbonImmutable::parse($employee->date_of_birth)->diffInYears($yearStart) < (int) $annual['minor_age'];
        $rate = (float) ($minor ? $annual['minor_days_per_month'] : $annual['days_per_month']);

        $seniorityYears = $hired->greaterThan($end) ? 0 : (int) floor($hired->diffInYears($end->addDay()));
        $every = (int) $annual['seniority_every_years'];
        $seniorityDays = $every > 0 ? intdiv($seniorityYears, $every) * (float) $annual['seniority_extra_days'] : 0.0;

        return [
            'days' => round($months * $rate + ($months > 0 ? $seniorityDays : 0), 2),
            'months' => $months,
            'rate' => $rate,
            'minor' => $minor,
            'seniority_years' => $seniorityYears,
            'seniority_days' => $months > 0 ? $seniorityDays : 0.0,
        ];
    }

    /** @return array{0: Company, 1: array<string, mixed>} */
    private function context(User $actor, int $year): array
    {
        if ($actor->company_id === null || ! in_array($actor->role, ['tenant', 'admin'], true)) {
            throw new AuthorizationException('Réservé aux administrateurs de la société.');
        }
        $company = Company::query()->with('country')->findOrFail($actor->company_id);
        $code = (string) $company->country?->code;
        $rules = $this->countryRules->effective(CountryRuleSet::KIND_LEAVE, $code, "{$year}-01-01")[1] ?? null;
        if ($rules === null) {
            throw new PayrollException("Aucune règle de congés légaux pour le pays « {$code} ».");
        }

        return [$company, $rules];
    }

    private function leaveType(int $companyId, string $code): ?LeaveType
    {
        return LeaveType::query()->where('company_id', $companyId)->whereRaw('UPPER(code) = ?', [strtoupper($code)])->first();
    }

    /** @return \Illuminate\Support\Collection<int, Employee> */
    private function employees(int $companyId, int $year)
    {
        return Employee::query()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('hired_at')->orWhereDate('hired_at', '<=', "{$year}-12-31"))
            ->where(fn ($q) => $q->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', "{$year}-01-01"))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }
}
