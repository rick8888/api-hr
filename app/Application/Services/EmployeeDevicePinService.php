<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Employee\Models\Employee;
use Illuminate\Validation\ValidationException;

/**
 * Code de l'employé dans les pointeuses (employees.device_pin) : unicité dans
 * la société, sans tenir compte des zéros de tête, et libération des badges
 * restés sur des fiches supprimées (2.5).
 */
final class EmployeeDevicePinService
{
    public function __construct(
        private readonly AttendanceDevicePunchProcessor $processor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Enregistre (ou efface, si vide) le code pointeuse de l'employé.
     *
     * @return bool vrai si le code a changé
     */
    public function assign(Employee $employee, ?string $pin): bool
    {
        $pin = trim((string) $pin);
        $pin = $pin === '' ? null : $pin;
        $previous = $employee->device_pin;
        if ($pin === $previous) {
            return false;
        }

        if ($pin !== null) {
            $this->ensureAvailable($employee, $pin);
        }

        $employee->forceFill(['device_pin' => $pin])->save();
        $this->audit->log('employee.device_pin_mapped', $employee, ['device_pin' => $pin, 'previous' => $previous]);

        return true;
    }

    /**
     * Reprend les pointages en attente après un changement de code.
     *
     * @return array<string, int>
     */
    public function applyPending(int $companyId): array
    {
        return $this->processor->processPending($companyId);
    }

    private function ensureAvailable(Employee $employee, string $pin): void
    {
        $normalized = $this->processor->normalizePin($pin);
        $holders = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->whereKeyNot($employee->id)
            ->whereNotNull('device_pin')
            ->get(['id', 'device_pin', 'first_name', 'last_name', 'deleted_at'])
            ->filter(fn (Employee $e) => $this->processor->normalizePin((string) $e->device_pin) === $normalized);

        $active = $holders->first(fn (Employee $e) => ! $e->trashed());
        if ($active !== null) {
            throw ValidationException::withMessages([
                'device_pin' => sprintf('Ce badge est déjà associé à %s %s.', $active->first_name, $active->last_name),
            ]);
        }

        Employee::query()
            ->withoutGlobalScopes()
            ->whereKey($holders->modelKeys())
            ->update(['device_pin' => null]);
    }
}
