<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use App\Application\Services\Tax\LegalTaxVersionResolver;
use App\Application\Services\ComplianceDeclarationReportService;
use App\Domain\Compliance\Models\ComplianceObligation;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Tax\Models\LegalTax;
use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;

final class DeclarationExportDatasetBuilder
{
    public function __construct(
        private readonly ComplianceDeclarationReportService $reportService,
    ) {
    }

    public function build(
        Company $company,
        ComplianceObligation $obligation,
        string $period,
    ): DeclarationExportDataset {
        $company->loadMissing('country');
        if ((int) $obligation->country_id !== (int) $company->country_id) {
            throw new PayrollException('Cette obligation ne correspond pas au pays de l’entreprise.');
        }

        $report = $this->reportService->build($company, $period);
        $row = collect($report['obligations'])->firstWhere('id', $obligation->id);
        if ($row === null) {
            throw new PayrollException('Aucune échéance pour cette obligation sur la période demandée.');
        }

        $codes = collect($row['linked_rule_codes'] ?? [])
            ->map(fn ($code) => strtoupper(trim((string) $code)))
            ->filter()
            ->values();

        $referenceStart = Carbon::parse($row['reference_period_start'])->startOfMonth();
        $referenceEnd = Carbon::parse($row['reference_period_end'])->endOfMonth();

        // Plafond en vigueur à la fin de la période déclarée (version datée, 3.2).
        $versions = new LegalTaxVersionResolver();
        $ceilingByCode = LegalTax::query()
            ->where('country_id', $company->country_id)
            ->whereIn('code', $codes)
            ->get()
            ->map(fn (LegalTax $tax) => $versions->resolve($tax, $referenceEnd->toDateString()))
            ->mapWithKeys(fn (LegalTax $tax) => [
                strtoupper($tax->code) => $tax->ceiling !== null ? (float) $tax->ceiling : null,
            ]);
        $payrollPeriods = [];
        for ($cursor = $referenceStart->copy(); $cursor <= $referenceEnd; $cursor->addMonth()) {
            $payrollPeriods[] = $cursor->format('Y-m');
        }

        $payrolls = Payroll::query()
            ->where('company_id', $company->id)
            ->whereIn('period', $payrollPeriods)
            ->whereIn('status', [
                Payroll::STATUS_COMPUTED,
                Payroll::STATUS_VALIDATED,
                Payroll::STATUS_PAID,
            ])
            ->with(['employee', 'lines.source'])
            ->orderBy('employee_id')
            ->orderBy('period')
            ->get();

        $warnings = [];
        $employees = [];

        foreach ($payrolls as $payroll) {
            $employee = $payroll->employee;
            if ($employee === null) {
                continue;
            }

            $employeeByCode = [];
            $employerByCode = [];
            foreach ($payroll->lines as $line) {
                $lineCode = strtoupper(trim((string) $line->code));
                if ($line->kind === PayrollLine::KIND_TAX_EMPLOYEE && $codes->contains($lineCode)) {
                    $employeeByCode[$lineCode] = ($employeeByCode[$lineCode] ?? 0) + (float) $line->amount;
                } elseif ($line->kind === PayrollLine::KIND_TAX_EMPLOYER) {
                    $baseCode = preg_replace('/_ER$/', '', $lineCode);
                    if ($codes->contains($baseCode)) {
                        $employerByCode[$baseCode] = ($employerByCode[$baseCode] ?? 0) + (float) $line->amount;
                    }
                } elseif (
                    $line->kind === PayrollLine::KIND_COMPONENT
                    && $codes->contains($lineCode)
                    && $line->source instanceof SalaryComponent
                    && $line->source->is_statutory
                    && $line->source->isDeduction()
                ) {
                    $employeeByCode[$lineCode] = ($employeeByCode[$lineCode] ?? 0) + (float) $line->amount;
                }
            }

            if ($codes->isNotEmpty()
                && collect($codes)->every(fn ($code) => ! isset($employeeByCode[$code]) && ! isset($employerByCode[$code]))
            ) {
                continue;
            }

            $contributions = [];
            foreach ($codes as $code) {
                $contributions[$code] = [
                    'employee' => round((float) ($employeeByCode[$code] ?? 0), 2),
                    'employer' => round((float) ($employerByCode[$code] ?? 0), 2),
                ];
            }

            $payableDays = (float) (
                $payroll->snapshot['attendance']['payable_days']
                ?? $payroll->snapshot['attendance']['days_worked']
                ?? 26
            );
            $declaredDays = (int) max(0, min(26, (int) round($payableDays)));
            $gross = (float) $payroll->gross;
            $primaryCeiling = $ceilingByCode->get($codes->first() ?? '') ?? 6000.0;
            $cappedGross = round(min($gross, (float) $primaryCeiling), 2);

            $countryCode = strtoupper((string) ($company->country?->code ?? ''));
            $ssnRaw = trim((string) ($employee->social_security_number ?? ''));
            $ssn = $countryCode === 'CD'
                ? (preg_replace('/\s+/', '', $ssnRaw) ?? '')
                : (preg_replace('/\D+/', '', $ssnRaw) ?? '');
            $cin = strtoupper(trim((string) ($employee->national_id ?? '')));
            if ($countryCode === 'MA' && $ssn !== '' && strlen($ssn) !== 9) {
                $warnings[] = sprintf(
                    'Employé %s : N° CNSS « %s » invalide (9 chiffres attendus).',
                    $employee->matricule ?: $employee->id,
                    $employee->social_security_number
                );
            }
            if ($ssn === '') {
                $warnings[] = sprintf(
                    'Employé %s : N° de sécurité sociale manquant.',
                    $employee->matricule ?: $employee->id
                );
            }

            $situation = '  ';
            if ($employee->terminated_at !== null) {
                $term = Carbon::parse($employee->terminated_at);
                if ($term->betweenIncluded($referenceStart, $referenceEnd)) {
                    $situation = 'SO';
                }
            }

            $employees[] = [
                'employee_id' => (int) $employee->id,
                'matricule' => (string) ($employee->matricule ?? ''),
                'first_name' => (string) ($employee->first_name ?? ''),
                'last_name' => (string) ($employee->last_name ?? ''),
                'national_id' => $cin,
                'social_security_number' => $ssn,
                'date_of_birth' => optional($employee->date_of_birth)?->format('d/m/Y') ?? '',
                'gender' => (string) ($employee->metadata['gender'] ?? $employee->metadata['sexe'] ?? ''),
                'payroll_period' => (string) $payroll->period,
                'payroll_status' => (string) $payroll->status,
                'currency' => (string) ($payroll->currency ?? $company->currency ?? ''),
                'gross' => round($gross, 2),
                'taxable' => round((float) $payroll->taxable, 2),
                'net' => round((float) $payroll->net, 2),
                'payable_days' => $payableDays,
                'declared_days' => $declaredDays,
                'capped_gross' => $cappedGross,
                'situation_code' => $situation,
                'hired_at' => optional($employee->hired_at)?->toDateString(),
                'terminated_at' => optional($employee->terminated_at)?->toDateString(),
                'contributions' => $contributions,
                'employee_total' => round(array_sum(array_column($contributions, 'employee')), 2),
                'employer_total' => round(array_sum(array_column($contributions, 'employer')), 2),
            ];
        }

        $settings = is_array($company->settings) ? $company->settings : [];
        $affiliationRaw = (string) ($settings['cnss_affiliation_number'] ?? '');
        $affiliation = $this->normalizeAffiliation($company, $affiliationRaw);
        if ($this->countryNeedsCnss($company) && ! $this->isValidAffiliation($company, $affiliation)) {
            $expected = strtoupper((string) $company->country?->code) === 'CD'
                ? '11 caractères (CNSS RDC)'
                : '7 chiffres (CNSS Maroc)';
            $warnings[] = "N° d’affiliation CNSS entreprise manquant ou invalide ({$expected} dans company.settings.cnss_affiliation_number).";
        }

        return new DeclarationExportDataset(
            company: [
                'id' => $company->id,
                'name' => $company->name,
                'legal_name' => $company->legal_name,
                'tax_id' => $company->tax_id,
                'registration_number' => $company->registration_number,
                'currency' => $company->currency ?: $company->country?->currency,
                'country_code' => $company->country?->code,
                'country_name' => $company->country?->name,
                'cnss_affiliation_number' => $affiliation,
                'cnss_city_code' => (string) ($settings['cnss_city_code'] ?? ''),
                'address' => $company->address,
                'email' => $company->email,
            ],
            obligation: [
                'id' => $obligation->id,
                'code' => $obligation->code,
                'name' => $obligation->name,
                'type' => $obligation->type,
                'authority' => $obligation->authority,
                'frequency' => $obligation->frequency,
            ],
            reportRow: $row,
            duePeriod: $period,
            referencePeriodLabel: (string) ($row['reference_period_label'] ?? ''),
            referenceStart: $referenceStart->toDateString(),
            referenceEnd: $referenceEnd->toDateString(),
            linkedCodes: $codes->all(),
            employees: $employees,
            warnings: array_values(array_unique($warnings)),
            isComplete: (bool) ($row['is_complete'] ?? false),
        );
    }

    private function countryNeedsCnss(Company $company): bool
    {
        return in_array(strtoupper((string) $company->country?->code), ['MA', 'CD'], true);
    }

    private function normalizeAffiliation(Company $company, string $raw): string
    {
        $trimmed = trim($raw);
        if (strtoupper((string) $company->country?->code) === 'CD') {
            return preg_replace('/\s+/', '', $trimmed) ?? '';
        }

        return preg_replace('/\D+/', '', $trimmed) ?? '';
    }

    private function isValidAffiliation(Company $company, string $affiliation): bool
    {
        return match (strtoupper((string) $company->country?->code)) {
            'MA' => strlen($affiliation) === 7,
            'CD' => strlen($affiliation) === 11,
            default => $affiliation !== '',
        };
    }
}
