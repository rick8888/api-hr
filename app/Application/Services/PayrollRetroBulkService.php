<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Rappel collectif (2.2), par exemple après une augmentation générale
 * rétroactive : le rappel individuel (PayrollRetroAdjustmentService) est
 * calculé puis appliqué à chaque salarié ayant un bulletin validé ou payé.
 *
 * Chaque salarié est traité séparément : un cas bloqué (bulletin déjà validé,
 * salarié sorti…) est signalé avec son motif sans bloquer les autres.
 */
final class PayrollRetroBulkService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly PayrollRetroAdjustmentService $retro,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function previewForActor(User $actor, ?int $requestedCompanyId, string $source, string $target, ?string $department): array
    {
        $companyId = $this->companyId($actor, $requestedCompanyId);
        $this->retro->ensureTargetPeriod($companyId, $source, $target);

        $rows = [];
        $unchanged = 0;
        $currencies = [];
        $totals = ['delta_taxable' => 0.0, 'delta_non_taxable' => 0.0];
        $employees = $this->employees($companyId, $source, $department);
        foreach ($employees as $employee) {
            $row = $this->identity($employee) + ['currency' => null, 'delta_taxable' => 0.0, 'delta_non_taxable' => 0.0, 'blocked' => null];
            try {
                $result = $this->retro->previewForActor($actor, $employee, $source);
                if ($result['delta_taxable'] == 0.0 && $result['delta_non_taxable'] == 0.0) {
                    $unchanged++;

                    continue;
                }
                $row['currency'] = $result['currency'];
                $row['delta_taxable'] = $result['delta_taxable'];
                $row['delta_non_taxable'] = $result['delta_non_taxable'];
                $row['blocked'] = $this->blocked($employee, $target);
            } catch (PayrollException $e) {
                $row['blocked'] = $e->getMessage();
            }

            if ($row['blocked'] === null) {
                $currencies[(string) $row['currency']] = true;
                $totals['delta_taxable'] += $row['delta_taxable'];
                $totals['delta_non_taxable'] += $row['delta_non_taxable'];
            }
            $rows[] = $row;
        }

        return [
            'source_period' => $source,
            'target_period' => $target,
            'examined' => $employees->count(),
            'unchanged' => $unchanged,
            'employees' => $rows,
            // Devises différentes : pas de total commun.
            'currency' => count($currencies) === 1 ? (string) array_key_first($currencies) : null,
            'totals' => count($currencies) === 1 ? array_map(fn (float $v) => round($v, 2), $totals) : null,
            'rule_note' => PayrollRetroAdjustmentService::RULE_NOTE,
        ];
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array{applied: int, skipped: list<array<string, mixed>>}
     */
    public function applyForActor(User $actor, ?int $requestedCompanyId, string $source, string $target, array $employeeIds, ?string $reason): array
    {
        $companyId = $this->companyId($actor, $requestedCompanyId);
        $this->retro->ensureTargetPeriod($companyId, $source, $target);

        $applied = 0;
        $skipped = [];
        foreach ($this->employees($companyId, $source, null, $employeeIds) as $employee) {
            try {
                $blocked = $this->blocked($employee, $target);
                if ($blocked !== null) {
                    throw new PayrollException($blocked);
                }
                $this->retro->applyForActor($actor, $employee, $source, $target, $reason);
                $applied++;
            } catch (PayrollException $e) {
                $skipped[] = $this->identity($employee) + ['reason' => $e->getMessage()];
            }
        }

        $this->audit->log('payroll.retro_bulk_applied', null, [
            'company_id' => $companyId,
            'source_period' => $source,
            'target_period' => $target,
            'requested' => count($employeeIds),
            'applied' => $applied,
            'skipped' => count($skipped),
            'reason' => $reason,
        ], 'payroll.retro', $actor->id);

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    /** Motif empêchant le versement du rappel à ce salarié sur la période. */
    private function blocked(Employee $employee, string $target): ?string
    {
        if ($employee->terminated_at !== null
            && $employee->terminated_at->lessThan(Carbon::createFromFormat('Y-m-d', $target.'-01')->startOfDay())) {
            return 'Salarié sorti avant la période de versement : à régulariser dans son décompte final.';
        }

        return $this->retro->lockedTargetReason($employee, $target);
    }

    /**
     * Salariés ayant un bulletin validé ou payé sur la période recalculée.
     *
     * @param  ?list<int>  $ids
     * @return Collection<int, Employee>
     */
    private function employees(int $companyId, string $source, ?string $department, ?array $ids = null): Collection
    {
        return Employee::query()
            ->withoutGlobalScopes()
            ->with('company.country')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->when($department !== null && $department !== '', fn ($q) => $q->where('department', $department))
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->whereIn('id', Payroll::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('company_id', $companyId)
                ->where('period', $source)
                ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
                ->select('employee_id'))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }

    /** @return array{employee_id: int, matricule: string, name: string, department: ?string} */
    private function identity(Employee $employee): array
    {
        return [
            'employee_id' => (int) $employee->id,
            'matricule' => (string) $employee->matricule,
            'name' => trim($employee->last_name.' '.$employee->first_name),
            'department' => $employee->department,
        ];
    }

    private function companyId(User $actor, ?int $requestedCompanyId): int
    {
        $companyId = $this->scope->companyIdFor($actor, $requestedCompanyId);
        if ($companyId === null) {
            throw new PayrollException('Précisez l\'entreprise (company_id).');
        }

        return $companyId;
    }
}
