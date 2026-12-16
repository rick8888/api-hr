<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Services\Tax\LegalTaxVersionResolver;
use App\Domain\Compliance\Models\ComplianceObligation;
use App\Domain\Compliance\Models\Declaration;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Tax\Models\LegalTax;
use Carbon\Carbon;

final class ComplianceDeclarationReportService
{
    /**
     * @return array<string, mixed>
     */
    public function build(Company $company, string $period): array
    {
        $company->loadMissing('country');

        $obligations = ComplianceObligation::query()
            ->where('country_id', $company->country_id)
            ->where('is_active', true)
            ->orderBy('type')
            ->orderBy('authority')
            ->orderBy('name')
            ->get();
        $linkedCodes = $obligations
            ->flatMap(fn (ComplianceObligation $obligation) => $obligation->settings['linked_rule_codes'] ?? [])
            ->filter(fn ($code) => is_string($code) && trim($code) !== '')
            ->map(fn (string $code) => strtoupper(trim($code)))
            ->unique()
            ->values();
        $referencePeriods = $obligations
            ->mapWithKeys(fn (ComplianceObligation $obligation) => [
                $obligation->id => $this->referencePeriodFor($obligation, $period),
            ])
            ->filter(fn (?array $range) => $range !== null);
        $unmappedObligations = $obligations
            ->filter(fn (ComplianceObligation $obligation) => ! $this->hasSupportedReferencePeriod($obligation))
            ->map(fn (ComplianceObligation $obligation) => [
                'id' => $obligation->id,
                'code' => $obligation->code,
                'name' => $obligation->name,
                'frequency' => $obligation->frequency,
                'reference_period' => $obligation->reference_period,
            ])
            ->values();
        $reportObligations = $obligations
            ->filter(fn (ComplianceObligation $obligation) => $referencePeriods->has($obligation->id)
                && $referencePeriods->get($obligation->id)['due_date']->format('Y-m') === $period)
            ->values();
        $referencePeriodRanges = $reportObligations->mapWithKeys(
            fn (ComplianceObligation $obligation) => [$obligation->id => $referencePeriods->get($obligation->id)]
        );
        $payrollPeriods = $referencePeriodRanges
            ->flatMap(fn (array $range) => $range['periods'])
            ->unique()
            ->values();
        $rangeStarts = $referencePeriodRanges->map(fn (array $range) => $range['start']->toDateString());
        $rangeEnds = $referencePeriodRanges->map(fn (array $range) => $range['end']->toDateString());
        $periodStart = $rangeStarts->isEmpty()
            ? Carbon::createFromFormat('Y-m', $period)->startOfMonth()->toDateString()
            : $rangeStarts->sort()->first();
        $periodEnd = $rangeEnds->isEmpty()
            ? Carbon::createFromFormat('Y-m', $period)->endOfMonth()->toDateString()
            : $rangeEnds->sortDesc()->first();
        $legalTaxesByCode = LegalTax::query()
            ->where('country_id', $company->country_id)
            ->where('is_active', true)
            ->whereIn('code', $linkedCodes)
            ->where(function ($query) use ($periodEnd) {
                $query->whereNull('effective_from')->orWhere('effective_from', '<=', $periodEnd);
            })
            ->where(function ($query) use ($periodStart) {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $periodStart);
            })
            ->get()
            ->map(fn (LegalTax $tax) => (new LegalTaxVersionResolver())->resolve($tax, $periodEnd))
            ->keyBy(fn (LegalTax $tax) => strtoupper($tax->code));
        $manualMode = PayrollSettingsService::statutoryModeForCompany($company)
            === StatutoryComponentSyncService::MODE_MANUAL;
        $paymentStatuses = Declaration::query()
            ->where('company_id', $company->id)
            ->where('period', $period)
            ->with([
                'paidBy:id,name',
                'submittedBy:id,name',
                'payments.paidBy:id,name',
                'events.user:id,name',
            ])
            ->get()
            ->keyBy('compliance_obligation_id');

        $payrolls = Payroll::query()
            ->where('company_id', $company->id)
            ->whereIn('period', $payrollPeriods)
            ->whereIn('status', [
                Payroll::STATUS_COMPUTED,
                Payroll::STATUS_VALIDATED,
                Payroll::STATUS_PAID,
            ])
            ->with('lines.source')
            ->get();
        $payrollsByPeriod = $payrolls->groupBy('period');
        $fallbackCurrency = $company->currency ?: $company->country?->currency;

        $totals = [];
        $reportComplete = $unmappedObligations->isEmpty();
        $rows = $reportObligations->map(function (ComplianceObligation $obligation) use (
            $referencePeriodRanges,
            $payrollsByPeriod,
            $fallbackCurrency,
            $legalTaxesByCode,
            $manualMode,
            $paymentStatuses,
            &$totals,
            &$reportComplete,
        ) {
            $codes = collect($obligation->settings['linked_rule_codes'] ?? [])
                ->filter(fn ($code) => is_string($code) && trim($code) !== '')
                ->map(fn (string $code) => strtoupper(trim($code)))
                ->unique()
                ->values();
            $referenceRange = $referencePeriodRanges->get($obligation->id);
            $obligationPayrolls = collect($referenceRange['periods'])
                ->flatMap(fn (string $payrollPeriod) => $payrollsByPeriod->get($payrollPeriod, collect()))
                ->values();
            $allLines = $obligationPayrolls->flatMap(function (Payroll $payroll) {
                return $payroll->lines->each(fn (PayrollLine $line) => $line->setRelation('payroll', $payroll));
            });
            $allCurrencies = $obligationPayrolls->pluck('currency')
                ->filter()
                ->unique()
                ->values();
            $missingPayrollPeriods = collect($referenceRange['periods'])
                ->diff($obligationPayrolls->pluck('period')->unique())
                ->values()
                ->all();
            if ($obligationPayrolls->isNotEmpty() && $allCurrencies->isEmpty() && $fallbackCurrency) {
                $allCurrencies->push($fallbackCurrency);
            }
            $amounts = [];

            foreach ($allCurrencies as $currency) {
                $employeeAmount = 0.0;
                $employerAmount = 0.0;
                $missingEmployerCodes = [];

                if ($codes->isNotEmpty()) {
                    foreach ($allLines->groupBy('payroll_id') as $payrollLines) {
                        $payroll = $payrollLines->first()?->payroll;
                        if ($payroll?->currency !== $currency) {
                            continue;
                        }

                        $employerCodes = $payrollLines
                            ->filter(fn (PayrollLine $line) => $line->kind === PayrollLine::KIND_TAX_EMPLOYER)
                            ->map(fn (PayrollLine $line) => strtoupper(trim((string) $line->code)))
                            ->all();

                        if ($manualMode) {
                            foreach ($codes as $code) {
                                $tax = $legalTaxesByCode->get($code);
                                if (
                                    $tax
                                    && (float) $tax->employer_rate > 0
                                    && ! in_array($code.'_ER', $employerCodes, true)
                                ) {
                                    $missingEmployerCodes[$code] = true;
                                }
                            }
                        }

                        foreach ($payrollLines as $line) {
                            $lineCode = strtoupper(trim((string) $line->code));
                            if (
                                $line->kind === PayrollLine::KIND_TAX_EMPLOYEE
                                && $codes->contains($lineCode)
                            ) {
                                $employeeAmount += (float) $line->amount;
                            } elseif (
                                $line->kind === PayrollLine::KIND_TAX_EMPLOYER
                                && $codes->contains(preg_replace('/_ER$/', '', $lineCode))
                            ) {
                                $employerAmount += (float) $line->amount;
                            } elseif (
                                $line->kind === PayrollLine::KIND_COMPONENT
                                && $codes->contains($lineCode)
                                && $line->source instanceof SalaryComponent
                                && $line->source->is_statutory
                                && $line->source->legal_tax_id
                            ) {
                                $line->source->loadMissing('legalTax');
                                if ($line->source->isDeduction()) {
                                    $employeeAmount += (float) $line->amount;
                                }
                                if (
                                    (float) $line->source->legalTax?->employer_rate > 0
                                    && ! in_array($lineCode.'_ER', $employerCodes, true)
                                ) {
                                    $missingEmployerCodes[$lineCode] = true;
                                }
                            }
                        }
                    }
                }

                $employeeAmount = round($employeeAmount, 2);
                $employerAmount = round($employerAmount, 2);
                $missingEmployerCodes = array_keys($missingEmployerCodes);
                $amountIsComplete = $missingEmployerCodes === [] && $missingPayrollPeriods === [];
                $declaration = $paymentStatuses->get($obligation->id);
                $knownTotal = round($employeeAmount + $employerAmount, 2);
                $paidAmount = (float) ($declaration?->payments
                    ->where('currency', strtoupper($currency))
                    ->sum('amount') ?? 0);
                // Legacy BC: marquage « payé » sans lignes de paiement structurées.
                if ($paidAmount <= 0 && $declaration?->paid_at !== null) {
                    $paidAmount = $knownTotal;
                }
                $remainingAmount = $amountIsComplete
                    ? max(0, round($knownTotal - $paidAmount, 2))
                    : null;
                if (! $amountIsComplete) {
                    $reportComplete = false;
                }
                $amounts[] = [
                    'currency' => $currency,
                    'employee' => $employeeAmount,
                    'employer' => $employerAmount,
                    'known_total' => $knownTotal,
                    'total' => $amountIsComplete ? $knownTotal : null,
                    'paid' => round($paidAmount, 2),
                    'remaining' => $remainingAmount,
                    'is_complete' => $amountIsComplete,
                    'missing_employer_codes' => $missingEmployerCodes,
                    'missing_payroll_periods' => $missingPayrollPeriods,
                ];

                $totals[$currency] ??= ['employee' => 0.0, 'employer' => 0.0, 'paid' => 0.0];
                $totals[$currency]['employee'] += $employeeAmount;
                $totals[$currency]['employer'] += $employerAmount;
                $totals[$currency]['paid'] += $paidAmount;
            }

            if ($codes->isEmpty()) {
                $reportComplete = false;
            }

            $declaration = $paymentStatuses->get($obligation->id);
            $allCurrenciesPaid = $amounts !== [] && collect($amounts)->every(
                fn (array $amount) => $amount['is_complete'] && $amount['remaining'] <= 0,
            );
            $legacyPaid = $declaration?->paid_at !== null;
            $paidTotal = (float) ($declaration?->payments->sum('amount') ?? 0);
            $paymentStatus = $legacyPaid || $allCurrenciesPaid
                ? 'paid'
                : ($paidTotal > 0 ? 'partial' : 'unpaid');

            return [
                'id' => $obligation->id,
                'code' => $obligation->code,
                'name' => $obligation->name,
                'type' => $obligation->type,
                'authority' => $obligation->authority,
                'frequency' => $obligation->frequency,
                'reference_period_start' => $referenceRange['start']->toDateString(),
                'reference_period_end' => $referenceRange['end']->toDateString(),
                'reference_period_label' => $referenceRange['label'],
                'due_date' => $referenceRange['due_date']->toDateString(),
                'grace_days' => (int) ($obligation->grace_days ?? 0),
                'grace_until' => $referenceRange['due_date']
                    ->copy()
                    ->addDays(max(0, (int) ($obligation->grace_days ?? 0)))
                    ->toDateString(),
                'linked_rule_codes' => $codes->all(),
                'is_calculable' => $codes->isNotEmpty(),
                'is_complete' => $codes->isNotEmpty()
                    && $missingPayrollPeriods === []
                    && collect($amounts)->every(fn (array $amount) => $amount['is_complete']),
                'missing_payroll_periods' => $missingPayrollPeriods,
                'filing' => [
                    'id' => $declaration?->id,
                    'status' => $declaration?->status ?? 'draft',
                    'external_reference' => $declaration?->external_reference,
                    'rejection_reason' => $declaration?->rejection_reason,
                    'generated_at' => $declaration?->generated_at?->toIso8601String(),
                    'submitted_at' => $declaration?->submitted_at?->toIso8601String(),
                    'submitted_by' => $declaration?->submittedBy?->name,
                    'has_file' => $declaration?->file_path !== null,
                ],
                'payment' => [
                    'status' => $paymentStatus,
                    'is_paid' => $paymentStatus === 'paid',
                    'paid_at' => $declaration?->paid_at?->toIso8601String()
                        ?? $declaration?->payments->max('paid_at')?->toIso8601String(),
                    'paid_by' => $declaration?->paidBy?->name,
                    'payments' => $declaration?->payments->map(fn ($payment) => [
                        'id' => $payment->id,
                        'amount' => (float) $payment->amount,
                        'currency' => $payment->currency,
                        'paid_at' => $payment->paid_at?->toIso8601String(),
                        'reference' => $payment->reference,
                        'notes' => $payment->notes,
                        'paid_by' => $payment->paidBy?->name,
                        'has_proof' => $payment->proof_path !== null,
                    ])->values()->all() ?? [],
                ],
                'history' => $declaration?->events
                    ->sortByDesc('created_at')
                    ->take(20)
                    ->map(fn ($event) => [
                        'event' => $event->event,
                        'details' => $event->details ?? [],
                        'user' => $event->user?->name,
                        'created_at' => $event->created_at?->toIso8601String(),
                    ])->values()->all() ?? [],
                'amounts' => $amounts,
            ];
        });

        $totalsByCurrency = collect($totals)
            ->map(fn (array $amount, string $currency) => [
                'currency' => $currency,
                'employee' => round($amount['employee'], 2),
                'employer' => round($amount['employer'], 2),
                'known_total' => round($amount['employee'] + $amount['employer'], 2),
                'total' => $reportComplete ? round($amount['employee'] + $amount['employer'], 2) : null,
                'paid' => round($amount['paid'], 2),
                'remaining' => $reportComplete
                    ? max(0, round($amount['employee'] + $amount['employer'] - $amount['paid'], 2))
                    : null,
                'is_complete' => $reportComplete,
            ])
            ->values();

        return [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'country' => $company->country?->name,
            ],
            'period' => $period,
            'payroll_count' => $payrolls->count(),
            'obligations' => $rows->values()->all(),
            'unmapped_obligations' => $unmappedObligations->all(),
            'totals_by_currency' => $totalsByCurrency->all(),
            'is_complete' => $reportComplete,
            'notice' => 'Montants calculés à partir des bulletins calculés, validés ou payés. Ils ne prouvent pas qu’un règlement a été effectué auprès de l’organisme.',
        ];
    }

    /**
     * @return array{start: Carbon, end: Carbon, due_date: Carbon, periods: list<string>, label: string}|null
     */
    private function referencePeriodFor(ComplianceObligation $obligation, string $duePeriod): ?array
    {
        $dueMonth = Carbon::createFromFormat('Y-m', $duePeriod)->startOfMonth();
        $referenceStart = match ($obligation->frequency) {
            ComplianceObligation::FREQUENCY_MONTHLY => $dueMonth->copy()->subMonthNoOverflow()->startOfMonth(),
            ComplianceObligation::FREQUENCY_QUARTERLY => $dueMonth->copy()->subMonthNoOverflow()->startOfQuarter(),
            ComplianceObligation::FREQUENCY_ANNUAL => $dueMonth->copy()->subYear()->startOfYear(),
            default => null,
        };
        if ($referenceStart === null) {
            return null;
        }

        $expectedReference = match ($obligation->frequency) {
            ComplianceObligation::FREQUENCY_MONTHLY => ComplianceObligation::REF_PREVIOUS_MONTH,
            ComplianceObligation::FREQUENCY_QUARTERLY => ComplianceObligation::REF_PREVIOUS_QUARTER,
            ComplianceObligation::FREQUENCY_ANNUAL => ComplianceObligation::REF_PREVIOUS_YEAR,
        };
        if ($obligation->reference_period !== $expectedReference) {
            return null;
        }

        $referenceEnd = match ($obligation->frequency) {
            ComplianceObligation::FREQUENCY_MONTHLY => $referenceStart->copy()->endOfMonth(),
            ComplianceObligation::FREQUENCY_QUARTERLY => $referenceStart->copy()->endOfQuarter(),
            ComplianceObligation::FREQUENCY_ANNUAL => $referenceStart->copy()->endOfYear(),
        };
        $rule = $obligation->due_rule ?? [
            'type' => 'fixed_day_next_month',
            'day' => $obligation->deadline_day_of_month ?? 15,
        ];
        $dueDate = match ($rule['type'] ?? null) {
            'fixed_day_next_month' => $referenceEnd->copy()
                ->addMonthNoOverflow()
                ->day(min((int) ($rule['day'] ?? $obligation->deadline_day_of_month ?? 15), $referenceEnd->copy()->addMonthNoOverflow()->daysInMonth)),
            'end_of_month_next_month' => $referenceEnd->copy()->addMonthNoOverflow()->endOfMonth(),
            'fixed_day' => $this->fixedDayDueDate($obligation, $rule, $referenceEnd),
            default => null,
        };

        if ($dueDate === null || $dueDate->format('Y-m') !== $duePeriod) {
            return null;
        }

        $periods = [];
        for ($cursor = $referenceStart->copy()->startOfMonth(); $cursor <= $referenceEnd; $cursor->addMonth()) {
            $periods[] = $cursor->format('Y-m');
        }
        $label = match ($obligation->frequency) {
            ComplianceObligation::FREQUENCY_MONTHLY => $referenceStart->copy()->locale('fr')->translatedFormat('F Y'),
            ComplianceObligation::FREQUENCY_QUARTERLY => 'T'.$referenceStart->quarter.' '.$referenceStart->year,
            ComplianceObligation::FREQUENCY_ANNUAL => (string) $referenceStart->year,
        };

        return [
            'start' => $referenceStart,
            'end' => $referenceEnd,
            'due_date' => $dueDate,
            'periods' => $periods,
            'label' => $label,
        ];
    }

    private function hasSupportedReferencePeriod(ComplianceObligation $obligation): bool
    {
        return match ($obligation->frequency) {
            ComplianceObligation::FREQUENCY_MONTHLY => $obligation->reference_period === ComplianceObligation::REF_PREVIOUS_MONTH,
            ComplianceObligation::FREQUENCY_QUARTERLY => $obligation->reference_period === ComplianceObligation::REF_PREVIOUS_QUARTER,
            ComplianceObligation::FREQUENCY_ANNUAL => $obligation->reference_period === ComplianceObligation::REF_PREVIOUS_YEAR,
            default => false,
        };
    }

    /** @param array<string, mixed> $rule */
    private function fixedDayDueDate(ComplianceObligation $obligation, array $rule, Carbon $referenceEnd): Carbon
    {
        $month = (int) ($rule['month'] ?? $referenceEnd->month);
        $year = $obligation->frequency === ComplianceObligation::FREQUENCY_ANNUAL
            ? $referenceEnd->year + 1
            : $referenceEnd->year;
        if (
            $obligation->frequency !== ComplianceObligation::FREQUENCY_ANNUAL
            && $month <= $referenceEnd->month
        ) {
            $year++;
        }
        $day = min((int) ($rule['day'] ?? 1), Carbon::create($year, $month, 1)->daysInMonth);

        return Carbon::create($year, $month, $day)->startOfDay();
    }
}
