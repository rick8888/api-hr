<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Domain\Payroll\Models\PayrollRetroAdjustment;
use App\Engines\Exceptions\PayrollException;
use App\Engines\PayrollEngine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rappels rétroactifs : un bulletin validé ou payé (souvent d'une période
 * clôturée) est recalculé avec les données actuelles (augmentation
 * rétroactive, prime oubliée, absence mal saisie…). Le bulletin d'origine
 * n'est jamais modifié : la différence de gains est injectée comme élément
 * variable dans la paie d'une période ouverte.
 *
 *  - écart des gains imposables     → RAPPEL_AAAAMM (cible GROSS : cotisations + IPR du mois de versement)
 *  - écart des gains non imposables → RAPPEL_NI_AAAAMM (cible NET)
 *
 * Un écart négatif devient une retenue (trop-perçu). Les rappels déjà
 * appliqués pour la même période d'origine sont déduits, pour ne jamais payer
 * deux fois la même différence.
 *
 * [À VALIDER] Le rappel est soumis aux cotisations et à l'IPR du mois de
 * versement (pas de reliquidation de l'impôt du mois d'origine).
 */
final class PayrollRetroAdjustmentService
{
    public const RULE_NOTE = '[À VALIDER] Rappel imposé et cotisé dans le mois de versement, sans reliquidation de l\'IPR du mois d\'origine.';

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollEngine $engine,
        private readonly PayrollService $payrolls,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, PayrollRetroAdjustment> */
    public function listForActor(User $actor, ?int $requestedCompanyId, ?string $period = null): Collection
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id).');
        }

        return PayrollRetroAdjustment::query()
            ->withoutGlobalScopes()
            ->with('employee:id,matricule,first_name,last_name')
            ->where('company_id', $companyId)
            ->when($period, fn ($q) => $q->where(fn ($q2) => $q2->where('source_period', $period)->orWhere('target_period', $period)))
            ->orderByDesc('id')
            ->get();
    }

    /** @return array<string, mixed> */
    public function previewForActor(User $actor, Employee $employee, string $sourcePeriod): array
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return $this->compute($employee, $sourcePeriod);
    }

    public function applyForActor(User $actor, Employee $employee, string $sourcePeriod, string $targetPeriod, ?string $reason): PayrollRetroAdjustment
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        $this->ensureTargetPeriod((int) $employee->company_id, $sourcePeriod, $targetPeriod);
        $locked = $this->lockedTargetReason($employee, $targetPeriod);
        if ($locked !== null) {
            throw new PayrollException($locked);
        }
        $targetPayroll = $this->payrollOf($employee, $targetPeriod);

        $result = $this->compute($employee, $sourcePeriod);
        if ($result['delta_taxable'] == 0.0 && $result['delta_non_taxable'] == 0.0) {
            throw new PayrollException('Aucun écart de gains à régulariser pour cette période.');
        }

        return DB::transaction(function () use ($actor, $employee, $sourcePeriod, $targetPeriod, $reason, $result, $targetPayroll) {
            $suffix = str_replace('-', '', $sourcePeriod);
            $label = Carbon::createFromFormat('Y-m-d', $sourcePeriod.'-01')->format('m/Y');
            $modifierIds = [];

            foreach ([
                ['delta' => $result['delta_taxable'], 'code' => PayrollRetroAdjustment::MODIFIER_PREFIX.$suffix, 'target' => PayrollModifier::TARGET_GROSS, 'kind' => ''],
                ['delta' => $result['delta_non_taxable'], 'code' => PayrollRetroAdjustment::MODIFIER_PREFIX.'NI_'.$suffix, 'target' => PayrollModifier::TARGET_NET, 'kind' => ' (non imposable)'],
            ] as $part) {
                if ($part['delta'] == 0.0) {
                    continue;
                }
                $modifier = PayrollModifier::query()->create([
                    'scope' => PayrollModifier::SCOPE_EMPLOYEE,
                    'company_id' => $employee->company_id,
                    'employee_id' => $employee->id,
                    'code' => $part['code'],
                    'name' => ($part['delta'] > 0 ? 'Rappel de salaire ' : 'Trop-perçu ').$label.$part['kind'],
                    'description' => 'Régularisation rétroactive de la paie '.$sourcePeriod.($reason ? ' — '.$reason : ''),
                    'target' => $part['target'],
                    'type' => PayrollModifier::TYPE_FIXED,
                    'value' => abs($part['delta']),
                    'sign' => $part['delta'] > 0 ? '+' : '-',
                    'period_from' => $targetPeriod,
                    'period_to' => $targetPeriod,
                    'is_active' => true,
                    'sequence' => 850,
                ]);
                $modifierIds[] = $modifier->id;
            }

            $adjustment = PayrollRetroAdjustment::query()->create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'payroll_id' => $result['payroll_id'],
                'source_period' => $sourcePeriod,
                'target_period' => $targetPeriod,
                'currency' => $result['currency'],
                'original_gross' => $result['original']['gross'],
                'recalculated_gross' => $result['recalculated']['gross'],
                'original_net' => $result['original']['net'],
                'recalculated_net' => $result['recalculated']['net'],
                'delta_taxable' => $result['delta_taxable'],
                'delta_non_taxable' => $result['delta_non_taxable'],
                'status' => PayrollRetroAdjustment::STATUS_APPLIED,
                'modifier_ids' => $modifierIds,
                'details' => [
                    'lines' => $result['lines'],
                    'already_applied' => $result['already_applied'],
                    'rule_note' => self::RULE_NOTE,
                    'target_payroll_to_regenerate' => $targetPayroll !== null,
                ],
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);

            $this->audit->log('payroll.retro_applied', $adjustment, [
                'employee_id' => $employee->id,
                'source_period' => $sourcePeriod,
                'target_period' => $targetPeriod,
                'delta_taxable' => $result['delta_taxable'],
                'delta_non_taxable' => $result['delta_non_taxable'],
                'reason' => $reason,
            ], 'payroll.retro', $actor->id);

            return $adjustment->load('employee:id,matricule,first_name,last_name');
        });
    }

    /** La période de versement est postérieure à la période recalculée, et ouverte. */
    public function ensureTargetPeriod(int $companyId, string $sourcePeriod, string $targetPeriod): void
    {
        if ($targetPeriod <= $sourcePeriod) {
            throw new PayrollException('La période de versement doit être postérieure à la période recalculée.');
        }
        $this->payrolls->ensurePeriodOpen($companyId, $targetPeriod);
    }

    /** Motif si le bulletin de versement du salarié est déjà validé ou payé. */
    public function lockedTargetReason(Employee $employee, string $targetPeriod): ?string
    {
        $payroll = $this->payrollOf($employee, $targetPeriod);

        return $payroll !== null && $payroll->isLocked()
            ? "Le bulletin {$targetPeriod} de ce salarié est déjà {$payroll->status} : choisissez une période suivante."
            : null;
    }

    private function payrollOf(Employee $employee, string $period): ?Payroll
    {
        return Payroll::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('period', $period)
            ->first();
    }

    public function cancelForActor(User $actor, PayrollRetroAdjustment $adjustment): PayrollRetroAdjustment
    {
        $this->scope->ensureOwnsCompany($actor, $adjustment->company_id);
        if ($adjustment->status !== PayrollRetroAdjustment::STATUS_APPLIED) {
            throw new PayrollException('Ce rappel est déjà annulé.');
        }
        $this->payrolls->ensurePeriodOpen((int) $adjustment->company_id, $adjustment->target_period);

        $targetPayroll = Payroll::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $adjustment->employee_id)
            ->where('period', $adjustment->target_period)
            ->first();
        if ($targetPayroll !== null && $targetPayroll->isLocked()) {
            throw new PayrollException("Le rappel est déjà intégré au bulletin {$adjustment->target_period} ({$targetPayroll->status}) : repassez ce bulletin en calculé pour l'annuler.");
        }

        DB::transaction(function () use ($actor, $adjustment, $targetPayroll) {
            PayrollModifier::query()->whereIn('id', (array) $adjustment->modifier_ids)->delete();
            $details = (array) $adjustment->details;
            $details['target_payroll_to_regenerate'] = $targetPayroll !== null;
            $adjustment->update([
                'status' => PayrollRetroAdjustment::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'details' => $details,
            ]);
            $this->audit->log('payroll.retro_cancelled', $adjustment, [
                'source_period' => $adjustment->source_period,
                'target_period' => $adjustment->target_period,
            ], 'payroll.retro', $actor->id);
        });

        return $adjustment->refresh()->load('employee:id,matricule,first_name,last_name');
    }

    /**
     * Recalcule le bulletin et compare, rubrique par rubrique, avec l'original.
     *
     * @return array<string, mixed>
     */
    private function compute(Employee $employee, string $sourcePeriod): array
    {
        $payroll = Payroll::query()
            ->withoutGlobalScopes()
            ->with('lines')
            ->where('employee_id', $employee->id)
            ->where('period', $sourcePeriod)
            ->first();
        if ($payroll === null || ! $payroll->isLocked()) {
            throw new PayrollException("Aucun bulletin validé ou payé pour ce salarié sur {$sourcePeriod} : recalculez-le directement.");
        }

        $employee->loadMissing(['company.country']);
        $result = $this->engine->run($employee, $sourcePeriod);

        /** @var array<string, array{code: string, label: string, taxable: bool, original: float, recalculated: float}> $lines */
        $lines = [];
        foreach ($payroll->lines as $line) {
            $this->collect($lines, (string) $line->kind, (string) $line->code, (string) $line->label, (string) $line->type,
                (float) $line->amount, (bool) $line->is_taxable, (bool) $line->affects_net, 'original');
        }
        foreach ($result->lines as $line) {
            $this->collect($lines, $line->kind, $line->code, $line->label, $line->type,
                $line->amount, $line->isTaxable, $line->affectsNet, 'recalculated');
        }

        $deltaTaxable = 0.0;
        $deltaNonTaxable = 0.0;
        $rows = [];
        foreach ($lines as $row) {
            $row['delta'] = round($row['recalculated'] - $row['original'], 2);
            if ($row['delta'] == 0.0) {
                continue;
            }
            $row['taxable'] ? $deltaTaxable += $row['delta'] : $deltaNonTaxable += $row['delta'];
            $rows[] = $row;
        }

        $already = PayrollRetroAdjustment::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('source_period', $sourcePeriod)
            ->where('status', PayrollRetroAdjustment::STATUS_APPLIED)
            ->get(['id', 'target_period', 'delta_taxable', 'delta_non_taxable']);
        $deltaTaxable -= (float) $already->sum('delta_taxable');
        $deltaNonTaxable -= (float) $already->sum('delta_non_taxable');

        return [
            'employee_id' => $employee->id,
            'payroll_id' => $payroll->id,
            'source_period' => $sourcePeriod,
            'currency' => (string) $payroll->currency,
            'original' => ['gross' => round((float) $payroll->gross, 2), 'net' => round((float) $payroll->net, 2)],
            'recalculated' => ['gross' => round($result->gross, 2), 'net' => round($result->net, 2)],
            'lines' => $rows,
            'already_applied' => $already->map(fn ($a) => [
                'id' => $a->id,
                'target_period' => $a->target_period,
                'delta_taxable' => (float) $a->delta_taxable,
                'delta_non_taxable' => (float) $a->delta_non_taxable,
            ])->values()->all(),
            'delta_taxable' => round($deltaTaxable, 2),
            'delta_non_taxable' => round($deltaNonTaxable, 2),
            'rule_note' => self::RULE_NOTE,
        ];
    }

    /**
     * Gains et retenues de rubriques (composants, éléments variables) ayant un
     * effet sur le net : signe + pour un gain, - pour une retenue. Cotisations
     * et impôts sont exclus : ils seront recalculés dans le mois de versement.
     *
     * @param array<string, array{code: string, label: string, taxable: bool, original: float, recalculated: float}> $lines
     */
    private function collect(array &$lines, string $kind, string $code, string $label, string $type, float $amount, bool $taxable, bool $affectsNet, string $side): void
    {
        if (! in_array($kind, [PayrollLine::KIND_COMPONENT, PayrollLine::KIND_MODIFIER], true) || ! $affectsNet) {
            return;
        }
        $signed = $type === PayrollLine::TYPE_DEDUCTION ? -$amount : $amount;
        $key = $code.'|'.($taxable ? 'T' : 'N');
        $lines[$key] ??= ['code' => $code, 'label' => $label, 'taxable' => $taxable, 'original' => 0.0, 'recalculated' => 0.0];
        $lines[$key][$side] = round($lines[$key][$side] + $signed, 2);
    }
}
