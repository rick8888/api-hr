<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

/**
 * Jeu de données nominatif canonique pour tous les formats d'export.
 *
 * @phpstan-type EmployeeRow array{
 *   employee_id: int,
 *   matricule: string,
 *   first_name: string,
 *   last_name: string,
 *   national_id: string,
 *   social_security_number: string,
 *   payroll_period: string,
 *   payroll_status: string,
 *   currency: string,
 *   gross: float,
 *   taxable: float,
 *   net: float,
 *   payable_days: float,
 *   declared_days: int,
 *   capped_gross: float,
 *   situation_code: string,
 *   hired_at: ?string,
 *   terminated_at: ?string,
 *   contributions: array<string, array{employee: float, employer: float}>,
 *   employee_total: float,
 *   employer_total: float
 * }
 */
final class DeclarationExportDataset
{
    /**
     * @param  array<string, mixed>  $company
     * @param  array<string, mixed>  $obligation
     * @param  array<string, mixed>  $reportRow
     * @param  list<string>  $linkedCodes
     * @param  list<EmployeeRow>  $employees
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly array $company,
        public readonly array $obligation,
        public readonly array $reportRow,
        public readonly string $duePeriod,
        public readonly string $referencePeriodLabel,
        public readonly string $referenceStart,
        public readonly string $referenceEnd,
        public readonly array $linkedCodes,
        public readonly array $employees,
        public readonly array $warnings,
        public readonly bool $isComplete,
    ) {
    }

    public function countryCode(): string
    {
        return strtoupper((string) ($this->company['country_code'] ?? 'XX'));
    }

    public function employeeCount(): int
    {
        return count($this->employees);
    }

    public function totalGross(): float
    {
        return round(array_sum(array_column($this->employees, 'gross')), 2);
    }

    public function totalCappedGross(): float
    {
        return round(array_sum(array_column($this->employees, 'capped_gross')), 2);
    }

    public function totalEmployeeContributions(): float
    {
        return round(array_sum(array_column($this->employees, 'employee_total')), 2);
    }

    public function totalEmployerContributions(): float
    {
        return round(array_sum(array_column($this->employees, 'employer_total')), 2);
    }
}
