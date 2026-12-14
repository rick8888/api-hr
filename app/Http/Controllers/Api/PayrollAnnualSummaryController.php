<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PayrollAnnualSummaryService;
use App\Domain\Employee\Models\Employee;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Livre de paie annuel et attestations annuelles de rémunérations. */
class PayrollAnnualSummaryController extends Controller
{
    public function __construct(private readonly PayrollAnnualSummaryService $service) {}

    public function show(Request $request): Response
    {
        $data = $this->validated($request);

        return $this->guard(fn () => response()->json([
            'data' => $this->service->bookForActor($request->user(), $data['company_id'], $data['year']),
        ]));
    }

    public function csv(Request $request): Response
    {
        $data = $this->validated($request);

        return $this->guard(function () use ($request, $data) {
            $file = $this->service->bookCsvForActor($request->user(), $data['company_id'], $data['year']);

            return response($file['content'], Response::HTTP_OK, [
                'Content-Type' => $file['mime'],
                'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            ]);
        });
    }

    public function certificate(Request $request, Employee $employee): Response
    {
        $data = $this->validated($request);

        return $this->guard(fn () => $this->service->certificatePdfForActor($request->user(), $employee, $data['year']));
    }

    /** @return array{company_id: ?int, year: int} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        return [
            'company_id' => isset($data['company_id']) ? (int) $data['company_id'] : null,
            'year' => (int) $data['year'],
        ];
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
