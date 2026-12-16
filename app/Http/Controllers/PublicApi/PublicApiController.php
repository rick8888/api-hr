<?php

declare(strict_types=1);

namespace App\Http\Controllers\PublicApi;

use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Payroll\Models\Payroll;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API publique en lecture (3.3), authentifiée par clé d'API de la société.
 * Pagination : ?page=, ?per_page= (100 max). Voir docs/API_PUBLIQUE.md.
 */
class PublicApiController extends Controller
{
    public function employees(Request $request): JsonResponse
    {
        $data = $request->validate([
            'updated_since' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = Employee::query()
            ->with('site:id,name,code')
            ->where('company_id', $this->companyId($request))
            ->when($data['updated_since'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', $d))
            ->when(array_key_exists('active', $data), fn ($q) => $q->where('is_active', (bool) $data['active']))
            ->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 50));

        return $this->paginated($page, fn (Employee $e) => self::employeePayload($e));
    }

    public function employee(Request $request, string $matricule): JsonResponse
    {
        $employee = Employee::query()->with('site:id,name,code')
            ->where('company_id', $this->companyId($request))
            ->where('matricule', $matricule)
            ->first();
        if ($employee === null) {
            return response()->json(['message' => 'Salarié introuvable.'], 404);
        }

        return response()->json(['data' => self::employeePayload($employee)]);
    }

    public function payrolls(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'matricule' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = Payroll::query()
            ->with(['employee:id,matricule,first_name,last_name', 'lines:id,payroll_id,code,label,type,amount'])
            ->where('company_id', $this->companyId($request))
            ->where('period', $data['period'])
            ->whereIn('status', [Payroll::STATUS_VALIDATED, Payroll::STATUS_PAID])
            ->when($data['matricule'] ?? null, fn ($q, $m) => $q->whereHas('employee', fn ($e) => $e->where('matricule', $m)))
            ->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 50));

        return $this->paginated($page, fn (Payroll $p) => self::payrollPayload($p));
    }

    public function leaveBalances(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $rows = LeaveBalance::query()
            ->with(['employee:id,matricule', 'leaveType:id,code,name'])
            ->where('company_id', $this->companyId($request))
            ->where('year', (int) $data['year'])
            ->orderBy('employee_id')
            ->get()
            ->map(fn (LeaveBalance $b) => [
                'matricule' => $b->employee?->matricule,
                'leave_type' => $b->leaveType?->code,
                'leave_type_name' => $b->leaveType?->name,
                'year' => (int) $b->year,
                'entitled' => (float) $b->entitled,
                'carried_forward' => (float) $b->carried_forward,
                'additional' => (float) $b->additional,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** @return array<string, mixed> */
    public static function employeePayload(Employee $e): array
    {
        return [
            'id' => $e->id,
            'matricule' => $e->matricule,
            'first_name' => $e->first_name,
            'last_name' => $e->last_name,
            'email' => $e->email,
            'phone' => $e->phone,
            'department' => $e->department,
            'job_title' => $e->job_title,
            'contract_type' => $e->contract_type,
            'site' => $e->site ? ['id' => $e->site->id, 'name' => $e->site->name, 'code' => $e->site->code] : null,
            'hired_at' => $e->hired_at?->toDateString(),
            'terminated_at' => $e->terminated_at?->toDateString(),
            'is_active' => (bool) $e->is_active,
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function payrollPayload(Payroll $p): array
    {
        return [
            'id' => $p->id,
            'matricule' => $p->employee?->matricule,
            'employee_name' => trim(($p->employee?->first_name ?? '').' '.($p->employee?->last_name ?? '')),
            'period' => $p->period,
            'status' => $p->status,
            'currency' => $p->currency,
            'gross' => (float) $p->gross,
            'taxable' => (float) $p->taxable,
            'net' => (float) $p->net,
            'total_employee_charges' => (float) $p->total_employee_charges,
            'total_employer_charges' => (float) $p->total_employer_charges,
            'payment_currency' => $p->payment_currency,
            'net_payment' => $p->net_payment !== null ? (float) $p->net_payment : null,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'lines' => $p->relationLoaded('lines')
                ? $p->lines->map(fn ($l) => ['code' => $l->code, 'label' => $l->label, 'type' => $l->type, 'amount' => (float) $l->amount])->values()->all()
                : [],
        ];
    }

    private function companyId(Request $request): int
    {
        return (int) $request->attributes->get('api_company_id');
    }

    private function paginated(LengthAwarePaginator $page, \Closure $map): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
