<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PayrollAccountingSettingsService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PayrollAccountingSettingsRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Comptes comptables de la paie propres à la société. */
class PayrollAccountingSettingsController extends Controller
{
    public function __construct(private readonly PayrollAccountingSettingsService $service) {}

    public function show(Request $request): Response
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'exists:companies,id']]);

        return $this->guard(fn () => $this->service->showForActor($request->user(), $this->companyId($data)));
    }

    public function update(PayrollAccountingSettingsRequest $request): Response
    {
        $data = $request->validated();

        return $this->guard(fn () => $this->service->updateForActor($request->user(), $this->companyId($data), $data));
    }

    /** @param array<string, mixed> $data */
    private function companyId(array $data): ?int
    {
        return isset($data['company_id']) ? (int) $data['company_id'] : null;
    }

    private function guard(Closure $action): Response
    {
        try {
            return response()->json(['data' => $action()]);
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
