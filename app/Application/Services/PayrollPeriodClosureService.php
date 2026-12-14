<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Clôture des mois de paie : une fois clôturé, plus aucun bulletin de la
 * période ne peut être recalculé, changer de statut (sauf validé → payé) ou
 * être supprimé. Toute correction passe par un rappel rétroactif injecté dans
 * une période ouverte. Une réouverture reste possible, motivée et tracée.
 */
final class PayrollPeriodClosureService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, PayrollPeriodClosure> */
    public function listForActor(User $actor, ?int $requestedCompanyId): Collection
    {
        $companyId = $this->companyId($actor, $requestedCompanyId);

        return PayrollPeriodClosure::query()
            ->withoutGlobalScopes()
            ->with(['closer:id,name', 'reopener:id,name'])
            ->where('company_id', $companyId)
            ->orderByDesc('period')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * État d'une période : bulletins par statut, clôture active, blocages.
     *
     * @return array{period: string, closed: bool, closure: ?PayrollPeriodClosure, counts: array<string, int>, blockers: list<string>, can_close: bool}
     */
    public function statusForActor(User $actor, ?int $requestedCompanyId, string $period): array
    {
        $companyId = $this->companyId($actor, $requestedCompanyId);

        return $this->status($companyId, $period);
    }

    public function closeForActor(User $actor, ?int $requestedCompanyId, string $period): PayrollPeriodClosure
    {
        $companyId = $this->companyId($actor, $requestedCompanyId);

        return DB::transaction(function () use ($actor, $companyId, $period) {
            $status = $this->status($companyId, $period);
            if ($status['closed']) {
                throw new PayrollException("La période {$period} est déjà clôturée.");
            }
            if (! $status['can_close']) {
                throw new PayrollException('Clôture impossible : '.implode(' ', $status['blockers']));
            }

            $closure = PayrollPeriodClosure::query()->create([
                'company_id' => $companyId,
                'period' => $period,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'totals' => $this->totals($companyId, $period),
            ]);

            $this->audit->log('payroll.period_closed', $closure, [
                'period' => $period,
                'totals' => $closure->totals,
            ], 'payroll.closure', $actor->id);

            return $closure->load(['closer:id,name', 'reopener:id,name']);
        });
    }

    public function reopenForActor(User $actor, PayrollPeriodClosure $closure, string $reason): PayrollPeriodClosure
    {
        $this->scope->ensureOwnsCompany($actor, $closure->company_id);
        if (! $closure->isActive()) {
            throw new PayrollException("La clôture de {$closure->period} a déjà été levée.");
        }

        $closure->update([
            'reopened_at' => now(),
            'reopened_by' => $actor->id,
            'reopen_reason' => $reason,
        ]);

        $this->audit->log('payroll.period_reopened', $closure, [
            'period' => $closure->period,
            'reason' => $reason,
        ], 'payroll.closure', $actor->id);

        return $closure->load(['closer:id,name', 'reopener:id,name']);
    }

    /** @return array{period: string, closed: bool, closure: ?PayrollPeriodClosure, counts: array<string, int>, blockers: list<string>, can_close: bool} */
    private function status(int $companyId, string $period): array
    {
        $counts = Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->whereNull('deleted_at')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        $closure = PayrollPeriodClosure::query()
            ->withoutGlobalScopes()
            ->with(['closer:id,name'])
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->whereNull('reopened_at')
            ->latest('id')
            ->first();

        $blockers = [];
        $pending = ($counts[Payroll::STATUS_DRAFT] ?? 0) + ($counts[Payroll::STATUS_COMPUTED] ?? 0);
        if ($pending > 0) {
            $blockers[] = "{$pending} bulletin(s) encore à valider ou à annuler.";
        }
        $locked = ($counts[Payroll::STATUS_VALIDATED] ?? 0) + ($counts[Payroll::STATUS_PAID] ?? 0);
        if ($locked === 0) {
            $blockers[] = 'Aucun bulletin validé ou payé sur la période.';
        }

        return [
            'period' => $period,
            'closed' => $closure !== null,
            'closure' => $closure,
            'counts' => $counts,
            'blockers' => $blockers,
            'can_close' => $closure === null && $blockers === [],
        ];
    }

    /** @return array<string, mixed> */
    private function totals(int $companyId, string $period): array
    {
        $rows = Payroll::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->selectRaw('currency, COUNT(*) as payrolls, SUM(gross) as gross, SUM(net) as net, SUM(total_employee_charges) as employee_charges, SUM(total_employer_charges) as employer_charges')
            ->groupBy('currency')
            ->get();

        return [
            'payrolls' => (int) $rows->sum('payrolls'),
            'by_currency' => $rows->map(fn ($r) => [
                'currency' => $r->currency,
                'payrolls' => (int) $r->payrolls,
                'gross' => round((float) $r->gross, 2),
                'net' => round((float) $r->net, 2),
                'employee_charges' => round((float) $r->employee_charges, 2),
                'employer_charges' => round((float) $r->employer_charges, 2),
            ])->values()->all(),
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
