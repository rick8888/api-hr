<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Platform\Models\CountryRuleSet;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Carbon\Carbon;

/**
 * Export comptable de la paie (journal de salaires) selon un plan de comptes
 * par pays (SYSCOHADA pour l'espace OHADA).
 *
 * Écriture d'un mois, par salarié :
 *   D 661x/662x/663x  gains (selon nature et personnel national / non national)
 *   D 664x/641x       charges patronales
 *   C 431x/438x/44xx  cotisations salariales et patronales, impôts retenus
 *   C 421             autres retenues (avances, prêts)
 *   C 422             net à payer (compte auxiliaire = matricule)
 *
 * Les comptes par défaut viennent de database/data/accounting-plans.json et se
 * surchargent par société : settings.accounting.accounts[clé] = numéro et
 * settings.accounting.codes[CODE_RUBRIQUE] = numéro.
 */
final class PayrollAccountingExportService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly CountryRuleSetService $countryRules,
    ) {}

    /**
     * @return array{
     *     company: array{id: int, name: string},
     *     period: string,
     *     plan: string,
     *     journal: string,
     *     entry_date: string,
     *     piece: string,
     *     currency: string,
     *     entries: list<array{account: string, auxiliary: ?string, label: string, debit: float, credit: float}>,
     *     totals: array{debit: float, credit: float, balanced: bool},
     *     payrolls_included: int,
     *     warnings: list<string>,
     *     plan_note: string
     * }
     */
    public function buildForActor(User $actor, ?int $requestedCompanyId, string $period): array
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id) pour l\'export comptable.');
        }

        $company = Company::query()->with('country')->findOrFail($companyId);

        return $this->build($company, $period);
    }

    /** @return array<string, mixed> */
    public function build(Company $company, string $period): array
    {
        $countryCode = strtoupper((string) ($company->country?->code ?? ''));
        $periodEnd = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth();
        [$planName, $plan] = $this->planFor($countryCode, $periodEnd->toDateString());
        $settings = (array) (($company->settings ?? [])['accounting'] ?? []);
        $journal = (string) ($settings['journal'] ?? $plan['journal'] ?? 'SAL');
        $piece = $journal.'-'.str_replace('-', '', $period);

        $payrolls = Payroll::query()
            ->withoutGlobalScopes()
            ->with(['lines', 'employee'])
            ->where('company_id', $company->id)
            ->where('period', $period)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->orderBy('employee_id')
            ->get();

        $warnings = [];
        $pending = Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('period', $period)
            ->whereNotIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID, Payroll::STATUS_CANCELLED])
            ->count();
        if ($pending > 0) {
            $warnings[] = "{$pending} bulletin(s) non validé(s) exclu(s) de l'export.";
        }
        if ($payrolls->isEmpty()) {
            $warnings[] = 'Aucun bulletin validé ou payé sur la période.';
        }

        /** @var array<string, array{account: string, auxiliary: ?string, label: string, debit: float, credit: float}> $entries */
        $entries = [];
        $currencies = [];

        foreach ($payrolls as $payroll) {
            $employee = $payroll->employee;
            $foreign = $this->isForeign($employee, $countryCode);
            $matricule = (string) ($employee?->matricule ?? $payroll->employee_id);
            $currencies[(string) $payroll->currency] = true;
            $earnings = 0.0;
            $deductions = 0.0;

            foreach ($payroll->lines as $line) {
                $amount = round((float) $line->amount, 2);
                if ($amount == 0.0 || $line->kind === PayrollLine::KIND_SUMMARY) {
                    continue;
                }
                $code = strtoupper((string) $line->code);

                if ($line->kind === PayrollLine::KIND_TAX_EMPLOYEE) {
                    $rule = $this->taxRule($plan, $code);
                    $account = $this->codeOverride($settings, $code)
                        ?? $this->resolve($plan, $settings, $rule['employee_credit'], $foreign);
                    $this->add($entries, $account, null, 0.0, $amount);
                    $deductions += $amount;

                    continue;
                }

                if ($line->kind === PayrollLine::KIND_TAX_EMPLOYER) {
                    $baseCode = (string) preg_replace('/_ER$/', '', $code);
                    $rule = $this->taxRule($plan, $baseCode);
                    $expense = $this->codeOverride($settings, $code)
                        ?? $this->resolve($plan, $settings, $rule['employer_expense'], $foreign);
                    $credit = $this->resolve($plan, $settings, $rule['employer_credit'], $foreign);
                    $this->add($entries, $expense, null, $amount, 0.0);
                    $this->add($entries, $credit, null, 0.0, $amount);

                    continue;
                }

                if (! $line->affects_net) {
                    // Avantage en nature / ligne informative : pas de flux financier.
                    if ($line->type === PayrollLine::TYPE_EARNING && $line->affects_gross) {
                        $warnings[] = "{$matricule} : rubrique {$code} (avantage en nature) non comptabilisée.";
                    }

                    continue;
                }

                if ($line->type === PayrollLine::TYPE_EARNING) {
                    $account = $this->codeOverride($settings, $code)
                        ?? $this->resolve($plan, $settings, $this->earningKey($plan, $code), $foreign);
                    $this->add($entries, $account, null, $amount, 0.0);
                    $earnings += $amount;
                } elseif ($line->type === PayrollLine::TYPE_DEDUCTION) {
                    // Avances, prêts… : compte de tiers du salarié (auxiliaire = matricule)
                    // sauf compte imposé pour la rubrique.
                    $override = $this->codeOverride($settings, $code);
                    $account = $override ?? $this->resolve($plan, $settings, 'personnel_advances', $foreign);
                    $this->add($entries, $account, $override === null ? $matricule : null, 0.0, $amount);
                    $deductions += $amount;
                }
            }

            $net = round((float) $payroll->net, 2);
            $this->add($entries, $this->resolve($plan, $settings, 'personnel_payable', $foreign), $matricule, 0.0, $net);

            $gap = round($earnings - $deductions - $net, 2);
            if (abs($gap) >= 0.01) {
                $warnings[] = sprintf('%s : écart de %s entre gains - retenues et net à payer.', $matricule, number_format($gap, 2, ',', ' '));
            }
        }

        if (count($currencies) > 1) {
            $warnings[] = 'Bulletins en plusieurs devises sur la période : '.implode(', ', array_keys($currencies)).'.';
        }

        $labels = $this->labels($plan, $settings);
        $rows = [];
        foreach ($entries as $entry) {
            $entry['debit'] = round($entry['debit'], 2);
            $entry['credit'] = round($entry['credit'], 2);
            // Un même compte peut être à la fois débité et crédité : on présente le solde.
            $balance = round($entry['debit'] - $entry['credit'], 2);
            $entry['debit'] = $balance > 0 ? $balance : 0.0;
            $entry['credit'] = $balance < 0 ? -$balance : 0.0;
            if ($entry['debit'] == 0.0 && $entry['credit'] == 0.0) {
                continue;
            }
            $entry['label'] = ($labels[$entry['account']] ?? 'Compte '.$entry['account'])
                .($entry['auxiliary'] ? ' — '.$entry['auxiliary'] : '')
                .' — paie '.$period;
            $rows[] = $entry;
        }
        usort($rows, fn (array $a, array $b) => [$a['debit'] > 0 ? 0 : 1, $a['account'], (string) $a['auxiliary']]
            <=> [$b['debit'] > 0 ? 0 : 1, $b['account'], (string) $b['auxiliary']]);

        $debit = round(array_sum(array_column($rows, 'debit')), 2);
        $credit = round(array_sum(array_column($rows, 'credit')), 2);
        if (abs($debit - $credit) >= 0.01) {
            $warnings[] = 'Écriture déséquilibrée : vérifier les rubriques signalées.';
        }

        return [
            'company' => ['id' => (int) $company->id, 'name' => (string) ($company->legal_name ?: $company->name)],
            'period' => $period,
            'plan' => $planName,
            'journal' => $journal,
            'entry_date' => $periodEnd->toDateString(),
            'piece' => $piece,
            'currency' => (string) (array_key_first($currencies) ?? $company->currency),
            'entries' => $rows,
            'totals' => ['debit' => $debit, 'credit' => $credit, 'balanced' => abs($debit - $credit) < 0.01],
            'payrolls_included' => $payrolls->count(),
            'warnings' => array_values(array_unique($warnings)),
            'plan_note' => (string) ($plan['description'] ?? ''),
        ];
    }

    /**
     * Fichier CSV « ; » (UTF-8 avec BOM, décimales à virgule) importable dans
     * les logiciels comptables usuels.
     *
     * @return array{filename: string, mime: string, content: string}
     */
    public function csvForActor(User $actor, ?int $requestedCompanyId, string $period): array
    {
        $export = $this->buildForActor($actor, $requestedCompanyId, $period);
        $date = Carbon::parse($export['entry_date'])->format('d/m/Y');
        $number = fn (float $value) => $value == 0.0 ? '' : number_format($value, 2, ',', '');

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['Journal', 'Date', 'Pièce', 'Compte', 'Compte auxiliaire', 'Libellé', 'Débit', 'Crédit', 'Devise'], ';');
        foreach ($export['entries'] as $entry) {
            fputcsv($handle, [
                $export['journal'],
                $date,
                $export['piece'],
                $entry['account'],
                $entry['auxiliary'] ?? '',
                $entry['label'],
                $number($entry['debit']),
                $number($entry['credit']),
                $export['currency'],
            ], ';');
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return [
            'filename' => sprintf('journal-paie-%s-%s.csv', $export['plan'], $period),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
        ];
    }

    /**
     * Plan de comptes du pays de la société.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function planForCompany(Company $company): array
    {
        return $this->planFor(strtoupper((string) ($company->country?->code ?? '')));
    }

    /**
     * Plan en vigueur à la date (version datée de la plateforme, sinon
     * database/data/accounting-plans.json).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function planFor(string $countryCode, ?string $date = null): array
    {
        $plan = $this->countryRules->effective(CountryRuleSet::KIND_ACCOUNTING, $countryCode, $date ?? now()->toDateString());
        if ($plan === null) {
            throw new PayrollException("Aucun plan comptable paramétré pour le pays « {$countryCode} ».");
        }

        return $plan;
    }

    private function isForeign(?Employee $employee, string $countryCode): bool
    {
        if ($employee === null) {
            return false;
        }
        if ($employee->is_expatriate) {
            return true;
        }
        $nationality = strtoupper((string) ($employee->nationality ?? ''));

        return $nationality !== '' && $countryCode !== '' && $nationality !== $countryCode;
    }

    /** @param array<string, mixed> $plan */
    private function earningKey(array $plan, string $code): string
    {
        foreach ((array) ($plan['earning_rules'] ?? []) as $rule) {
            if (preg_match('/'.$rule['pattern'].'/i', $code) === 1) {
                return (string) $rule['account'];
            }
        }

        return (string) ($plan['default_earning_account'] ?? 'other_pay');
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{employee_credit: string, employer_expense: string, employer_credit: string}
     */
    private function taxRule(array $plan, string $code): array
    {
        $default = (array) ($plan['default_tax'] ?? []);
        if (isset($plan['taxes'][$code])) {
            return (array) $plan['taxes'][$code] + $default;
        }
        foreach ((array) ($plan['tax_patterns'] ?? []) as $rule) {
            if (preg_match('/'.$rule['pattern'].'/i', $code) === 1) {
                return $rule + $default;
            }
        }

        return $default;
    }

    /**
     * Clé logique → numéro de compte, avec variante personnel national / non
     * national et surcharge société.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $settings
     */
    private function resolve(array $plan, array $settings, string $key, bool $foreign): string
    {
        $candidates = [$key.($foreign ? '_foreign' : '_national'), $key];
        foreach ($candidates as $candidate) {
            $override = $settings['accounts'][$candidate] ?? null;
            if (is_string($override) && $override !== '') {
                return $override;
            }
            if (isset($plan['accounts'][$candidate]['number'])) {
                return (string) $plan['accounts'][$candidate]['number'];
            }
        }

        throw new PayrollException("Compte comptable « {$key} » absent du plan.");
    }

    /** @param array<string, mixed> $settings */
    private function codeOverride(array $settings, string $code): ?string
    {
        $account = $settings['codes'][$code] ?? null;

        return is_string($account) && $account !== '' ? $account : null;
    }

    /**
     * @param array<string, array{account: string, auxiliary: ?string, label: string, debit: float, credit: float}> $entries
     */
    private function add(array &$entries, string $account, ?string $auxiliary, float $debit, float $credit): void
    {
        $key = $account.'|'.($auxiliary ?? '');
        $entries[$key] ??= ['account' => $account, 'auxiliary' => $auxiliary, 'label' => '', 'debit' => 0.0, 'credit' => 0.0];
        $entries[$key]['debit'] += $debit;
        $entries[$key]['credit'] += $credit;
    }

    /**
     * Libellés par numéro de compte, y compris les comptes propres à la société.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private function labels(array $plan, array $settings): array
    {
        $labels = [];
        foreach ((array) ($plan['accounts'] ?? []) as $account) {
            $labels[(string) $account['number']] = (string) $account['label'];
        }
        foreach ((array) ($settings['accounts'] ?? []) as $key => $number) {
            if (isset($plan['accounts'][$key])) {
                $labels[(string) $number] ??= (string) $plan['accounts'][$key]['label'];
            }
        }

        return $labels;
    }
}
