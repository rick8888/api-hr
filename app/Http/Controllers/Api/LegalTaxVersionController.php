<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\Tax\LegalTaxVersionService;
use App\Domain\Tax\Models\LegalTax;
use App\Domain\Tax\Models\LegalTaxVersion;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\StoreLegalTaxVersionRequest;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Versions datées des cotisations (super-admin, 3.2). */
class LegalTaxVersionController extends Controller
{
    public function __construct(private readonly LegalTaxVersionService $service) {}

    public function index(LegalTax $legal_tax): JsonResponse
    {
        return response()->json(['data' => $this->service->history($legal_tax)]);
    }

    public function store(StoreLegalTaxVersionRequest $request, LegalTax $legal_tax): JsonResponse
    {
        return $this->guard(function () use ($request, $legal_tax) {
            $created = $this->service->create($request->user(), $legal_tax, $request->validated());

            return response()->json([
                'data' => $this->service->history($legal_tax),
                'locked_payrolls' => $created['locked_payrolls'],
            ], Response::HTTP_CREATED);
        });
    }

    public function destroy(Request $request, LegalTax $legal_tax, LegalTaxVersion $version): JsonResponse
    {
        abort_unless((int) $version->legal_tax_id === (int) $legal_tax->id, Response::HTTP_NOT_FOUND);

        return $this->guard(function () use ($request, $legal_tax, $version) {
            $this->service->delete($request->user(), $version);

            return response()->json(['data' => $this->service->history($legal_tax)]);
        });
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
