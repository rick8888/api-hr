<?php

declare(strict_types=1);

namespace App\Application\Services\Payroll;

use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Engines\Exceptions\PayrollException;

/**
 * Fournit au moteur de paie les faits « externes » au bulletin :
 * effectif de l'entreprise, personnes à charge, taux de change.
 *
 * Les résultats sont mis en cache pour la durée de vie de l'instance
 * (une génération de paie de masse ne refait pas N fois le comptage d'effectif).
 */
class PayrollFactsProvider
{
    /** @var array<string, int> */
    private array $headcountCache = [];

    /** @var array<string, float> */
    private array $rateCache = [];

    /**
     * Effectif = salariés de l'entreprise sous contrat pendant au moins un jour de la période.
     */
    public function headcount(int $companyId, string $periodStart, string $periodEnd): int
    {
        $key = "{$companyId}|{$periodStart}|{$periodEnd}";

        return $this->headcountCache[$key] ??= Employee::query()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('hired_at')->orWhere('hired_at', '<=', $periodEnd))
            ->where(fn ($q) => $q->whereNull('terminated_at')->orWhere('terminated_at', '>=', $periodStart))
            ->count();
    }

    /**
     * Nombre de personnes à charge fiscales actives sur la période.
     */
    public function dependents(Employee $employee, string $periodStart, string $periodEnd): int
    {
        return EmployeeDependent::query()
            ->where('employee_id', $employee->id)
            ->taxDependentDuring($periodStart, $periodEnd)
            ->count();
    }

    /**
     * Taux tel que 1 $from = taux $to, au plus tard à $date.
     * Priorité : taux propre au tenant, puis taux officiel plateforme ;
     * le taux inverse est utilisé s'il est le seul disponible.
     *
     * @throws PayrollException si aucun taux n'est enregistré
     */
    public function exchangeRate(string $from, string $to, string $date, ?int $companyId = null): float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if ($from === $to) {
            return 1.0;
        }

        $key = "{$companyId}|{$from}|{$to}|{$date}";
        if (isset($this->rateCache[$key])) {
            return $this->rateCache[$key];
        }

        $direct = $this->latestRate($from, $to, $date, $companyId);
        if ($direct !== null) {
            return $this->rateCache[$key] = $direct;
        }

        $inverse = $this->latestRate($to, $from, $date, $companyId);
        if ($inverse !== null && $inverse > 0) {
            return $this->rateCache[$key] = 1 / $inverse;
        }

        throw new PayrollException(
            "Aucun taux de change {$from}→{$to} enregistré au {$date}. "
            .'Saisissez le taux officiel (ex. BCC) avant de calculer la paie.'
        );
    }

    private function latestRate(string $base, string $quote, string $date, ?int $companyId): ?float
    {
        $query = ExchangeRate::query()
            ->where('base_currency', $base)
            ->where('quote_currency', $quote)
            ->whereDate('rate_date', '<=', $date);

        if ($companyId !== null) {
            $own = (clone $query)->where('company_id', $companyId)->orderByDesc('rate_date')->first();
            if ($own !== null) {
                return (float) $own->rate;
            }
        }

        $official = $query->whereNull('company_id')->orderByDesc('rate_date')->first();

        return $official !== null ? (float) $official->rate : null;
    }
}
