<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\LegalLeaveService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Congés légaux du pays : aperçu puis application aux soldes de l'année (3.2). */
class LegalLeaveController extends Controller
{
    public function __construct(private readonly LegalLeaveService $service) {}

    public function preview(Request $request): JsonResponse
    {
        $year = $this->year($request);

        return $this->guard(fn () => ['data' => $this->service->preview($request->user(), $year)]);
    }

    public function apply(Request $request): JsonResponse
    {
        $year = $this->year($request);

        return $this->guard(fn () => ['data' => $this->service->apply($request->user(), $year)]);
    }

    public function mode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:'.LegalLeaveService::MODE_ANNUAL.','.LegalLeaveService::MODE_MONTHLY],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        return $this->guard(fn () => ['data' => $this->service->setMode($request->user(), $data['mode'], (int) $data['year'])]);
    }

    private function year(Request $request): int
    {
        return (int) $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100']])['year'];
    }

    private function guard(\Closure $action): JsonResponse
    {
        try {
            return response()->json($action());
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
