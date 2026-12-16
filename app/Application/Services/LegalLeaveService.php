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
 */
final class LegalLeaveService
{
    public function __construct(
        private readonly CountryRuleSetService $countryRules,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function preview(User $actor, int $year): array
    {
        [$company, $rules] = $this->context($actor, $year);
        $annual = $rules['annual'];
        $type = $this->leaveType($company->id, (string) $annual['code']);
        $balances = $type === null ? collect() : LeaveBalance::query()
            ->where('company_id', $company->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->get()
            ->keyBy('employee_id');

        $rows = $this->employees($company->id, $year)->map(function (Employee $employee) use ($annual, $year, $balances) {
            $legal = $this->annualEntitlement($employee, $year, $annual);
            $current = $balances->get($employee->id)?->entitled;
            $status = match (true) {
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
                $created[] = LeaveType::query()->create([
                    'company_id' => $companyId,
                    'code' => $missing['code'],
                    'name' => $missing['name'],
                    'description' => 'Congé légal ('.$preview['country_code'].')',
                    'proof_required' => (bool) ($definition['proof_required'] ?? false),
                    'enable_automatic_accrual' => false,
                    'accrual_rate' => $isAnnual ? (float) $annual['days_per_month'] : 0,
                    'allow_carry_forward' => $isAnnual && (bool) $annual['allow_carry_forward'],
                    'allow_encashment' => $isAnnual && (bool) $annual['allow_encashment'],
                    'is_active' => true,
                ])->code;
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
                    'type' => 'legal_entitlement',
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
