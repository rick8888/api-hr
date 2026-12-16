<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PayrollSimulationService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PayrollSimulationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Simulateur brut ↔ net sur hypothèse (moteur réel, rien n'est enregistré). */
class PayrollSimulationController extends Controller
{
    public function __construct(private readonly PayrollSimulationService $service) {}

    public function components(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'exists:companies,id']]);

        try {
            return response()->json(['data' => $this->service->componentsForActor(
                $request->user(),
                isset($data['company_id']) ? (int) $data['company_id'] : null,
            )]);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function simulate(PayrollSimulationRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            return response()->json(['data' => $this->service->simulateForActor(
                $request->user(),
                isset($data['company_id']) ? (int) $data['company_id'] : null,
                $data,
            )]);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function pdf(PayrollSimulationRequest $request): Response
    {
        $data = $request->validated();

        try {
            return $this->service->pdfForActor(
                $request->user(),
                isset($data['company_id']) ? (int) $data['company_id'] : null,
                $data,
            );
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
