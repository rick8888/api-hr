<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Services\Payroll\PayrollFactsProvider;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Domain\Payroll\Models\Payroll;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Tableau de bord RH (3.1) : effectif, entrées / sorties, turnover, masse
 * salariale et coût employeur par mois, par site et par département.
 *
 * Effectif : salariés embauchés au plus tard le dernier jour du mois et non
 * sortis à cette date (date d'embauche absente : date de création de la fiche).
 * Paie : bulletins validés ou payés, convertis dans la devise d'affichage au
 * taux du dernier jour du mois (taux propre à la société, sinon taux officiel).
 */
final class HrAnalyticsService
{
    public const MAX_MONTHS = 24;

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollFactsProvider $facts,
    ) {}

    /** @return array<string, mixed> */
    public function forActor(User $actor, ?int $requestedCompanyId, string $from, string $to, ?string $currency): array
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id).');
        }
        $company = Company::query()->with('country')->findOrFail($companyId);

        $months = $this->months($from, $to);
        $currency = strtoupper($currency ?: (string) ($company->country?->currency ?: $company->currency ?: 'USD'));
        $sites = Site::query()->withoutGlobalScopes()->where('company_id', $companyId)->pluck('name', 'id');

        $warnings = [];
        $payroll = $actor->hasAnyPermission('payroll.view', 'payroll.manage')
            ? $this->payroll($companyId, $months, $currency, $sites, $warnings)
            : null;

        return [
            'from' => $from,
            'to' => $to,
            'currency' => $currency,
            'workforce' => $this->workforce($companyId, $months, $sites),
            'payroll' => $payroll,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  list<string>  $months
     * @param  Collection<int, string>  $sites
     * @return array<string, mixed>
     */
    private function workforce(int $companyId, array $months, Collection $sites): array
    {
        $employees = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            // Le compte du dirigeant (profil « tenant ») n'est pas un salarié.
            ->where(fn ($q) => $q->whereNull('metadata->role')->orWhere('metadata->role', '<>', 'tenant'))
            ->get(['id', 'hired_at', 'terminated_at', 'created_at', 'department', 'site_id', 'contract_type', 'is_expatriate']);

        $hiredAt = fn (Employee $e) => ($e->hired_at ?? $e->created_at)?->toDateString() ?? '0000-00-00';
        $terminatedAt = fn (Employee $e) => $e->terminated_at?->toDateString();
        $presentOn = fn (Employee $e, string $day) => $hiredAt($e) <= $day && ($terminatedAt($e) === null || $terminatedAt($e) > $day);

        $rows = [];
        foreach ($months as $period) {
            [$start, $end] = $this->bounds($period);
            $rows[] = [
                'period' => $period,
                'headcount' => $employees->filter(fn (Employee $e) => $presentOn($e, $end))->count(),
                'hires' => $employees->filter(fn (Employee $e) => $hiredAt($e) >= $start && $hiredAt($e) <= $end)->count(),
                'exits' => $employees->filter(fn (Employee $e) => ($d = $terminatedAt($e)) !== null && $d >= $start && $d <= $end)->count(),
            ];
        }

        [$firstStart] = $this->bounds($months[0]);
        $dayBefore = Carbon::parse($firstStart)->subDay()->toDateString();
        [, $lastEnd] = $this->bounds(end($months));
        $startCount = $employees->filter(fn (Employee $e) => $presentOn($e, $dayBefore))->count();
        $endCount = $rows[count($rows) - 1]['headcount'];
        $exits = array_sum(array_column($rows, 'exits'));
        $average = ($startCount + array_sum(array_column($rows, 'headcount'))) / (count($rows) + 1);
        $turnover = $average > 0 ? $exits / $average * 100 : 0.0;

        $present = $employees->filter(fn (Employee $e) => $presentOn($e, $lastEnd));

        return [
            'months' => $rows,
            'headcount_start' => $startCount,
            'headcount_end' => $endCount,
            'hires' => array_sum(array_column($rows, 'hires')),
            'exits' => $exits,
            'average_headcount' => round($average, 1),
            'turnover_rate' => round($turnover, 1),
            // Rapporté à 12 mois pour comparer des périodes de durées différentes.
            'annualised_turnover_rate' => round($turnover * 12 / count($rows), 1),
            'expatriates' => $present->where('is_expatriate', true)->count(),
            'by_department' => $this->countBy($present, fn (Employee $e) => $e->department),
            'by_site' => $this->countBy($present, fn (Employee $e) => $e->site_id !== null ? ($sites[$e->site_id] ?? null) : null),
            'by_contract' => $this->countBy($present, fn (Employee $e) => $e->contract_type),
        ];
    }

    /**
     * @param  list<string>  $months
     * @param  Collection<int, string>  $sites
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    private function payroll(int $companyId, array $months, string $currency, Collection $sites, array &$warnings): array
    {
        $payrolls = Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('period', $months)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->get(['employee_id', 'period', 'currency', 'gross', 'net', 'total_employer_charges', 'site_id', 'department']);

        // Taux par (mois, devise) ; null = taux manquant, le mois est alors écarté.
        $rates = [];
        $rate = function (string $period, string $from) use ($currency, $companyId, &$rates, &$warnings): ?float {
            $key = $period.'|'.$from;
            if (! array_key_exists($key, $rates)) {
                try {
                    $rates[$key] = $from === $currency ? 1.0 : $this->facts->exchangeRate($from, $currency, $this->bounds($period)[1], $companyId);
                } catch (PayrollException) {
                    $rates[$key] = null;
                    $warnings[] = "Taux {$from}→{$currency} manquant pour {$period} : les bulletins de ce mois ne sont pas comptés.";
                }
            }

            return $rates[$key];
        };

        $byMonth = array_fill_keys($months, ['payrolls' => 0, 'gross' => 0.0, 'net' => 0.0, 'employer_charges' => 0.0]);
        $bySite = [];
        $byDepartment = [];
        $employees = [];
        foreach ($payrolls as $p) {
            $r = $rate($p->period, strtoupper((string) $p->currency));
            if ($r === null) {
                continue;
            }
            $gross = (float) $p->gross * $r;
            $charges = (float) $p->total_employer_charges * $r;
            $month = &$byMonth[$p->period];
            $month['payrolls']++;
            $month['gross'] += $gross;
            $month['net'] += (float) $p->net * $r;
            $month['employer_charges'] += $charges;
            unset($month);

            $employees[$p->employee_id] = true;
            $site = $p->site_id !== null ? ($sites[$p->site_id] ?? null) : null;
            $this->addCost($bySite, $site, (int) $p->employee_id, $gross, $charges);
            $this->addCost($byDepartment, $p->department ?: null, (int) $p->employee_id, $gross, $charges);
        }

        $rows = [];
        foreach ($byMonth as $period => $m) {
            $rows[] = ['period' => $period] + $this->money($m) + ['employer_cost' => round($m['gross'] + $m['employer_charges'], 2)];
        }
        $totals = $this->money([
            'payrolls' => array_sum(array_column($rows, 'payrolls')),
            'gross' => array_sum(array_column($rows, 'gross')),
            'net' => array_sum(array_column($rows, 'net')),
            'employer_charges' => array_sum(array_column($rows, 'employer_charges')),
        ]);
        $totals['employer_cost'] = round($totals['gross'] + $totals['employer_charges'], 2);
        $paidMonths = count(array_filter($rows, fn (array $r) => $r['payrolls'] > 0));

        return [
            'months' => $rows,
            'totals' => $totals,
            'employees_paid' => count($employees),
            // Coût employeur mensuel moyen par bulletin.
            'average_monthly_cost' => $totals['payrolls'] > 0 ? round($totals['employer_cost'] / $totals['payrolls'], 2) : 0.0,
            'paid_months' => $paidMonths,
            'by_site' => $this->costRows($bySite, $totals['employer_cost']),
            'by_department' => $this->costRows($byDepartment, $totals['employer_cost']),
        ];
    }

    /** @param array<string, array<string, mixed>> $groups */
    private function addCost(array &$groups, ?string $label, int $employeeId, float $gross, float $charges): void
    {
        $key = $label ?? '';
        $groups[$key] ??= ['label' => $label, 'employees' => [], 'payrolls' => 0, 'gross' => 0.0, 'employer_charges' => 0.0];
        $groups[$key]['employees'][$employeeId] = true;
        $groups[$key]['payrolls']++;
        $groups[$key]['gross'] += $gross;
        $groups[$key]['employer_charges'] += $charges;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    private function costRows(array $groups, float $total): array
    {
        $rows = array_map(function (array $g) use ($total) {
            $cost = $g['gross'] + $g['employer_charges'];

            return [
                'label' => $g['label'],
                'employees' => count($g['employees']),
                'gross' => round($g['gross'], 2),
                'employer_charges' => round($g['employer_charges'], 2),
                'employer_cost' => round($cost, 2),
                'average_monthly_cost' => round($cost / $g['payrolls'], 2),
                'share' => $total > 0 ? round($cost / $total * 100, 1) : 0.0,
            ];
        }, array_values($groups));
        usort($rows, fn (array $a, array $b) => $b['employer_cost'] <=> $a['employer_cost']);

        return $rows;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return list<array{label: ?string, count: int}>
     */
    private function countBy(Collection $employees, callable $label): array
    {
        return $employees
            ->groupBy(fn (Employee $e) => (string) ($label($e) ?? ''))
            ->map(fn (Collection $group, string $key) => ['label' => $key === '' ? null : $key, 'count' => $group->count()])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, float|int>  $m
     * @return array<string, float|int>
     */
    private function money(array $m): array
    {
        return [
            'payrolls' => (int) $m['payrolls'],
            'gross' => round((float) $m['gross'], 2),
            'net' => round((float) $m['net'], 2),
            'employer_charges' => round((float) $m['employer_charges'], 2),
        ];
    }

    /** @return list<string> */
    private function months(string $from, string $to): array
    {
        if ($from > $to) {
            throw new PayrollException('Le mois de début doit précéder le mois de fin.');
        }
        $months = [];
        for ($d = Carbon::createFromFormat('Y-m-d', $from.'-01'); $d->format('Y-m') <= $to; $d->addMonthNoOverflow()) {
            $months[] = $d->format('Y-m');
            if (count($months) > self::MAX_MONTHS) {
                throw new PayrollException('La période est limitée à '.self::MAX_MONTHS.' mois.');
            }
        }

        return $months;
    }

    /** @return array{0: string, 1: string} */
    private function bounds(string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01');

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }
}
