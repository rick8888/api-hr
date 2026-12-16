<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\EmployeeProfileLinker;
use App\Application\Services\PayrollAnnualSummaryService;
use App\Application\Services\SelfServicePayslipsService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 : livre de paie annuel et attestation annuelle de rémunérations.
 */
final class PayrollAnnualSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Employee $alice;

    private Employee $bruno;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Goma Trading', 'currency' => 'CDF']);
        $this->alice = $this->employee('GT-001', 'Alice', 'Mbuyi', ['tax_number' => 'A1234567X']);
        $this->bruno = $this->employee('GT-002', 'Bruno', 'Kalonji', []);
        $this->actor = User::query()->create([
            'name' => 'Paie',
            'email' => 'paie@goma.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);

        $this->payroll($this->alice, '2026-01', 1_000_000, cnss: 50_000, ipr: 80_000, er: 130_000);
        $this->payroll($this->alice, '2026-02', 1_200_000, cnss: 60_000, ipr: 110_000, er: 156_000);
        $this->payroll($this->bruno, '2026-02', 800_000, cnss: 40_000, ipr: 40_000, er: 104_000, status: Payroll::STATUS_PAID);
        // Exclus : bulletin non validé, autre année.
        $this->payroll($this->bruno, '2026-03', 800_000, cnss: 40_000, ipr: 40_000, er: 104_000, status: Payroll::STATUS_COMPUTED);
        $this->payroll($this->alice, '2025-12', 900_000, cnss: 45_000, ipr: 70_000, er: 117_000);

        PayrollPeriodClosure::query()->create(['company_id' => $this->company->id, 'period' => '2026-01', 'closed_at' => now()]);
    }

    public function test_annual_book_totals_by_employee_and_by_month(): void
    {
        $book = app(PayrollAnnualSummaryService::class)->book($this->company, 2026);

        $this->assertSame(['CNSS_RDC', 'IPR'], array_column($book['employee_tax_codes'], 'code'));
        $this->assertSame(['CNSS_RDC_ER'], array_column($book['employer_tax_codes'], 'code'));
        $this->assertCount(2, $book['employees']);

        $alice = $book['employees'][0];
        $this->assertSame('GT-001', $alice['matricule']);
        $this->assertSame(2, $alice['months']);
        $this->assertEqualsWithDelta(2_200_000.0, $alice['gross'], 0.01);
        $this->assertEqualsWithDelta(190_000.0, $alice['employee_taxes']['IPR'], 0.01);
        $this->assertEqualsWithDelta(110_000.0, $alice['employee_taxes']['CNSS_RDC'], 0.01);
        $this->assertEqualsWithDelta(2_200_000.0 - 300_000.0, $alice['net'], 0.01);
        $this->assertEqualsWithDelta(2_200_000.0 + 286_000.0, $alice['employer_cost'], 0.01);

        $this->assertSame(['2026-01', '2026-02'], array_column($book['months'], 'period'));
        $this->assertSame(2, $book['months'][1]['payrolls']);
        $this->assertEqualsWithDelta(2_000_000.0, $book['months'][1]['gross'], 0.01);

        $this->assertSame(3, $book['totals']['payrolls']);
        $this->assertEqualsWithDelta(3_000_000.0, $book['totals']['gross'], 0.01);
        $this->assertEqualsWithDelta(230_000.0, $book['totals']['employee_taxes']['IPR'], 0.01);
        $this->assertSame(['2026-01'], $book['closed_periods']);
        $this->assertContains('1 bulletin(s) non validé(s) exclu(s) du récapitulatif.', $book['warnings']);
        $this->assertContains('Mois non clôturés (montants encore modifiables) : 2026-02.', $book['warnings']);
    }

    public function test_csv_and_certificate_pdf(): void
    {
        $csv = $this->actingAs($this->actor, 'sanctum')
            ->get('/api/v1/payroll/annual-summary/csv?year=2026&company_id='.$this->company->id)
            ->assertOk();
        $this->assertStringContainsString('livre-de-paie-2026.csv', (string) $csv->headers->get('content-disposition'));
        $content = $csv->getContent();
        $this->assertStringContainsString('"Retenue IPR"', $content);
        $this->assertStringContainsString('GT-001;"Mbuyi Alice";2;2200000,00;', $content);
        $this->assertStringContainsString('TOTAL;"Goma Trading";3;3000000,00;', $content);

        $certificate = app(PayrollAnnualSummaryService::class)->certificate($this->alice, 2026);
        $this->assertSame(['Janvier 2026', 'Février 2026'], array_column($certificate['months'], 'label'));
        $this->assertSame('A1234567X', $certificate['employee']['tax_number']);
        $this->assertSame('attestation-remunerations-GT-001-2026', $certificate['filename']);

        $html = view('payroll.annual-certificate', ['c' => $certificate])->render();
        $this->assertStringContainsString('ATTESTATION ANNUELLE DE RÉMUNÉRATIONS ET DE RETENUES — 2026', $html);
        $this->assertStringContainsString('2 200 000,00', $html);
        $this->assertStringContainsString('[À VALIDER]', $html);

        $this->actingAs($this->actor, 'sanctum')
            ->get("/api/v1/payroll/annual-summary/employees/{$this->alice->id}/certificate?year=2026")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->actor, 'sanctum')
            ->getJson("/api/v1/payroll/annual-summary/employees/{$this->alice->id}/certificate?year=2024")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Aucun bulletin validé ou payé pour ce salarié en 2024.');
    }

    public function test_other_tenants_cannot_read_the_book_or_certificates(): void
    {
        $other = Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre', 'currency' => 'CDF']);
        $admin = User::query()->create([
            'name' => 'Admin autre',
            'email' => 'admin@autre.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);
        $admin->forceFill(['role' => 'admin', 'company_id' => $other->id])->save();

        // company_id demandé ignoré : l'admin ne voit que sa propre société (vide).
        $book = app(PayrollAnnualSummaryService::class)->bookForActor($admin, $this->company->id, 2026);
        $this->assertSame([], $book['employees']);
        $this->assertSame('Autre', $book['company']['name']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        app(PayrollAnnualSummaryService::class)->certificatePdfForActor($admin, $this->alice, 2026);
    }

    public function test_employee_downloads_only_their_own_certificates(): void
    {
        Carbon::setTestNow('2026-03-15');
        $this->alice->update(['email' => 'alice@goma.test']);
        $user = User::query()->create([
            'name' => 'Alice Mbuyi',
            'email' => 'alice@goma.test',
            'password' => 'secret-password',
            'role' => 'employee',
            'company_id' => $this->company->id,
        ]);
        $this->assertSame((int) $this->alice->id, (int) app(EmployeeProfileLinker::class)->findForUser($user)?->id);

        $service = app(SelfServicePayslipsService::class);
        $this->assertSame([
            ['year' => 2026, 'months' => 2, 'provisional' => true],
            ['year' => 2025, 'months' => 1, 'provisional' => false],
        ], $service->annualCertificatesForActor($user));

        $response = $service->downloadAnnualCertificateForActor($user, 2025);
        $this->assertStringContainsString('attestation-remunerations-GT-001-2025', (string) $response->headers->get('content-disposition'));

        $annual = app(PayrollAnnualSummaryService::class);
        $render = fn (int $year) => view('payroll.annual-certificate', ['c' => $annual->certificate($this->alice, $year)])->render();
        $this->assertStringContainsString('arrêtée à la paie de février 2026', $render(2026));
        $this->assertStringNotContainsString('provisoire', $render(2025));

        $this->getJson('/api/v1/self-service/annual-certificates')->assertUnauthorized();
        $this->expectException(PayrollException::class);
        $service->downloadAnnualCertificateForActor($user, 2024);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function employee(string $matricule, string $first, string $last, array $extra): Employee
    {
        return Employee::query()->create($extra + [
            'company_id' => $this->company->id,
            'country_id' => $this->company->country_id,
            'matricule' => $matricule,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2024-01-01',
            'currency' => 'CDF',
        ]);
    }

    private function payroll(Employee $employee, string $period, float $gross, float $cnss, float $ipr, float $er, string $status = Payroll::STATUS_VALIDATED): void
    {
        $payroll = Payroll::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'country_id' => $this->company->country_id,
            'period' => $period,
            'period_start' => $period.'-01',
            'period_end' => $period.'-28',
            'gross' => $gross,
            'taxable' => $gross - $cnss,
            'net' => $gross - $cnss - $ipr,
            'currency' => 'CDF',
            'status' => $status,
        ]);
        foreach ([['tax_employee', 'deduction', 'CNSS_RDC', 'CNSS salarié', $cnss], ['tax_employee', 'deduction', 'IPR', 'IPR', $ipr], ['tax_employer', 'info', 'CNSS_RDC_ER', 'CNSS employeur', $er]] as $i => [$kind, $type, $code, $label, $amount]) {
            $payroll->lines()->create([
                'kind' => $kind, 'type' => $type, 'code' => $code, 'label' => $label, 'amount' => $amount,
                'affects_gross' => false, 'affects_net' => $kind === 'tax_employee', 'sequence' => $i,
            ]);
        }
    }
}
