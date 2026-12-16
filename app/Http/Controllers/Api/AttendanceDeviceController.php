<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AttendanceDeviceService;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceDevicePunch;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\ImportDevicePunchesRequest;
use App\Http\Requests\Attendance\MapDevicePinRequest;
use App\Http\Requests\Attendance\StoreAttendanceDeviceRequest;
use App\Http\Requests\Attendance\UpdateAttendanceDeviceRequest;
use App\Http\Resources\AttendanceDevicePunchResource;
use App\Http\Resources\AttendanceDeviceResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * 2.5 — Pointeuses ZKTeco : appareils, journal des pointages reçus, import
 * de fichier et association des badges inconnus.
 */
class AttendanceDeviceController extends Controller
{
    public function __construct(private readonly AttendanceDeviceService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return AttendanceDeviceResource::collection($this->service->listForActor($request->user()));
    }

    public function store(StoreAttendanceDeviceRequest $request): JsonResponse
    {
        $device = $this->service->createForActor($request->user(), $request->validated());

        return (new AttendanceDeviceResource($device))->response()->setStatusCode(201);
    }

    public function update(UpdateAttendanceDeviceRequest $request, AttendanceDevice $attendanceDevice): AttendanceDeviceResource
    {
        return new AttendanceDeviceResource(
            $this->service->updateForActor($request->user(), $attendanceDevice, $request->validated())
        );
    }

    public function destroy(Request $request, AttendanceDevice $attendanceDevice): JsonResponse
    {
        $this->service->deleteForActor($request->user(), $attendanceDevice);

        return response()->json(null, 204);
    }

    public function punches(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(AttendanceDevicePunch::STATUSES)],
            'device_id' => ['nullable', 'integer'],
            'employee_id' => ['nullable', 'integer'],
            'source' => ['nullable', Rule::in([AttendanceDevicePunch::SOURCE_PUSH, AttendanceDevicePunch::SOURCE_FILE])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        return AttendanceDevicePunchResource::collection($this->service->paginatePunches($request->user(), $filters, $perPage))
            ->additional(['meta' => ['counts' => $this->service->punchCounts($request->user(), $filters)]]);
    }

    public function import(ImportDevicePunchesRequest $request): JsonResponse
    {
        $result = $this->service->importForActor(
            $request->user(),
            (string) file_get_contents($request->file('file')->getRealPath()),
            $request->filled('device_id') ? (int) $request->input('device_id') : null,
            $request->input('timezone'),
        );

        return response()->json(['data' => $result]);
    }

    public function reprocess(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->reprocessForActor($request->user())]);
    }

    public function mapPin(MapDevicePinRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->mapPinForActor(
            $request->user(),
            (string) $request->input('device_pin'),
            (int) $request->input('employee_id'),
        )]);
    }
}
