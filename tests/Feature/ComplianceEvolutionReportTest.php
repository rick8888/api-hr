<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ComplianceEvolutionReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_admin_can_read_compliance_evolution_series(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $company = $admin->company;
        $employee = Employee::query()->where('company_id', $company->id)->firstOrFail();

        Payroll::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'country_id' => $company->country_id,
            'period' => now()->format('Y-m'),
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'gross' => 1500,
            'net' => 1200,
            'total_employer_charges' => 300,
            'currency' => $company->currency ?: 'MAD',
            'status' => Payroll::STATUS_VALIDATED,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/evolution?months=3')
            ->assertOk()
            ->assertJsonPath('data.months', 3);

        $series = $response->json('data.series');
        $this->assertIsArray($series);
        $this->assertCount(3, $series);
        $this->assertArrayHasKey('payroll', $series[0]);
        $this->assertArrayHasKey('declarations', $series[0]);
        $this->assertSame(1500.0, (float) $series[2]['payroll']['gross']);
    }
}
