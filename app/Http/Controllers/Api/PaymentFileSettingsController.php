<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\Payment\PaymentFileSettingsService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Formats des fichiers de paiement de la société (3.3). */
class PaymentFileSettingsController extends Controller
{
    public function __construct(private readonly PaymentFileSettingsService $service) {}

    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => $this->service->show($request->user(), $request->integer('company_id') ?: null));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer'],
            'defaults' => ['sometimes', 'array'],
            'debtor' => ['sometimes', 'array'],
            'debtor.name' => ['nullable', 'string', 'max:70'],
            'debtor.account' => ['nullable', 'string', 'max:34'],
            'debtor.bic' => ['nullable', 'string', 'max:11'],
            'custom' => ['sometimes', 'array', 'max:20'],
            'custom.*' => ['array'],
        ]);

        return $this->guard(fn () => $this->service->update($request->user(), $data, isset($data['company_id']) ? (int) $data['company_id'] : null));
    }

    private function guard(\Closure $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action()]);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
