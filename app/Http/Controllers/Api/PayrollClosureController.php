<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PayrollPeriodClosureService;
use App\Application\Services\PayrollRetroAdjustmentService;
use App\Application\Services\PayrollRetroBulkService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Domain\Payroll\Models\PayrollRetroAdjustment;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PayrollRetroAdjustmentRequest;
use App\Http\Requests\Payroll\PayrollRetroBulkRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Clôture des mois de paie et rappels rétroactifs. */
class PayrollClosureController extends Controller
{
    private const PERIOD_RULE = ['regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(
        private readonly PayrollPeriodClosureService $closures,
        private readonly PayrollRetroAdjustmentService $retro,
        private readonly PayrollRetroBulkService $bulk,
    ) {}

    public function index(Request $request): Response
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'exists:companies,id']]);

        return $this->guard(fn () => response()->json([
            'data' => $this->closures->listForActor($request->user(), $this->companyId($data)),
        ]));
    }

    public function status(Request $request): Response
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'period' => ['required', 'string', ...self::PERIOD_RULE],
        ]);

        return $this->guard(fn () => response()->json([
            'data' => $this->closures->statusForActor($request->user(), $this->companyId($data), $data['period']),
        ]));
    }

    public function close(Request $request): Response
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'period' => ['required', 'string', ...self::PERIOD_RULE],
        ]);

        return $this->guard(fn () => response()->json([
            'data' => $this->closures->closeForActor($request->user(), $this->companyId($data), $data['period']),
        ], Response::HTTP_CREATED));
    }

    public function reopen(Request $request, PayrollPeriodClosure $payrollPeriodClosure): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->guard(fn () => response()->json([
            'data' => $this->closures->reopenForActor($request->user(), $payrollPeriodClosure, $data['reason']),
        ]));
    }

    public function retroIndex(Request $request): Response
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'period' => ['nullable', 'string', ...self::PERIOD_RULE],
        ]);

        return $this->guard(fn () => response()->json([
            'data' => $this->retro->listForActor($request->user(), $this->companyId($data), $data['period'] ?? null),
        ]));
    }

    public function retroPreview(PayrollRetroAdjustmentRequest $request): Response
    {
        $employee = Employee::query()->findOrFail((int) $request->validated('employee_id'));

        return $this->guard(fn () => response()->json([
            'data' => $this->retro->previewForActor($request->user(), $employee, (string) $request->validated('source_period')),
        ]));
    }

    public function retroStore(PayrollRetroAdjustmentRequest $request): Response
    {
        $employee = Employee::query()->findOrFail((int) $request->validated('employee_id'));

        return $this->guard(fn () => response()->json([
            'data' => $this->retro->applyForActor(
                $request->user(),
                $employee,
                (string) $request->validated('source_period'),
                (string) $request->validated('target_period'),
                $request->validated('reason'),
            ),
        ], Response::HTTP_CREATED));
    }

    public function retroBulkPreview(PayrollRetroBulkRequest $request): Response
    {
        $data = $request->validated();

        return $this->guard(fn () => response()->json([
            'data' => $this->bulk->previewForActor(
                $request->user(),
                $this->companyId($data),
                $data['source_period'],
                $data['target_period'],
                $data['department'] ?? null,
            ),
        ]));
    }

    public function retroBulkStore(PayrollRetroBulkRequest $request): Response
    {
        $data = $request->validated();

        return $this->guard(fn () => response()->json([
            'data' => $this->bulk->applyForActor(
                $request->user(),
                $this->companyId($data),
                $data['source_period'],
                $data['target_period'],
                array_map('intval', $data['employee_ids']),
                $data['reason'] ?? null,
            ),
        ]));
    }

    public function retroCancel(Request $request, PayrollRetroAdjustment $payrollRetroAdjustment): Response
    {
        return $this->guard(fn () => response()->json([
            'data' => $this->retro->cancelForActor($request->user(), $payrollRetroAdjustment),
        ]));
    }

    /** @param array<string, mixed> $data */
    private function companyId(array $data): ?int
    {
        return isset($data['company_id']) ? (int) $data['company_id'] : null;
    }

    private function guard(Closure $action): Response
    {
        try {
            return $action();
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
