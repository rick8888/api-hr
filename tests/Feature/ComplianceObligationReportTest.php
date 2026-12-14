<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Country;
use App\Domain\Company\Models\Company;
use App\Domain\Compliance\Models\ComplianceObligation;
use App\Domain\Compliance\Models\Declaration;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ComplianceObligationReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_admin_can_read_only_the_compliance_calendar_for_its_company_country(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $companyCountryId = $admin->company?->country_id;
        $otherCountry = Country::query()
            ->whereKeyNot($companyCountryId)
            ->firstOrFail();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-obligations?country_id='.$otherCountry->id.'&is_active=true&per_page=200')
            ->assertOk()
            ->assertJsonPath('data.0.country_id', $companyCountryId);

        $this->assertSame(
            [$companyCountryId],
            array_values(array_unique(array_column($response->json('data'), 'country_id')))
        );
    }

    public function test_company_admin_can_get_monthly_amounts_by_obligation_and_download_the_pdf(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $company = $admin->company;
        $employee = Employee::query()
            ->where('company_id', $company->id)
            ->firstOrFail();

        $obligation = ComplianceObligation::query()->create([
            'country_id' => $company->country_id,
            'code' => 'TEST_PAYROLL_REPORT',
            'name' => 'Cotisations de test',
            'type' => ComplianceObligation::TYPE_SOCIAL,
            'authority' => 'Organisme test',
            'frequency' => ComplianceObligation::FREQUENCY_MONTHLY,
            'reference_period' => ComplianceObligation::REF_PREVIOUS_MONTH,
            'deadline_day_of_month' => 15,
            'is_active' => true,
            'settings' => ['linked_rule_codes' => ['TEST_COT']],
        ]);
        $payroll = Payroll::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'country_id' => $company->country_id,
            'period' => '2098-12',
            'period_start' => '2098-12-01',
            'period_end' => '2098-12-31',
            'currency' => 'MAD',
            'status' => Payroll::STATUS_VALIDATED,
        ]);
        $payroll->lines()->createMany([
            [
                'kind' => PayrollLine::KIND_TAX_EMPLOYEE,
                'code' => 'TEST_COT',
                'label' => 'Part salarié',
                'type' => PayrollLine::TYPE_DEDUCTION,
                'amount' => 12.50,
            ],
            [
                'kind' => PayrollLine::KIND_TAX_EMPLOYER,
                'code' => 'TEST_COT_ER',
                'label' => 'Part employeur',
                'type' => PayrollLine::TYPE_INFO,
                'amount' => 30.00,
            ],
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-01&company_id='.(int) $company->id)
            ->assertOk()
            ->assertJsonPath('data.payroll_count', 1)
            ->assertJsonPath('data.company.id', $company->id);

        $row = collect($response->json('data.obligations'))
            ->firstWhere('id', $obligation->id);
        $this->assertSame(12.5, $row['amounts'][0]['employee']);
        $this->assertEquals(30, $row['amounts'][0]['employer']);
        $this->assertEquals(42.5, $row['amounts'][0]['total']);

        $receipt = $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/compliance-declarations/receipt?period=2099-01&obligation_id='.$obligation->id)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $receipt->getContent());
        $this->assertStringContainsString('inline; filename="recu-declaration-', $receipt->headers->get('content-disposition'));

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/compliance-declarations/payment', [
                'period' => '2099-01',
                'obligation_id' => $obligation->id,
                'is_paid' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_paid', true)
            ->assertJsonPath('data.paid_by', $admin->name);

        $paidReport = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-01')
            ->assertOk();
        $paidRow = collect($paidReport->json('data.obligations'))->firstWhere('id', $obligation->id);
        $this->assertTrue($paidRow['payment']['is_paid']);
        $this->assertNotNull($paidRow['payment']['paid_at']);

        $otherCompany = Company::query()->whereKeyNot($company->id)->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-01&company_id='.$otherCompany->id)
            ->assertOk()
            ->assertJsonPath('data.company.id', $company->id);

        $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/compliance-declarations/report/pdf?period=2099-01')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/compliance-declarations/payment', [
                'period' => '2099-01',
                'obligation_id' => $obligation->id,
                'is_paid' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_paid', false);

        $this->assertNull(Declaration::query()
            ->where('company_id', $company->id)
            ->where('compliance_obligation_id', $obligation->id)
            ->where('period', '2099-01')
            ->firstOrFail()
            ->paid_at);
    }

    public function test_company_admin_can_track_filing_status_partial_payments_and_evidence(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $company = $admin->company;
        $employee = Employee::query()
            ->where('company_id', $company->id)
            ->firstOrFail();
        $obligation = ComplianceObligation::query()->create([
            'country_id' => $company->country_id,
            'code' => 'TEST_WORKFLOW',
            'name' => 'Déclaration workflow',
            'type' => ComplianceObligation::TYPE_SOCIAL,
            'authority' => 'Organisme test',
            'frequency' => ComplianceObligation::FREQUENCY_MONTHLY,
            'reference_period' => ComplianceObligation::REF_PREVIOUS_MONTH,
            'deadline_day_of_month' => 15,
            'is_active' => true,
            'settings' => ['linked_rule_codes' => ['TEST_COT']],
        ]);
        $payroll = Payroll::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'country_id' => $company->country_id,
            'period' => '2099-01',
            'period_start' => '2099-01-01',
            'period_end' => '2099-01-31',
            'currency' => 'MAD',
            'status' => Payroll::STATUS_VALIDATED,
        ]);
        $payroll->lines()->createMany([
            [
                'kind' => PayrollLine::KIND_TAX_EMPLOYEE,
                'code' => 'TEST_COT',
                'label' => 'Part salarié',
                'type' => PayrollLine::TYPE_DEDUCTION,
                'amount' => 12.50,
            ],
            [
                'kind' => PayrollLine::KIND_TAX_EMPLOYER,
                'code' => 'TEST_COT_ER',
                'label' => 'Part employeur',
                'type' => PayrollLine::TYPE_INFO,
                'amount' => 30.00,
            ],
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/compliance-declarations/filing', [
                'period' => '2099-02',
                'obligation_id' => $obligation->id,
                'status' => 'submitted',
                'external_reference' => 'REF-2099-02',
                'file' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.external_reference', 'REF-2099-02')
            ->assertJsonPath('data.has_file', true);

        $declaration = Declaration::query()
            ->where('company_id', $company->id)
            ->where('compliance_obligation_id', $obligation->id)
            ->where('period', '2099-02')
            ->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/compliance-declarations/{$declaration->id}/submission-file")
            ->assertOk();

        $otherTenant = User::factory()->create([
            'role' => 'tenant',
        ]);
        $this->actingAs($otherTenant, 'sanctum')
            ->getJson("/api/v1/compliance-declarations/{$declaration->id}/submission-file")
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/compliance-declarations/payments', [
                'period' => '2099-02',
                'obligation_id' => $obligation->id,
                'amount' => 12.5,
                'currency' => 'MAD',
                'paid_at' => '2099-03-01 10:00:00',
                'reference' => 'PAY-PART-1',
                'proof' => UploadedFile::fake()->image('payment.png'),
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', 12.5)
            ->assertJsonPath('data.has_proof', true);

        $reportResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-02')
            ->assertOk();
        $row = collect($reportResponse->json('data.obligations'))->firstWhere('id', $obligation->id);
        $this->assertSame('partial', $row['payment']['status']);
        $this->assertEquals(12.5, $row['amounts'][0]['paid']);
        $this->assertEquals(30, $row['amounts'][0]['remaining']);

        $paymentId = $row['payment']['payments'][0]['id'];
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/compliance-declarations/{$declaration->id}/payments/{$paymentId}/proof")
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/compliance-declarations/payments', [
                'period' => '2099-02',
                'obligation_id' => $obligation->id,
                'amount' => 30,
                'currency' => 'MAD',
                'paid_at' => '2099-03-02 10:00:00',
                'reference' => 'PAY-PART-2',
            ])
            ->assertCreated();

        $paidReport = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-02')
            ->assertOk();
        $paidRow = collect($paidReport->json('data.obligations'))->firstWhere('id', $obligation->id);
        $this->assertSame('paid', $paidRow['payment']['status']);
        $this->assertEquals(0, $paidRow['amounts'][0]['remaining']);
        $this->assertContains('payment_recorded', array_column($paidRow['history'], 'event'));
    }

    public function test_quarterly_and_annual_amounts_aggregate_only_their_reference_periods(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $company = $admin->company;
        $employee = Employee::query()
            ->where('company_id', $company->id)
            ->firstOrFail();
        $quarterly = ComplianceObligation::query()->create([
            'country_id' => $company->country_id,
            'code' => 'TEST_QUARTERLY_RANGE',
            'name' => 'Obligation trimestrielle',
            'type' => ComplianceObligation::TYPE_SOCIAL,
            'authority' => 'Organisme trimestriel',
            'frequency' => ComplianceObligation::FREQUENCY_QUARTERLY,
            'reference_period' => ComplianceObligation::REF_PREVIOUS_QUARTER,
            'deadline_day_of_month' => 15,
            'is_active' => true,
            'settings' => ['linked_rule_codes' => ['RANGE_TAX']],
        ]);
        $annual = ComplianceObligation::query()->create([
            'country_id' => $company->country_id,
            'code' => 'TEST_ANNUAL_RANGE',
            'name' => 'Obligation annuelle',
            'type' => ComplianceObligation::TYPE_FISCAL,
            'authority' => 'Organisme annuel',
            'frequency' => ComplianceObligation::FREQUENCY_ANNUAL,
            'reference_period' => ComplianceObligation::REF_PREVIOUS_YEAR,
            'due_rule' => ['type' => 'fixed_day', 'day' => 31, 'month' => 3],
            'is_active' => true,
            'settings' => ['linked_rule_codes' => ['RANGE_TAX']],
        ]);

        $annualPayrollToRemove = null;
        foreach (array_merge(
            array_map(fn (int $month) => sprintf('2099-%02d', $month), range(1, 3)),
            array_map(fn (int $month) => sprintf('2098-%02d', $month), range(1, 12)),
        ) as $period) {
            $start = \Carbon\Carbon::createFromFormat('Y-m', $period)->startOfMonth();
            $payroll = Payroll::query()->create([
                'company_id' => $company->id,
                'employee_id' => $employee->id,
                'country_id' => $company->country_id,
                'period' => $period,
                'period_start' => $start->toDateString(),
                'period_end' => $start->copy()->endOfMonth()->toDateString(),
                'currency' => 'MAD',
                'status' => Payroll::STATUS_VALIDATED,
            ]);
            if ($period === '2098-12') {
                $annualPayrollToRemove = $payroll;
            }
            $payroll->lines()->createMany([
                [
                    'kind' => PayrollLine::KIND_TAX_EMPLOYEE,
                    'code' => 'RANGE_TAX',
                    'label' => 'Part salarié',
                    'type' => PayrollLine::TYPE_DEDUCTION,
                    'amount' => 10,
                ],
                [
                    'kind' => PayrollLine::KIND_TAX_EMPLOYER,
                    'code' => 'RANGE_TAX_ER',
                    'label' => 'Part employeur',
                    'type' => PayrollLine::TYPE_INFO,
                    'amount' => 20,
                ],
            ]);
        }

        $quarterReport = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-04')
            ->assertOk();
        $quarterRow = collect($quarterReport->json('data.obligations'))->firstWhere('id', $quarterly->id);
        $this->assertSame('2099-01-01', $quarterRow['reference_period_start']);
        $this->assertSame('2099-03-31', $quarterRow['reference_period_end']);
        $this->assertSame('2099-04-15', $quarterRow['due_date']);
        $this->assertEquals(90, $quarterRow['amounts'][0]['total']);
        $this->assertNull(collect($quarterReport->json('data.obligations'))->firstWhere('id', $annual->id));

        $annualReport = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-03')
            ->assertOk();
        $annualRow = collect($annualReport->json('data.obligations'))->firstWhere('id', $annual->id);
        $this->assertSame('2098-01-01', $annualRow['reference_period_start']);
        $this->assertSame('2098-12-31', $annualRow['reference_period_end']);
        $this->assertSame('2099-03-31', $annualRow['due_date']);
        $this->assertEquals(360, $annualRow['amounts'][0]['total']);

        $annualPayrollToRemove->delete();
        $incompleteAnnualReport = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/compliance-declarations/report?period=2099-03')
            ->assertOk();
        $incompleteAnnualRow = collect($incompleteAnnualReport->json('data.obligations'))
            ->firstWhere('id', $annual->id);
        $this->assertFalse($incompleteAnnualRow['is_complete']);
        $this->assertSame(['2098-12'], $incompleteAnnualRow['missing_payroll_periods']);
        $this->assertNull($incompleteAnnualRow['amounts'][0]['total']);
    }
}
