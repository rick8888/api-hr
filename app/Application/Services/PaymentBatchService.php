<?php

declare(strict_types=1);

namespace App\Application\Services;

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
 * Le fichier exporté est un CSV générique à adapter au format de la banque
 * ou de l'opérateur (Rawbank, Equity BCDC, M-Pesa B2C, Airtel Money…).
 */
final class PaymentBatchService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollService $payrolls,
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
     * @return array{batches: list<PaymentBatch>, skipped: list<array{employee_id: int, matricule: string, reason: string}>}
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

        $skipped = [];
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

        return ['batches' => $batches, 'skipped' => $skipped];
    }

    /**
     * Fichier de paiement (CSV « ; », UTF-8 avec BOM) et passage du lot en « exporté ».
     *
     * @return array{filename: string, mime: string, content: string}
     */
    public function exportForActor(User $actor, PaymentBatch $batch): array
    {
        $this->scope->ensureOwnsCompany($actor, $batch->company_id);
        if ($batch->status === PaymentBatch::STATUS_CANCELLED) {
            throw new PayrollException('Ce lot de paiement est annulé.');
        }

        $headers = match ($batch->method) {
            PaymentBatch::METHOD_MOBILE_MONEY => ['Numero', 'Operateur', 'Montant', 'Devise', 'Beneficiaire', 'Reference'],
            PaymentBatch::METHOD_BANK => ['Beneficiaire', 'Compte', 'Montant', 'Devise', 'Reference'],
            default => ['Beneficiaire', 'Montant', 'Devise', 'Reference', 'Signature'],
        };

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $headers, ';');
        foreach ($batch->items()->orderBy('beneficiary_name')->get() as $item) {
            $amount = number_format((float) $item->amount, 2, '.', '');
            fputcsv($handle, match ($batch->method) {
                PaymentBatch::METHOD_MOBILE_MONEY => [$item->account, $item->operator, $amount, $item->currency, $item->beneficiary_name, $item->reference],
                PaymentBatch::METHOD_BANK => [$item->beneficiary_name, $item->account, $amount, $item->currency, $item->reference],
                default => [$item->beneficiary_name, $amount, $item->currency, $item->reference, ''],
            }, ';');
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        if ($batch->status === PaymentBatch::STATUS_DRAFT) {
            $batch->update(['status' => PaymentBatch::STATUS_EXPORTED, 'exported_at' => now()]);
        }

        return [
            'filename' => sprintf('paiement-%s-%s%s-%s.csv', $batch->period, $batch->method, $batch->operator ? '-'.$batch->operator : '', strtolower($batch->currency)),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
        ];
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
