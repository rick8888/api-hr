<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\Payroll;
use Carbon\Carbon;

/**
 * Série mensuelle alignée sur le mois de paie (période de référence).
 * Les déclarations mensuelles RDC/MA (échéance mois M+1) sont rattachées
 * au mois de paie M, pour éviter « déclarations sans masse salariale ».
 */
final class ComplianceEvolutionReportService
{
    public function __construct(
        private readonly ComplianceDeclarationReportService $declarationReport,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Company $company, int $months = 12, ?string $endPeriod = null): array
    {
        $months = max(1, min(36, $months));
        $end = $endPeriod
            ? Carbon::createFromFormat('Y-m', $endPeriod)->startOfMonth()
            : Carbon::now()->startOfMonth();

        // Axe X = mois de paie (référence), pas le mois d'échéance.
        $payrollPeriods = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $payrollPeriods[] = $end->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        $company->loadMissing('country');
        $currency = strtoupper((string) ($company->currency ?: $company->country?->currency ?: ''));

        $payrollByPeriod = Payroll::query()
            ->where('company_id', $company->id)
            ->whereIn('period', $payrollPeriods)
            ->whereIn('status', [
                Payroll::STATUS_COMPUTED,
                Payroll::STATUS_VALIDATED,
                Payroll::STATUS_PAID,
            ])
            ->when($currency !== '', fn ($q) => $q->where('currency', $currency))
            ->selectRaw('period, COUNT(*) as payroll_count, COALESCE(SUM(gross), 0) as gross_total, COALESCE(SUM(net), 0) as net_total, COALESCE(SUM(total_employer_charges), 0) as employer_charges_total')
            ->groupBy('period')
            ->get()
            ->keyBy('period');

        $series = [];
        foreach ($payrollPeriods as $payrollPeriod) {
            $payrollMonth = Carbon::createFromFormat('Y-m', $payrollPeriod)->startOfMonth();
            // Obligations mensuelles previous_month : échéance = mois suivant la paie.
            $duePeriod = $payrollMonth->copy()->addMonthNoOverflow()->format('Y-m');
            $label = $payrollMonth->copy()->locale('fr')->translatedFormat('M Y');

            $payroll = $payrollByPeriod->get($payrollPeriod);
            $report = $this->declarationReport->build($company, $duePeriod);
            $declarationTotals = $this->summarizeDeclarations($report, $currency, $payrollPeriod);

            $series[] = [
                'period' => $payrollPeriod,
                'due_period' => $duePeriod,
                'label' => $label,
                'axis' => 'payroll_reference',
                'payroll' => [
                    'count' => (int) ($payroll->payroll_count ?? 0),
                    'gross' => round((float) ($payroll->gross_total ?? 0), 2),
                    'net' => round((float) ($payroll->net_total ?? 0), 2),
                    'employer_charges' => round((float) ($payroll->employer_charges_total ?? 0), 2),
                ],
                'declarations' => $declarationTotals,
            ];
        }

        $latest = $series !== [] ? $series[array_key_last($series)] : null;

        return [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'country' => $company->country?->name,
            ],
            'currency' => $currency !== '' ? $currency : null,
            'months' => $months,
            'end_period' => $end->format('Y-m'),
            'axis' => 'payroll_reference',
            'notice' => 'Les montants déclaratifs mensuels sont rattachés au mois de paie de référence (pas au mois d’échéance), pour rester cohérents avec la masse salariale.',
            'series' => $series,
            'kpis' => [
                'latest_gross' => $latest['payroll']['gross'] ?? 0,
                'latest_net' => $latest['payroll']['net'] ?? 0,
                'latest_declarations_due' => $latest['declarations']['due_total'] ?? 0,
                'latest_declarations_paid' => $latest['declarations']['paid_total'] ?? 0,
                'period_gross_sum' => round(array_sum(array_column(array_column($series, 'payroll'), 'gross')), 2),
                'period_declarations_due_sum' => round(array_sum(array_column(array_column($series, 'declarations'), 'due_total')), 2),
                'period_declarations_paid_sum' => round(array_sum(array_column(array_column($series, 'declarations'), 'paid_total')), 2),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, float|string|null>
     */
    private function summarizeDeclarations(array $report, string $currency, string $expectedPayrollPeriod): array
    {
        $fiscalDue = 0.0;
        $socialDue = 0.0;
        $fiscalPaid = 0.0;
        $socialPaid = 0.0;
        $matched = 0;

        foreach ($report['obligations'] ?? [] as $row) {
            // Ne garder que les obligations dont la période de référence couvre ce mois de paie.
            $refStart = substr((string) ($row['reference_period_start'] ?? ''), 0, 7);
            $refEnd = substr((string) ($row['reference_period_end'] ?? ''), 0, 7);
            if ($refStart === '' || $refEnd === '') {
                continue;
            }
            if ($expectedPayrollPeriod < $refStart || $expectedPayrollPeriod > $refEnd) {
                continue;
            }
            $matched++;

            $type = $row['type'] ?? null;
            $due = 0.0;
            $paid = 0.0;
            foreach ($row['amounts'] ?? [] as $amount) {
                if ($currency !== '' && strtoupper((string) ($amount['currency'] ?? '')) !== $currency) {
                    continue;
                }
                $known = (float) ($amount['known_total'] ?? (($amount['employee'] ?? 0) + ($amount['employer'] ?? 0)));
                $due += $known;
                $paid += (float) ($amount['paid'] ?? 0);
            }

            if ($type === 'fiscal') {
                $fiscalDue += $due;
                $fiscalPaid += $paid;
            } else {
                $socialDue += $due;
                $socialPaid += $paid;
            }
        }

        $dueTotal = round($fiscalDue + $socialDue, 2);
        $paidTotal = round($fiscalPaid + $socialPaid, 2);

        return [
            'due_total' => $dueTotal,
            'paid_total' => $paidTotal,
            'remaining_total' => max(0, round($dueTotal - $paidTotal, 2)),
            'fiscal_due' => round($fiscalDue, 2),
            'social_due' => round($socialDue, 2),
            'fiscal_paid' => round($fiscalPaid, 2),
            'social_paid' => round($socialPaid, 2),
            'obligations_matched' => $matched,
            'payroll_period' => $expectedPayrollPeriod,
        ];
    }
}
