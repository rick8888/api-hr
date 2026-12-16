<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PaymentBatchService;
use App\Domain\Payment\Models\PaymentBatch;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PreparePaymentBatchRequest;
use App\Http\Resources\PaymentBatchResource;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class PaymentBatchController extends Controller
{
    public function __construct(private readonly PaymentBatchService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return PaymentBatchResource::collection($this->service->listForActor(
            $request->user(),
            $request->filled('company_id') ? $request->integer('company_id') : null,
            $request->filled('period') ? (string) $request->string('period') : null,
        ));
    }

    public function show(Request $request, PaymentBatch $paymentBatch): PaymentBatchResource
    {
        return new PaymentBatchResource($this->service->showForActor($request->user(), $paymentBatch));
    }

    public function prepare(PreparePaymentBatchRequest $request): Response
    {
        return $this->guard(function () use ($request) {
            $data = $request->validated();
            $result = $this->service->prepareForActor(
                $request->user(),
                isset($data['company_id']) ? (int) $data['company_id'] : null,
                $data['period'],
                $data['method'],
                $data['operator'] ?? null,
            );

            return response()->json([
                'data' => PaymentBatchResource::collection($result['batches']),
                'skipped' => $result['skipped'],
                'warnings' => $result['warnings'],
            ], Response::HTTP_CREATED);
        });
    }

    public function export(Request $request, PaymentBatch $paymentBatch): Response
    {
        return $this->guard(function () use ($request, $paymentBatch) {
            $format = $request->query('format');
            $file = $this->service->exportForActor($request->user(), $paymentBatch, is_string($format) && $format !== '' ? $format : null);

            return response($file['content'], Response::HTTP_OK, [
                'Content-Type' => $file['mime'],
                'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            ]);
        });
    }

    public function markPaid(Request $request, PaymentBatch $paymentBatch): Response
    {
        return $this->guard(fn () => (new PaymentBatchResource(
            $this->service->markPaidForActor($request->user(), $paymentBatch)
        ))->response());
    }

    public function cancel(Request $request, PaymentBatch $paymentBatch): Response
    {
        return $this->guard(fn () => (new PaymentBatchResource(
            $this->service->cancelForActor($request->user(), $paymentBatch)
        ))->response());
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
