<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PayrollAccountingExportService;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PayrollAccountingExportRequest;
use Closure;
use Symfony\Component\HttpFoundation\Response;

/** Journal de paie comptable (SYSCOHADA…) : aperçu JSON et fichier CSV. */
class PayrollAccountingExportController extends Controller
{
    public function __construct(private readonly PayrollAccountingExportService $service) {}

    public function show(PayrollAccountingExportRequest $request): Response
    {
        return $this->guard(fn () => response()->json([
            'data' => $this->service->buildForActor(
                $request->user(),
                $request->filled('company_id') ? (int) $request->validated('company_id') : null,
                (string) $request->validated('period'),
            ),
        ]));
    }

    public function csv(PayrollAccountingExportRequest $request): Response
    {
        return $this->guard(function () use ($request) {
            $file = $this->service->csvForActor(
                $request->user(),
                $request->filled('company_id') ? (int) $request->validated('company_id') : null,
                (string) $request->validated('period'),
            );

            return response($file['content'], Response::HTTP_OK, [
                'Content-Type' => $file['mime'],
                'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            ]);
        });
    }

    private function guard(Closure $action): Response
    {
        try {
            return $action();
        } catch (PayrollException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
