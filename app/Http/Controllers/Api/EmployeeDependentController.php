<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\EmployeeDependentService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\SaveEmployeeDependentRequest;
use App\Http\Resources\EmployeeDependentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeDependentController extends Controller
{
    public function __construct(private readonly EmployeeDependentService $service) {}

    public function index(Request $request, Employee $employee): AnonymousResourceCollection
    {
        return EmployeeDependentResource::collection(
            $this->service->listForActor($request->user(), $employee)
        );
    }

    public function store(SaveEmployeeDependentRequest $request, Employee $employee): JsonResponse
    {
        $dependent = $this->service->createForActor($request->user(), $employee, $request->validated());

        return (new EmployeeDependentResource($dependent))->response()->setStatusCode(201);
    }

    public function update(
        SaveEmployeeDependentRequest $request,
        Employee $employee,
        EmployeeDependent $dependent,
    ): EmployeeDependentResource {
        return new EmployeeDependentResource(
            $this->service->updateForActor($request->user(), $employee, $dependent, $request->validated())
        );
    }

    public function destroy(Request $request, Employee $employee, EmployeeDependent $dependent): JsonResponse
    {
        $this->service->deleteForActor($request->user(), $employee, $dependent);

        return response()->json(null, 204);
    }
}
