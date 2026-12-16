<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\Integration\IntegrationService;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\WebhookEndpoint;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Clés d'API et webhooks de la société (3.3). */
class IntegrationController extends Controller
{
    public function __construct(private readonly IntegrationService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->guard(fn () => ['data' => $this->service->overview($request->user())]);
    }

    public function storeKey(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string'],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);

        return $this->guard(fn () => ['data' => $this->service->createKey($request->user(), $data['name'], $data['scopes'], $data['expires_at'] ?? null)], Response::HTTP_CREATED);
    }

    public function revokeKey(Request $request, ApiKey $apiKey): JsonResponse
    {
        return $this->guard(function () use ($request, $apiKey) {
            $this->service->revokeKey($request->user(), $apiKey);

            return ['data' => $this->service->overview($request->user())];
        });
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'url', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string'],
            'description' => ['nullable', 'string', 'max:160'],
        ]);

        return $this->guard(fn () => ['data' => $this->service->createWebhook($request->user(), $data)], Response::HTTP_CREATED);
    }

    public function updateWebhook(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        $data = $request->validate([
            'url' => ['sometimes', 'url', 'max:500'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:160'],
        ]);

        return $this->guard(fn () => ['data' => $this->service->updateWebhook($request->user(), $webhook, $data)]);
    }

    public function destroyWebhook(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        return $this->guard(function () use ($request, $webhook) {
            $this->service->deleteWebhook($request->user(), $webhook);

            return ['data' => $this->service->overview($request->user())];
        });
    }

    public function ping(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        return $this->guard(fn () => ['data' => $this->service->ping($request->user(), $webhook)]);
    }

    public function deliveries(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        return $this->guard(fn () => ['data' => $this->service->deliveries($request->user(), $webhook)]);
    }

    private function guard(\Closure $action, int $status = Response::HTTP_OK): JsonResponse
    {
        try {
            return response()->json($action(), $status);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
