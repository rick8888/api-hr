<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\HrAnalyticsService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Tableau de bord RH : effectif, turnover, masse salariale, coût par site (3.1). */
class HrAnalyticsController extends Controller
{
    public function __construct(private readonly HrAnalyticsService $service) {}

    public function show(Request $request): JsonResponse
    {
        $month = ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'from' => $month,
            'to' => $month,
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);

        try {
            return response()->json(['data' => $this->service->forActor(
                $request->user(),
                isset($data['company_id']) ? (int) $data['company_id'] : null,
                $data['from'],
                $data['to'],
                $data['currency'] ?? null,
            )]);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
