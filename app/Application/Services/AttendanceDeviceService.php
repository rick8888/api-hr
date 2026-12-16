<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceDevicePunch;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pointeuses de la société et journal de leurs pointages (2.5).
 */
final class AttendanceDeviceService
{
    public function __construct(
        private readonly AttendanceDevicePunchIngestor $ingestor,
        private readonly AttendanceDevicePunchProcessor $processor,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, AttendanceDevice> */
    public function listForActor(User $actor): Collection
    {
        $companyId = $this->companyId($actor);

        return AttendanceDevice::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->with('site:id,name')
            ->withCount([
                'punches as unmatched_count' => fn (Builder $q) => $q->where('status', AttendanceDevicePunch::STATUS_UNMATCHED),
                'punches as rejected_count' => fn (Builder $q) => $q->where('status', AttendanceDevicePunch::STATUS_REJECTED),
            ])
            ->orderBy('name')
            ->get();
    }

    /** @param array<string, mixed> $data */
    public function createForActor(User $actor, array $data): AttendanceDevice
    {
        $companyId = $this->companyId($actor);
        $this->ensureSerialAvailable((string) $data['serial_number']);
        $this->ensureSite($companyId, $data['site_id'] ?? null);

        $device = AttendanceDevice::query()->create($this->attributes($data) + ['company_id' => $companyId]);
        $this->audit->log('attendance_device.created', $device, ['serial_number' => $device->serial_number]);

        return $device->load('site:id,name');
    }

    /** @param array<string, mixed> $data */
    public function updateForActor(User $actor, AttendanceDevice $device, array $data): AttendanceDevice
    {
        $companyId = $this->companyId($actor);
        $this->ensureOwns($companyId, $device);
        if (isset($data['serial_number'])) {
            $this->ensureSerialAvailable((string) $data['serial_number'], (int) $device->id);
        }
        if (array_key_exists('site_id', $data)) {
            $this->ensureSite($companyId, $data['site_id']);
        }

        $device->fill($this->attributes($data))->save();
        $this->audit->log('attendance_device.updated', $device, ['serial_number' => $device->serial_number]);

        return $device->load('site:id,name');
    }

    public function deleteForActor(User $actor, AttendanceDevice $device): void
    {
        $this->ensureOwns($this->companyId($actor), $device);
        $this->audit->log('attendance_device.deleted', $device, ['serial_number' => $device->serial_number]);
        $device->delete();
    }

    /** @param array<string, mixed> $filters */
    public function paginatePunches(User $actor, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->punchQuery($this->companyId($actor), $filters)
            ->with(['employee:id,first_name,last_name,matricule,device_pin', 'device:id,name'])
            ->orderByDesc('punched_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Nombre de pointages par statut (mêmes filtres, hors statut).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function punchCounts(User $actor, array $filters): array
    {
        unset($filters['status']);
        $counts = $this->punchQuery($this->companyId($actor), $filters)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $result = [];
        foreach (AttendanceDevicePunch::STATUSES as $status) {
            $result[$status] = (int) ($counts[$status] ?? 0);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function importForActor(User $actor, string $content, ?int $deviceId, ?string $timezone): array
    {
        $companyId = $this->companyId($actor);
        $device = null;
        if ($deviceId !== null) {
            $device = AttendanceDevice::query()->withoutGlobalScopes()->whereKey($deviceId)->first();
            $this->ensureOwns($companyId, $device);
        }

        $result = $this->ingestor->ingestFile($companyId, $device, $content, $timezone);
        $this->audit->log('attendance_device.file_imported', $device, [
            'batch' => $result['batch'],
            'created' => $result['created'],
            'applied' => $result['applied'],
            'unmatched' => $result['unmatched'],
        ]);

        return $result;
    }

    /** @return array<string, int> */
    public function reprocessForActor(User $actor): array
    {
        return $this->processor->processPending($this->companyId($actor));
    }

    /**
     * Associe un badge inconnu à un employé puis reprend ses pointages.
     *
     * @return array<string, int>
     */
    public function mapPinForActor(User $actor, string $pin, int $employeeId): array
    {
        $companyId = $this->companyId($actor);
        $pin = trim($pin);

        $employee = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($employeeId)
            ->first();
        if ($employee === null) {
            throw ValidationException::withMessages(['employee_id' => 'Employé introuvable.']);
        }

        $normalized = $this->processor->normalizePin($pin);
        $taken = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKeyNot($employee->id)
            ->whereNotNull('device_pin')
            ->get(['id', 'device_pin', 'first_name', 'last_name'])
            ->first(fn (Employee $e) => $this->processor->normalizePin((string) $e->device_pin) === $normalized);
        if ($taken !== null) {
            throw ValidationException::withMessages([
                'device_pin' => sprintf('Ce badge est déjà associé à %s %s.', $taken->first_name, $taken->last_name),
            ]);
        }

        $previous = $employee->device_pin;
        $employee->forceFill(['device_pin' => $pin])->save();
        $this->audit->log('employee.device_pin_mapped', $employee, ['device_pin' => $pin, 'previous' => $previous]);

        // Les pointages déjà rattachés via l'ancien badge (ou le matricule) restent acquis ;
        // les pointages du nouveau badge sont repris.
        return $this->processor->processPending($companyId);
    }

    /** @param array<string, mixed> $filters */
    private function punchQuery(int $companyId, array $filters): Builder
    {
        return AttendanceDevicePunch::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', (string) $v))
            ->when($filters['device_id'] ?? null, fn (Builder $q, $v) => $q->where('attendance_device_id', (int) $v))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $v) => $q->where('employee_id', (int) $v))
            ->when($filters['source'] ?? null, fn (Builder $q, $v) => $q->where('source', (string) $v))
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->where('punched_at', '>=', $v.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->where('punched_at', '<=', $v.' 23:59:59'))
            ->when($filters['search'] ?? null, function (Builder $q, $v) {
                $term = '%'.trim((string) $v).'%';
                $q->where(function (Builder $w) use ($term) {
                    $w->where('device_pin', 'like', $term)
                        ->orWhereHas('employee', fn (Builder $e) => $e->withoutGlobalScopes()
                            ->where('first_name', 'like', $term)
                            ->orWhere('last_name', 'like', $term)
                            ->orWhere('matricule', 'like', $term));
                });
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip([
            'name', 'serial_number', 'model', 'site_id', 'timezone', 'allowed_ips', 'is_active',
        ]));
        if (isset($attributes['serial_number'])) {
            $attributes['serial_number'] = strtoupper(trim((string) $attributes['serial_number']));
        }

        return $attributes;
    }

    private function ensureSerialAvailable(string $serial, ?int $ignoreId = null): void
    {
        $exists = AttendanceDevice::query()
            ->withoutGlobalScopes()
            ->withTrashed()
            ->where('serial_number', strtoupper(trim($serial)))
            ->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['serial_number' => 'Ce numéro de série est déjà enregistré.']);
        }
    }

    private function ensureSite(int $companyId, mixed $siteId): void
    {
        if ($siteId === null || $siteId === '') {
            return;
        }
        $exists = Site::query()->where('company_id', $companyId)->whereKey((int) $siteId)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['site_id' => 'Site introuvable.']);
        }
    }

    private function ensureOwns(int $companyId, ?AttendanceDevice $device): void
    {
        if ($device === null || (int) $device->company_id !== $companyId) {
            throw new NotFoundHttpException('Pointeuse introuvable.');
        }
    }

    private function companyId(User $actor): int
    {
        if ($actor->company_id === null) {
            throw new AuthorizationException('Un compte entreprise actif est requis.');
        }

        return (int) $actor->company_id;
    }
}
