<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Models\User;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ayants droit d'un salarié (personnes à charge fiscales, allocations familiales).
 */
final class EmployeeDependentService
{
    public function __construct(private readonly TenantCompanyScope $scope) {}

    /** @return Collection<int, EmployeeDependent> */
    public function listForActor(User $actor, Employee $employee): Collection
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return $employee->dependents()
            ->orderBy('relationship')
            ->orderBy('date_of_birth')
            ->get();
    }

    /** @param array<string, mixed> $data */
    public function createForActor(User $actor, Employee $employee, array $data): EmployeeDependent
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        return $employee->dependents()->create($data + [
            'company_id' => $employee->company_id,
        ]);
    }

    /** @param array<string, mixed> $data */
    public function updateForActor(User $actor, Employee $employee, EmployeeDependent $dependent, array $data): EmployeeDependent
    {
        $this->assertBelongs($actor, $employee, $dependent);
        unset($data['company_id'], $data['employee_id']);
        $dependent->update($data);

        return $dependent->refresh();
    }

    public function deleteForActor(User $actor, Employee $employee, EmployeeDependent $dependent): void
    {
        $this->assertBelongs($actor, $employee, $dependent);
        $dependent->delete();
    }

    private function assertBelongs(User $actor, Employee $employee, EmployeeDependent $dependent): void
    {
        $this->scope->ensureOwnsCompany($actor, $employee->company_id);

        if ((int) $dependent->employee_id !== (int) $employee->id) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }
    }
}
