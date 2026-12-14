<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Services\PayrollService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Engines\Exceptions\PayrollException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PayrollWorkflowHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_validated_or_paid_payroll_cannot_be_deleted(): void
    {
        $country = Country::query()->create([
            'code' => 'XX',
            'name' => 'Testland',
            'currency' => 'MAD',
        ]);
        $company = Company::query()->create([
            'name' => 'Acme',
            'country_id' => $country->id,
            'currency' => 'MAD',
        ]);
        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'country_id' => $country->id,
            'matricule' => 'EMP-ADA-001',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'is_active' => true,
        ]);

        $payroll = Payroll::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'country_id' => $country->id,
            'period' => '2099-01',
            'period_start' => '2099-01-01',
            'period_end' => '2099-01-31',
            'status' => Payroll::STATUS_VALIDATED,
            'currency' => 'MAD',
        ]);

        $service = app(PayrollService::class);

        $this->expectException(PayrollException::class);
        $this->expectExceptionMessage('Impossible de supprimer un bulletin');
        $service->delete($payroll);
    }

    public function test_paid_status_sets_paid_at(): void
    {
        $country = Country::query()->create([
            'code' => 'XY',
            'name' => 'Elsewhere',
            'currency' => 'MAD',
        ]);
        $company = Company::query()->create([
            'name' => 'Beta',
            'country_id' => $country->id,
            'currency' => 'MAD',
        ]);
        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'country_id' => $country->id,
            'matricule' => 'EMP-GRACE-001',
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'is_active' => true,
        ]);

        $payroll = Payroll::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'country_id' => $country->id,
            'period' => '2099-02',
            'period_start' => '2099-02-01',
            'period_end' => '2099-02-28',
            'status' => Payroll::STATUS_VALIDATED,
            'currency' => 'MAD',
            'snapshot' => [],
        ]);

        $updated = app(PayrollService::class)->updateStatus($payroll, Payroll::STATUS_PAID);

        $this->assertSame(Payroll::STATUS_PAID, $updated->status);
        $this->assertNotNull($updated->paid_at);
        $this->assertSame(Payroll::STATUS_PAID, $updated->snapshot['workflow']['status'] ?? null);
    }
}
