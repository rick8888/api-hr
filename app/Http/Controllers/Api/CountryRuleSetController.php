<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\CountryRuleSetService;
use App\Domain\Platform\Models\CountryRuleSet;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Règles pays datées : rupture du contrat et plan comptable (super-admin, 3.2). */
class CountryRuleSetController extends Controller
{
    public function __construct(private readonly CountryRuleSetService $service) {}

    public function index(Request $request, string $country, string $kind): JsonResponse
    {
        return $this->guard(fn () => response()->json(['data' => $this->service->history($kind, $country)]));
    }

    public function store(Request $request, string $country, string $kind): JsonResponse
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'payload' => ['required', 'array'],
            'legal_reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->guard(function () use ($request, $country, $kind, $data) {
            $this->service->create($request->user(), $kind, $country, $data);

            return response()->json(['data' => $this->service->history($kind, $country)], Response::HTTP_CREATED);
        });
    }

    public function destroy(Request $request, string $country, string $kind, CountryRuleSet $version): JsonResponse
    {
        abort_unless(
            $version->country_code === strtoupper($country) && $version->kind === $kind,
            Response::HTTP_NOT_FOUND,
        );

        return $this->guard(function () use ($request, $country, $kind, $version) {
            $this->service->delete($request->user(), $version);

            return response()->json(['data' => $this->service->history($kind, $country)]);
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
