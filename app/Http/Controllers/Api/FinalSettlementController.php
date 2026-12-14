<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\FinalSettlementPdfService;
use App\Application\Services\FinalSettlementService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\FinalSettlement;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\FinalSettlementRequest;
use App\Http\Resources\FinalSettlementResource;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class FinalSettlementController extends Controller
{
    public function __construct(
        private readonly FinalSettlementService $service,
        private readonly FinalSettlementPdfService $pdf,
    ) {}

    public function index(Request $request, Employee $employee): AnonymousResourceCollection
    {
        return FinalSettlementResource::collection($this->service->listForActor($request->user(), $employee));
    }

    public function preview(FinalSettlementRequest $request, Employee $employee): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'data' => $this->service->previewForActor($request->user(), $employee, $request->validated()),
        ]));
    }

    public function store(FinalSettlementRequest $request, Employee $employee): JsonResponse
    {
        return $this->guard(fn () => (new FinalSettlementResource(
            $this->service->createDraftForActor($request->user(), $employee, $request->validated())
        ))->response()->setStatusCode(Response::HTTP_CREATED));
    }

    public function validateSettlement(Request $request, FinalSettlement $finalSettlement): JsonResponse
    {
        return $this->guard(fn () => (new FinalSettlementResource(
            $this->service->validateForActor($request->user(), $finalSettlement)
        ))->response());
    }

    public function cancel(Request $request, FinalSettlement $finalSettlement): JsonResponse
    {
        return $this->guard(fn () => (new FinalSettlementResource(
            $this->service->cancelForActor($request->user(), $finalSettlement)
        ))->response());
    }

    public function downloadPdf(Request $request, FinalSettlement $finalSettlement): Response
    {
        return $this->pdf->downloadForActor($request->user(), $finalSettlement);
    }

    private function guard(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
