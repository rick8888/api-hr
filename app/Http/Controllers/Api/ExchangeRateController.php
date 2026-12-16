<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\Currency\BccExchangeRateImporter;
use App\Application\Services\Currency\BccRatesException;
use App\Application\Services\ExchangeRateService;
use App\Domain\Currency\Models\ExchangeRate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Currency\StoreExchangeRateRequest;
use App\Http\Resources\ExchangeRateResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ExchangeRateController extends Controller
{
    public function __construct(private readonly ExchangeRateService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return ExchangeRateResource::collection(
            $this->service->paginateForActor(
                $request->user(),
                $request->only(['company_id', 'base_currency', 'quote_currency']),
                min(100, max(1, (int) $request->integer('per_page', 30))),
            )
        );
    }

    public function store(StoreExchangeRateRequest $request): JsonResponse
    {
        $rate = $this->service->createForActor($request->user(), $request->validated());

        return (new ExchangeRateResource($rate))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, ExchangeRate $exchangeRate): JsonResponse
    {
        $this->service->deleteForActor($request->user(), $exchangeRate);

        return response()->json(null, 204);
    }

    /**
     * 1.7 — Récupère tout de suite les cours officiels BCC (super-admin :
     * ce sont des taux plateforme, communs à toutes les sociétés).
     */
    public function fetchBcc(Request $request, BccExchangeRateImporter $importer): JsonResponse
    {
        if ($request->user()?->role !== 'super_admin') {
            throw new AccessDeniedHttpException('Réservé au super-administrateur.');
        }

        try {
            $result = $importer->import(null, false, (int) $request->user()->id);
        } catch (BccRatesException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['data' => $result]);
    }
}
