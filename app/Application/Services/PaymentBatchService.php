<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Services\Payment\PaymentFileFormats;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payment\Models\PaymentBatch;
use App\Domain\Payment\Models\PaymentBatchItem;
use App\Domain\Payroll\Models\Payroll;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lots de paiement des salaires (virement bancaire, Mobile Money, espèces).
 *
 * Un lot regroupe les paies VALIDÉES d'une période, pour un mode de paiement,
 * une devise (devise de paiement : net reconverti, ex. USD) et, en Mobile Money,
 * un opérateur — les fichiers de paiement de masse étant propres à chaque opérateur.
 * Le fichier exporté suit le format choisi (voir PaymentFileFormats : ISO 20022,
 * M-Pesa, Airtel Money, Orange Money, Rawbank, Equity BCDC ou format de la société).
 */
final class PaymentBatchService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollService $payrolls,
        private readonly PaymentFileFormats $formats,
    ) {}

    /** @return Collection<int, PaymentBatch> */
    public function listForActor(User $actor, ?int $requestedCompanyId, ?string $period = null): Collection
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);

        return PaymentBatch::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->when($period, fn ($q, $p) => $q->where('period', $p))
            ->orderByDesc('period')
            ->orderByDesc('id')
            ->get();
    }

    public function showForActor(User $actor, PaymentBatch $batch): PaymentBatch
    {
        $this->scope->ensureOwnsCompany($actor, $batch->company_id);

        return $batch->load('items');
    }

    /**
     * Prépare les lots de la période pour un mode de paiement.
     *
     * @return array{batches: list<PaymentBatch>, skipped: list<array{employee_id: int, matricule: string, reason: string}>, warnings: list<array{employee_id: int, matricule: string, reason: string}>}
     */
    public function prepareForActor(User $actor, ?int $requestedCompanyId, string $period, string $method, ?string $operator = null): array
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id) pour préparer un lot de paiement.');
        }

        $alreadyBatched = PaymentBatchItem::query()
            ->whereHas('batch', fn ($q) => $q->where('company_id', $companyId)->where('status', '!=', PaymentBatch::STATUS_CANCELLED))
            ->pluck('payroll_id')
            ->all();

        $payrolls = Payroll::query()
            ->with('employee')
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->where('status', Payroll::STATUS_VALIDATED)
            ->whereNotIn('id', $alreadyBatched)
            ->get()
            ->filter(fn (Payroll $p) => $p->employee !== null
                && ($p->employee->payment_method ?: PaymentBatch::METHOD_BANK) === $method);

        $isDrc = Company::query()->with('country')->find($companyId)?->country?->code === 'CD';
        $skipped = [];
        $warnings = [];
        $groups = [];
        foreach ($payrolls as $payroll) {
            $employee = $payroll->employee;
            [$account, $employeeOperator, $missing] = $this->beneficiaryAccount($employee, $method);

            if ($missing !== null) {
                $skipped[] = ['employee_id' => $employee->id, 'matricule' => (string) $employee->matricule, 'reason' => $missing];
                continue;
            }
            if ($operator !== null && $employeeOperator !== $operator) {
                continue;
            }
            // RDC : numéro au format 243 + 9 chiffres ; préfixe cohérent avec l'opérateur.
            if ($isDrc && $method === PaymentBatch::METHOD_MOBILE_MONEY) {
                $msisdn = PaymentFileFormats::drcMsisdn((string) $account);
                if ($msisdn === null) {
                    $skipped[] = ['employee_id' => $employee->id, 'matricule' => (string) $employee->matricule, 'reason' => "Numéro Mobile Money invalide pour la RDC : {$account}."];
                    continue;
                }
                $prefixes = PaymentFileFormats::DRC_PREFIXES[$employeeOperator] ?? null;
                if ($prefixes !== null && ! in_array(substr($msisdn, 3, 2), $prefixes, true)) {
                    $warnings[] = ['employee_id' => $employee->id, 'matricule' => (string) $employee->matricule, 'reason' => "Le numéro {$account} ne semble pas être un numéro {$employeeOperator} : vérifiez l'opérateur."];
                }
            }

            $amount = round((float) ($payroll->net_payment ?? $payroll->net), 2);
            if ($amount <= 0) {
                $skipped[] = ['employee_id' => $employee->id, 'matricule' => (string) $employee->matricule, 'reason' => 'Net à payer nul ou négatif.'];
                continue;
            }

            $currency = strtoupper((string) ($payroll->payment_currency ?: $payroll->currency));
            $key = $currency.'|'.($employeeOperator ?? '');
            $groups[$key][] = [
                'payroll_id' => $payroll->id,
                'employee_id' => $employee->id,
                'beneficiary_name' => trim($employee->first_name.' '.$employee->last_name),
                'account' => $account,
                'operator' => $employeeOperator,
                'amount' => $amount,
                'currency' => $currency,
                'reference' => sprintf('SAL-%s-%s', str_replace('-', '', $period), $employee->matricule),
            ];
        }

        $batches = DB::transaction(function () use ($groups, $companyId, $period, $method, $actor) {
            $created = [];
            foreach ($groups as $key => $items) {
                [$currency, $groupOperator] = explode('|', $key);
                $batch = PaymentBatch::query()->create([
                    'company_id' => $companyId,
                    'period' => $period,
                    'method' => $method,
                    'operator' => $groupOperator !== '' ? $groupOperator : null,
                    'currency' => $currency,
                    'items_count' => count($items),
                    'total_amount' => round(array_sum(array_column($items, 'amount')), 2),
                    'status' => PaymentBatch::STATUS_DRAFT,
                    'created_by' => $actor->id,
                ]);
                $batch->items()->createMany($items);
                $created[] = $batch->load('items');
            }

            return $created;
        });

        return ['batches' => $batches, 'skipped' => $skipped, 'warnings' => $warnings];
    }

    /**
     * Fichier de paiement au format choisi (sinon format par défaut de la société
     * pour ce mode / opérateur) ; le lot passe « exporté ».
     *
     * @return array{filename: string, mime: string, content: string}
     */
    public function exportForActor(User $actor, PaymentBatch $batch, ?string $format = null): array
    {
        $this->scope->ensureOwnsCompany($actor, $batch->company_id);
        if ($batch->status === PaymentBatch::STATUS_CANCELLED) {
            throw new PayrollException('Ce lot de paiement est annulé.');
        }

        $company = Company::query()->findOrFail($batch->company_id);
        $file = $this->formats->render($company, $batch, $format ?: PaymentFileFormats::defaultKey($company, $batch));

        if ($batch->status === PaymentBatch::STATUS_DRAFT) {
            $batch->update(['status' => PaymentBatch::STATUS_EXPORTED, 'exported_at' => now()]);
        }

        return $file;
    }

    /** Confirme l'exécution du lot : toutes ses paies passent « payées ». */
    public function markPaidForActor(User $actor, PaymentBatch $batch): PaymentBatch
    {
        $this->scope->ensureOwnsCompany($actor, $batch->company_id);
        if (! in_array($batch->status, [PaymentBatch::STATUS_DRAFT, PaymentBatch::STATUS_EXPORTED], true)) {
            throw new PayrollException('Seul un lot en brouillon ou exporté peut être marqué payé.');
        }

        return DB::transaction(function () use ($actor, $batch) {
            foreach ($batch->items()->with('payroll')->get() as $item) {
                $payroll = $item->payroll;
                if ($payroll !== null && $payroll->status === Payroll::STATUS_VALIDATED) {
                    $this->payrolls->updateStatus($payroll, Payroll::STATUS_PAID, $actor->id, [
                        'reason' => "Lot de paiement #{$batch->id}",
                    ]);
                }
            }

            $batch->update(['status' => PaymentBatch::STATUS_PAID, 'paid_at' => now()]);

            return $batch->refresh()->load('items');
        });
    }

    public function cancelForActor(User $actor, PaymentBatch $batch): PaymentBatch
    {
        $this->scope->ensureOwnsCompany($actor, $batch->company_id);
        if ($batch->status === PaymentBatch::STATUS_PAID) {
            throw new PayrollException('Un lot payé ne peut pas être annulé.');
        }

        $batch->update(['status' => PaymentBatch::STATUS_CANCELLED]);

        return $batch->refresh();
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null} [compte, opérateur, motif d'exclusion]
     */
    private function beneficiaryAccount(Employee $employee, string $method): array
    {
        return match ($method) {
            PaymentBatch::METHOD_BANK => trim((string) $employee->bank_account) !== ''
                ? [trim((string) $employee->bank_account), null, null]
                : [null, null, 'Compte bancaire manquant.'],
            PaymentBatch::METHOD_MOBILE_MONEY => trim((string) $employee->mobile_money_number) !== '' && trim((string) $employee->mobile_money_operator) !== ''
                ? [preg_replace('/\s+/', '', (string) $employee->mobile_money_number), (string) $employee->mobile_money_operator, null]
                : [null, null, 'Numéro ou opérateur Mobile Money manquant.'],
            default => [null, null, null],
        };
    }
}
