<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Récapitulatifs annuels de paie, à partir des bulletins validés ou payés :
 *
 *  - livre de paie annuel : une ligne par salarié (mois payés, brut, imposable,
 *    chaque retenue salariale, chaque charge patronale, net, coût employeur)
 *    et une ligne par mois ;
 *  - attestation annuelle de rémunérations et de retenues par salarié (PDF),
 *    support de la déclaration annuelle IPR / CNSS et des démarches du salarié.
 *
 * Les colonnes de retenues suivent les codes réels des bulletins (CNSS_RDC,
 * IPR, INPP_ER…), donc le récapitulatif fonctionne pour tout pays.
 */
final class PayrollAnnualSummaryService
{
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(private readonly TenantCompanyScope $scope) {}

    /** @return array<string, mixed> */
    public function bookForActor(User $actor, ?int $requestedCompanyId, int $year): array
    {
        return $this->book($this->company($actor, $requestedCompanyId), $year);
    }

    /** @return array<string, mixed> */
    public function book(Company $company, int $year): array
    {
        $payrolls = $this->payrolls($company->id, $year);

        $employeeCodes = [];
        $employerCodes = [];
        $employees = [];
        $months = [];
        $currencies = [];

        foreach ($payrolls as $payroll) {
            $currencies[(string) $payroll->currency] = true;
            $employeeId = (int) $payroll->employee_id;
            $period = (string) $payroll->period;
            [$employeeTaxes, $employerTaxes] = $this->taxes($payroll, $employeeCodes, $employerCodes);

            $employees[$employeeId] ??= $this->emptyRow([
                'employee_id' => $employeeId,
                'matricule' => (string) ($payroll->employee?->matricule ?? ''),
                'name' => trim(($payroll->employee?->last_name ?? '').' '.($payroll->employee?->first_name ?? '')),
                'periods' => [],
            ]);
            $months[$period] ??= $this->emptyRow(['period' => $period, 'payrolls' => 0]);

            $this->accumulate($employees[$employeeId], $payroll, $employeeTaxes, $employerTaxes);
            $employees[$employeeId]['periods'][] = $period;
            $this->accumulate($months[$period], $payroll, $employeeTaxes, $employerTaxes);
            $months[$period]['payrolls']++;
        }

        $employeeRows = array_values(array_map(function (array $row) {
            $row['months'] = count(array_unique($row['periods']));
            sort($row['periods']);

            return $this->round($row);
        }, $employees));
        usort($employeeRows, fn (array $a, array $b) => strcmp($a['matricule'], $b['matricule']));
        ksort($months);
        $monthRows = array_values(array_map(fn (array $row) => $this->round($row), $months));

        $totals = $this->emptyRow(['payrolls' => $payrolls->count(), 'employees' => count($employeeRows)]);
        foreach ($monthRows as $row) {
            foreach (['gross', 'taxable', 'net', 'employee_charges', 'employer_charges', 'employer_cost'] as $key) {
                $totals[$key] += $row[$key];
            }
            foreach (['employee_taxes', 'employer_taxes'] as $group) {
                foreach ($row[$group] as $code => $amount) {
                    $totals[$group][$code] = ($totals[$group][$code] ?? 0.0) + $amount;
                }
            }
        }

        $warnings = [];
        $pending = Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('period', 'like', $year.'-%')
            ->whereIn('status', [Payroll::STATUS_DRAFT, Payroll::STATUS_COMPUTED])
            ->count();
        if ($pending > 0) {
            $warnings[] = "{$pending} bulletin(s) non validé(s) exclu(s) du récapitulatif.";
        }
        if (count($currencies) > 1) {
            $warnings[] = 'Bulletins en plusieurs devises : '.implode(', ', array_keys($currencies)).'.';
        }
        $closed = PayrollPeriodClosure::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('period', 'like', $year.'-%')
            ->whereNull('reopened_at')
            ->pluck('period')
            ->sort()
            ->values()
            ->all();
        $open = array_values(array_diff(array_column($monthRows, 'period'), $closed));
        if ($open !== []) {
            $warnings[] = 'Mois non clôturés (montants encore modifiables) : '.implode(', ', $open).'.';
        }

        return [
            'company' => ['id' => (int) $company->id, 'name' => (string) ($company->legal_name ?: $company->name)],
            'year' => $year,
            'currency' => (string) (array_key_first($currencies) ?? $company->currency),
            'employee_tax_codes' => $this->codeList($employeeCodes),
            'employer_tax_codes' => $this->codeList($employerCodes),
            'employees' => $employeeRows,
            'months' => $monthRows,
            'totals' => $this->round($totals),
            'closed_periods' => $closed,
            'warnings' => $warnings,
        ];
    }

    /**
     * Livre de paie annuel au format CSV (« ; », UTF-8 BOM, décimales à virgule).
     *
     * @return array{filename: string, mime: string, content: string}
     */
    public function bookCsvForActor(User $actor, ?int $requestedCompanyId, int $year): array
    {
        $book = $this->bookForActor($actor, $requestedCompanyId, $year);
        $number = fn (float $v) => number_format($v, 2, ',', '');
        $employeeCodes = array_column($book['employee_tax_codes'], 'code');
        $employerCodes = array_column($book['employer_tax_codes'], 'code');

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [
            'Matricule', 'Nom', 'Mois payés', 'Brut', 'Imposable',
            ...array_map(fn ($c) => 'Retenue '.$c, $employeeCodes),
            'Total retenues', 'Net',
            ...array_map(fn ($c) => 'Charge '.$c, $employerCodes),
            'Total charges patronales', 'Coût employeur', 'Devise',
        ], ';');
        $line = function (array $row, string $matricule, string $name, string $months) use ($handle, $number, $employeeCodes, $employerCodes, $book) {
            fputcsv($handle, [
                $matricule, $name, $months,
                $number($row['gross']), $number($row['taxable']),
                ...array_map(fn ($c) => $number((float) ($row['employee_taxes'][$c] ?? 0)), $employeeCodes),
                $number($row['employee_charges']), $number($row['net']),
                ...array_map(fn ($c) => $number((float) ($row['employer_taxes'][$c] ?? 0)), $employerCodes),
                $number($row['employer_charges']), $number($row['employer_cost']), $book['currency'],
            ], ';');
        };
        foreach ($book['employees'] as $row) {
            $line($row, $row['matricule'], $row['name'], (string) $row['months']);
        }
        $line($book['totals'], 'TOTAL', $book['company']['name'], (string) $book['totals']['payrolls']);
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return [
            'filename' => sprintf('livre-de-paie-%d.csv', $year),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
        ];
    }

    /** @return array<string, mixed> */
    public function certificate(Employee $employee, int $year): array
    {
        $employee->loadMissing('company.country');
        $company = $employee->company;
        $payrolls = $this->payrolls((int) $employee->company_id, $year, (int) $employee->id);
        if ($payrolls->isEmpty()) {
            throw new PayrollException("Aucun bulletin validé ou payé pour ce salarié en {$year}.");
        }

        $employeeCodes = [];
        $employerCodes = [];
        $rows = [];
        $total = $this->emptyRow([]);
        foreach ($payrolls as $payroll) {
            [$employeeTaxes, $employerTaxes] = $this->taxes($payroll, $employeeCodes, $employerCodes);
            $row = $this->emptyRow(['period' => (string) $payroll->period]);
            $this->accumulate($row, $payroll, $employeeTaxes, $employerTaxes);
            $this->accumulate($total, $payroll, $employeeTaxes, $employerTaxes);
            $month = (int) substr((string) $payroll->period, 5, 2);
            $row['label'] = app()->getLocale() === 'fr'
                ? ucfirst(self::MONTHS[$month - 1]).' '.$year
                : \Illuminate\Support\Carbon::create($year, $month, 1)->locale(app()->getLocale())->translatedFormat('F Y');
            $rows[] = $this->round($row);
        }

        $settings = is_array($company?->settings) ? $company->settings : [];
        $legal = is_array($settings['legal'] ?? null) ? $settings['legal'] : $settings;
        $currency = (string) $payrolls->first()->currency;

        return [
            'year' => $year,
            'currency' => $currency,
            'company' => [
                'name' => (string) ($company?->legal_name ?: $company?->name ?: ''),
                'address' => (string) ($company?->address ?? ''),
                'tax_id' => trim((string) ($legal['nif'] ?? $company?->tax_id ?? '')),
                'registration' => trim((string) ($company?->registration_number ?? '')),
                'cnss' => trim((string) ($legal['cnss'] ?? $legal['cnss_number'] ?? $legal['cnss_affiliation_number'] ?? '')),
            ],
            'employee' => [
                'name' => mb_strtoupper(trim($employee->last_name.' '.$employee->first_name)),
                'matricule' => (string) $employee->matricule,
                'job_title' => (string) ($employee->job_title ?? ''),
                'tax_number' => (string) ($employee->tax_number ?? ''),
                'ssn' => (string) ($employee->social_security_number ?? ''),
                'hired_at' => $employee->hired_at?->format('d/m/Y') ?? '—',
                'terminated_at' => $employee->terminated_at?->format('d/m/Y'),
            ],
            'employee_tax_codes' => $this->codeList($employeeCodes),
            'employer_tax_codes' => $this->codeList($employerCodes),
            'months' => $rows,
            'totals' => $this->round($total),
            'issued_at' => now()->format('d/m/Y'),
            'provisional_until' => $this->isProvisional($year) ? mb_strtolower((string) end($rows)['label']) : null,
            'filename' => sprintf('attestation-remunerations-%s-%d', $employee->matricule, $year),
        ];
    }

    public function certificatePdfForActor(User $actor, Employee $employee, int $year): Response
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return $this->certificatePdf($employee, $year);
    }

    /**
     * Années pour lesquelles le salarié a une attestation.
     *
     * @return list<array{year: int, months: int, provisional: bool}>
     */
    public function certificateYears(Employee $employee): array
    {
        return Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->pluck('period')
            ->groupBy(fn (string $period) => substr($period, 0, 4))
            ->map(fn (Collection $periods, int|string $year) => [
                'year' => (int) $year,
                'months' => $periods->unique()->count(),
                'provisional' => $this->isProvisional((int) $year),
            ])
            ->sortByDesc('year')
            ->values()
            ->all();
    }

    /** Année non terminée : d'autres bulletins peuvent encore s'ajouter. */
    private function isProvisional(int $year): bool
    {
        return $year >= (int) now()->format('Y');
    }

    public function certificatePdf(Employee $employee, int $year): Response
    {
        $data = $this->certificate($employee, $year);

        return Pdf::loadView('payroll.annual-certificate', ['c' => $data])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->download($data['filename'].'.pdf');
    }

    /** @return Collection<int, Payroll> */
    private function payrolls(int $companyId, int $year, ?int $employeeId = null): Collection
    {
        return Payroll::query()
            ->withoutGlobalScopes()
            ->with(['lines', 'employee'])
            ->where('company_id', $companyId)
            ->where('period', 'like', $year.'-%')
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->orderBy('period')
            ->orderBy('employee_id')
            ->get();
    }

    /**
     * @param array<string, string> $employeeCodes
     * @param array<string, string> $employerCodes
     * @return array{0: array<string, float>, 1: array<string, float>}
     */
    private function taxes(Payroll $payroll, array &$employeeCodes, array &$employerCodes): array
    {
        $employee = [];
        $employer = [];
        foreach ($payroll->lines as $line) {
            $code = (string) $line->code;
            if ($line->kind === PayrollLine::KIND_TAX_EMPLOYEE) {
                $employee[$code] = ($employee[$code] ?? 0.0) + (float) $line->amount;
                $employeeCodes[$code] ??= (string) $line->label;
            } elseif ($line->kind === PayrollLine::KIND_TAX_EMPLOYER) {
                $employer[$code] = ($employer[$code] ?? 0.0) + (float) $line->amount;
                $employerCodes[$code] ??= (string) $line->label;
            }
        }

        return [$employee, $employer];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, float> $employeeTaxes
     * @param array<string, float> $employerTaxes
     */
    private function accumulate(array &$row, Payroll $payroll, array $employeeTaxes, array $employerTaxes): void
    {
        $row['gross'] += (float) $payroll->gross;
        $row['taxable'] += (float) $payroll->taxable;
        $row['net'] += (float) $payroll->net;
        $row['employee_charges'] += array_sum($employeeTaxes);
        $row['employer_charges'] += array_sum($employerTaxes);
        $row['employer_cost'] += (float) $payroll->gross + array_sum($employerTaxes);
        foreach ($employeeTaxes as $code => $amount) {
            $row['employee_taxes'][$code] = ($row['employee_taxes'][$code] ?? 0.0) + $amount;
        }
        foreach ($employerTaxes as $code => $amount) {
            $row['employer_taxes'][$code] = ($row['employer_taxes'][$code] ?? 0.0) + $amount;
        }
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function emptyRow(array $extra): array
    {
        return $extra + [
            'gross' => 0.0,
            'taxable' => 0.0,
            'net' => 0.0,
            'employee_charges' => 0.0,
            'employer_charges' => 0.0,
            'employer_cost' => 0.0,
            'employee_taxes' => [],
            'employer_taxes' => [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function round(array $row): array
    {
        foreach (['gross', 'taxable', 'net', 'employee_charges', 'employer_charges', 'employer_cost'] as $key) {
            $row[$key] = round((float) $row[$key], 2);
        }
        foreach (['employee_taxes', 'employer_taxes'] as $group) {
            $row[$group] = array_map(fn ($v) => round((float) $v, 2), $row[$group]);
        }

        return $row;
    }

    /**
     * @param array<string, string> $codes
     * @return list<array{code: string, label: string}>
     */
    private function codeList(array $codes): array
    {
        ksort($codes);

        return array_map(fn ($code, $label) => ['code' => (string) $code, 'label' => $label], array_keys($codes), $codes);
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
