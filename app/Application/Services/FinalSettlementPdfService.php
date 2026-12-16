<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Payroll\Models\FinalSettlement;
use App\Domain\Payroll\Models\Payroll;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDF du décompte final (solde de tout compte) : détail des indemnités de
 * rupture, rappel du net versé sur le bulletin de sortie et zone de signature.
 */
final class FinalSettlementPdfService
{
    private const REASON_LABELS = [
        FinalSettlement::REASON_RESIGNATION => 'Démission',
        FinalSettlement::REASON_DISMISSAL => 'Licenciement',
        FinalSettlement::REASON_MUTUAL => "Rupture d'un commun accord",
        FinalSettlement::REASON_END_OF_CONTRACT => 'Fin de contrat',
        FinalSettlement::REASON_RETIREMENT => 'Départ à la retraite',
        FinalSettlement::REASON_DEATH => 'Décès',
    ];

    private const STATUS_WATERMARKS = [
        FinalSettlement::STATUS_DRAFT => 'BROUILLON',
        FinalSettlement::STATUS_CANCELLED => 'ANNULÉ',
    ];

    public function __construct(private readonly TenantCompanyScope $scope) {}

    public function downloadForActor(User $actor, FinalSettlement $settlement): Response
    {
        $this->scope->ensureOwnsCompany($actor, $settlement->company_id);

        $data = $this->build($settlement);

        return Pdf::loadView('final-settlements.receipt', ['s' => $data])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->download($data['filename'].'.pdf');
    }

    /** @return array<string, mixed> */
    public function build(FinalSettlement $settlement): array
    {
        $settlement->loadMissing(['employee.company.country']);
        $employee = $settlement->employee;
        $company = $employee?->company;
        $currency = (string) $settlement->currency;
        $details = is_array($settlement->details) ? $settlement->details : [];
        $settings = is_array($company?->settings) ? $company->settings : [];
        $legal = is_array($settings['legal'] ?? null) ? $settings['legal'] : $settings;

        $exitPayroll = Payroll::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $settlement->employee_id)
            ->where('period', $settlement->payroll_period)
            ->latest('id')
            ->first();

        $dailyRate = (float) $settlement->daily_rate;
        $rows = array_values(array_filter([
            $this->row(
                'Indemnité compensatrice de préavis',
                $settlement->notice_worked ? __('Préavis exécuté') : $this->days((float) $settlement->notice_days).' × '.$this->money($dailyRate, $currency),
                (float) $settlement->notice_indemnity,
                $currency,
            ),
            $this->row(
                'Indemnité compensatrice de congés payés',
                $this->days((float) $settlement->leave_days).' × '.$this->money($dailyRate, $currency),
                (float) $settlement->leave_indemnity,
                $currency,
            ),
            $this->row('Indemnité de licenciement', '', (float) $settlement->severance_indemnity, $currency),
            $this->row('Autres sommes dues', (string) ($settlement->notes ?? ''), (float) $settlement->other_amount, $currency),
        ]));

        $name = trim(($employee?->first_name ?? '').' '.($employee?->last_name ?? ''));

        return [
            'filename' => preg_replace('/[^A-Za-z0-9._-]/', '_', sprintf(
                'solde-de-tout-compte-%s-%s',
                $employee?->matricule ?: $settlement->employee_id,
                $settlement->termination_date?->format('Ymd') ?? $settlement->id,
            )),
            'watermark' => isset(self::STATUS_WATERMARKS[$settlement->status]) ? __(self::STATUS_WATERMARKS[$settlement->status]) : null,
            'company' => [
                'name' => (string) ($company?->legal_name ?: $company?->name ?: ''),
                'address' => (string) ($company?->address ?? ''),
                'tax_id' => trim((string) ($legal['nif'] ?? $company?->tax_id ?? '')),
                'registration' => trim((string) ($company?->registration_number ?? '')),
                'cnss' => trim((string) ($legal['cnss'] ?? $legal['cnss_number'] ?? $legal['cnss_affiliation_number'] ?? '')),
                'city' => $this->city($legal, (string) ($company?->address ?? '')),
            ],
            'employee' => [
                'name' => $name !== '' ? mb_strtoupper($name) : '—',
                'matricule' => (string) ($employee?->matricule ?? ''),
                'job_title' => (string) ($employee?->job_title ?? ''),
                'ssn' => (string) ($employee?->social_security_number ?? ''),
                'hired_at' => $employee?->hired_at?->format('d/m/Y') ?? '—',
            ],
            'termination_date' => $settlement->termination_date?->format('d/m/Y') ?? '—',
            'reason' => __(self::REASON_LABELS[$settlement->reason] ?? (string) $settlement->reason),
            'seniority' => $this->seniority((float) $settlement->seniority_years),
            'reference_salary' => $this->money((float) $settlement->average_monthly_salary, $currency),
            'reference_source' => $this->referenceSource($details),
            'daily_rate' => $this->money($dailyRate, $currency),
            'rows' => $rows,
            'total_gross' => $this->money((float) $settlement->total_gross, $currency),
            'currency' => $currency,
            'payroll_period' => (string) $settlement->payroll_period,
            'exit_payroll' => $exitPayroll ? [
                'gross' => $this->money((float) $exitPayroll->gross, (string) $exitPayroll->currency),
                'deductions' => $this->money((float) $exitPayroll->total_deductions, (string) $exitPayroll->currency),
                'net' => $this->money((float) $exitPayroll->net, (string) $exitPayroll->currency),
                'net_payment' => $exitPayroll->payment_currency
                    && strtoupper((string) $exitPayroll->payment_currency) !== strtoupper((string) $exitPayroll->currency)
                    && $exitPayroll->net_payment !== null
                        ? $this->money((float) $exitPayroll->net_payment, (string) $exitPayroll->payment_currency)
                        : null,
                'status' => (string) $exitPayroll->status,
            ] : null,
            'rules_note' => (string) (($details['rules'] ?? [])['description'] ?? ''),
            'validated_at' => $settlement->validated_at?->format('d/m/Y') ?? null,
            'issued_at' => now()->format('d/m/Y'),
        ];
    }

    /** @return array{label: string, basis: string, amount: string}|null */
    private function row(string $label, string $basis, float $amount, string $currency): ?array
    {
        if ($amount <= 0) {
            return null;
        }

        return ['label' => __($label), 'basis' => $basis, 'amount' => $this->money($amount, $currency)];
    }

    /** @param array<string, mixed> $details */
    private function referenceSource(array $details): string
    {
        $breakdown = (array) ($details['salary_reference'] ?? []);
        $months = count((array) ($breakdown['history_months'] ?? []));

        return match ($details['salary_reference_source'] ?? null) {
            'payroll_history' => __('Moyenne des :months dernier(s) mois complets', ['months' => $months]),
            'contract_base' => __('Salaire de base contractuel'),
            default => '',
        };
    }

    /** Ville de signature : paramètre légal, sinon dernier segment de l'adresse. */
    private function city(array $legal, string $address): string
    {
        $city = trim((string) ($legal['city'] ?? ''));
        if ($city !== '') {
            return $city;
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|,/', $address) ?: [])));

        return $parts === [] ? '' : (string) end($parts);
    }

    private function seniority(float $years): string
    {
        $whole = (int) floor($years);
        $months = (int) round(($years - $whole) * 12);
        if ($months === 12) {
            $whole++;
            $months = 0;
        }

        $parts = [];
        if ($whole > 0) {
            $parts[] = trans_choice(':count an|:count ans', $whole, ['count' => $whole]);
        }
        if ($months > 0) {
            $parts[] = __(':count mois', ['count' => $months]);
        }

        return $parts === [] ? __('moins d’un mois') : implode(' ', $parts);
    }

    private function days(float $days): string
    {
        return rtrim(rtrim(number_format($days, 2, ',', ' '), '0'), ',').' '.__('j');
    }

    private function money(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', ' ').' '.strtoupper($currency);
    }
}
