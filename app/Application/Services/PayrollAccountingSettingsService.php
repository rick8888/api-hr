<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Comptes comptables de la société (2.1) : surcharges du plan du pays, gardées
 * dans settings.accounting et lues par PayrollAccountingExportService.
 */
final class PayrollAccountingSettingsService
{
    /** Lignes de bulletin qui donnent lieu à une écriture. */
    private const POSTED_KINDS = [
        PayrollLine::KIND_COMPONENT,
        PayrollLine::KIND_MODIFIER,
        PayrollLine::KIND_TAX_EMPLOYEE,
        PayrollLine::KIND_TAX_EMPLOYER,
    ];

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollAccountingExportService $export,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function showForActor(User $actor, ?int $requestedCompanyId): array
    {
        return $this->present($this->company($actor, $requestedCompanyId));
    }

    /**
     * Remplace les surcharges ; un compte vide ou égal au plan revient au compte du plan.
     *
     * @param  array{journal?: ?string, accounts?: array<string, ?string>, codes?: list<array{code: string, account: string}>}  $data
     * @return array<string, mixed>
     */
    public function updateForActor(User $actor, ?int $requestedCompanyId, array $data): array
    {
        $company = $this->company($actor, $requestedCompanyId);
        [, $plan] = $this->export->planForCompany($company);

        $accounts = [];
        foreach ((array) ($data['accounts'] ?? []) as $key => $number) {
            if (! isset($plan['accounts'][$key])) {
                throw new PayrollException("Compte « {$key} » inconnu du plan comptable.");
            }
            $number = trim((string) $number);
            if ($number !== '' && $number !== (string) $plan['accounts'][$key]['number']) {
                $accounts[$key] = $number;
            }
        }

        $codes = [];
        foreach ((array) ($data['codes'] ?? []) as $row) {
            $codes[strtoupper(trim((string) $row['code']))] = trim((string) $row['account']);
        }
        ksort($codes);

        $journal = trim((string) ($data['journal'] ?? ''));
        $accounting = array_filter([
            'journal' => $journal !== '' && $journal !== (string) ($plan['journal'] ?? '') ? $journal : null,
            'accounts' => $accounts,
            'codes' => $codes,
        ]);

        DB::transaction(function () use ($company, $accounting, $actor) {
            // Relecture verrouillée : les autres réglages de la société ne sont pas écrasés.
            $locked = Company::query()->lockForUpdate()->findOrFail($company->id);
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $previous = $settings['accounting'] ?? [];
            $settings['accounting'] = $accounting;
            $locked->update(['settings' => $settings]);
            $this->audit->log('payroll.accounting_settings_updated', $locked, [
                'previous' => $previous,
                'current' => $accounting,
            ], 'payroll.accounting', $actor->id);
        });

        return $this->present($company->refresh()->load('country'));
    }

    /** @return array<string, mixed> */
    private function present(Company $company): array
    {
        [$name, $plan] = $this->export->planForCompany($company);
        $settings = (array) (($company->settings ?? [])['accounting'] ?? []);

        $accounts = [];
        foreach ((array) ($plan['accounts'] ?? []) as $key => $account) {
            $accounts[] = [
                'key' => (string) $key,
                'label' => (string) $account['label'],
                'default' => (string) $account['number'],
                'number' => isset($settings['accounts'][$key]) ? (string) $settings['accounts'][$key] : null,
            ];
        }
        $codes = [];
        foreach ((array) ($settings['codes'] ?? []) as $code => $account) {
            $codes[] = ['code' => (string) $code, 'account' => (string) $account];
        }

        return [
            'plan' => $name,
            'plan_note' => (string) ($plan['description'] ?? ''),
            'journal' => isset($settings['journal']) ? (string) $settings['journal'] : null,
            'default_journal' => (string) ($plan['journal'] ?? 'SAL'),
            'accounts' => $accounts,
            'codes' => $codes,
            'available_codes' => $this->availableCodes((int) $company->id),
        ];
    }

    /**
     * Rubriques du catalogue et des bulletins de la société.
     *
     * @return list<array{code: string, label: string}>
     */
    private function availableCodes(int $companyId): array
    {
        $used = PayrollLine::query()
            ->join('payrolls', 'payrolls.id', '=', 'payroll_lines.payroll_id')
            ->where('payrolls.company_id', $companyId)
            ->whereIn('payroll_lines.kind', self::POSTED_KINDS)
            ->groupBy('payroll_lines.code')
            ->selectRaw('payroll_lines.code as code, max(payroll_lines.label) as label')
            ->pluck('label', 'code');
        $catalogue = SalaryComponent::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->pluck('name', 'code');

        $codes = [];
        foreach ([$used, $catalogue] as $source) {
            foreach ($source as $code => $label) {
                $code = strtoupper((string) $code);
                $codes[$code] = ['code' => $code, 'label' => (string) $label];
            }
        }
        ksort($codes);

        return array_values($codes);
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
