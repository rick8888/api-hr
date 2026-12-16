<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\DTO\Payroll\PayrollResult;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Engines\Exceptions\PayrollException;
use App\Engines\PayrollEngine;
use App\Domain\Tax\Models\LegalTax;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DrcTaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 1 RDC : paie bi-devise USD/CDF, personnes à charge (IPR),
 * INPP selon l'effectif, IERE expatriés, matrice d'assujettissement
 * (transport hors CNSS, logement exonéré sous plafond).
 */
final class DrcPayrollPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private Country $rdc;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(DrcTaxSeeder::class);

        $this->rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create([
            'country_id' => $this->rdc->id,
            'name' => 'Kinshasa Test SARL',
            'currency' => 'CDF',
            // Paie au forfait : pas de pointage dans ce scénario.
            'settings' => ['payroll' => ['lop_deduction_enabled' => false]],
        ]);
    }

    public function test_usd_contract_is_computed_in_cdf_with_dependents_exemptions_and_expat_tax(): void
    {
        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'CDF',
            'rate' => 2800,
            'rate_date' => '2026-11-30',
            'source' => 'BCC',
        ]);

        $employee = $this->employee(['is_expatriate' => true], baseSalary: 1000, currency: 'USD');
        foreach (['Grace', 'Divin', 'Merveille'] as $name) {
            EmployeeDependent::query()->create([
                'company_id' => $this->company->id,
                'employee_id' => $employee->id,
                'relationship' => EmployeeDependent::RELATIONSHIP_CHILD,
                'first_name' => $name,
                'is_tax_dependent' => true,
            ]);
        }
        // Personne à charge échue : ne doit pas compter.
        EmployeeDependent::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'relationship' => EmployeeDependent::RELATIONSHIP_CHILD,
            'first_name' => 'Ancien',
            'is_tax_dependent' => true,
            'ends_at' => '2026-01-31',
        ]);

        $result = $this->computePayroll($employee);

        // Conversion : 1 000 USD × 2 800 = 2 800 000 CDF.
        $this->assertSame('CDF', $result->currency);
        $this->assertSame('USD', $result->paymentCurrency);
        $this->assertEqualsWithDelta(2800.0, $result->exchangeRate, 0.0001);
        $this->assertEqualsWithDelta(2_800_000.0, $result->base, 0.01);

        // Brut = base + logement 10 % (280 000) + transport (150 000).
        $this->assertEqualsWithDelta(3_230_000.0, $result->gross, 0.01);
        $this->assertSame(3.0, $result->variables['DEPENDENTS']);
        $this->assertSame(1.0, $result->variables['HEADCOUNT']);
        $this->assertSame(1.0, $result->variables['IS_EXPAT']);

        // CNSS : assiette hors transport et hors logement exonéré = 2 800 000.
        $cnss = $this->line($result, 'CNSS_RDC');
        $this->assertEqualsWithDelta(2_800_000.0, $cnss['base'], 0.01);
        $this->assertEqualsWithDelta(140_000.0, $cnss['amount'], 0.01);
        $this->assertEqualsWithDelta(364_000.0, $this->line($result, 'CNSS_RDC_ER')['amount'], 0.01);

        // INPP : effectif 1 ⇒ 3 % du brut.
        $this->assertEqualsWithDelta(96_900.0, $this->line($result, 'INPP_ER')['amount'], 0.01);

        // IERE : expatrié ⇒ 25 % du brut, à charge de l'employeur.
        $this->assertEqualsWithDelta(807_500.0, $this->line($result, 'IERE_ER')['amount'], 0.01);

        // Imposable = base (logement totalement exonéré, transport non imposable) − CNSS.
        $this->assertEqualsWithDelta(2_660_000.0, $result->taxable, 0.01);

        // IPR barème = 508 559,55 ; plafond 30 % non atteint ; −6 % (3 personnes à charge).
        $ipr = $this->line($result, 'IPR');
        $this->assertEqualsWithDelta(478_045.98, $ipr['amount'], 0.01);

        // Net en CDF puis reconverti en USD pour le paiement.
        $this->assertEqualsWithDelta(3_230_000 - 140_000 - 478_045.98, $result->net, 0.01);
        $this->assertEqualsWithDelta(round($result->net / 2800, 2), $result->netPayment, 0.001);
    }

    public function test_local_employee_without_dependents_pays_no_iere_and_full_ipr(): void
    {
        $employee = $this->employee([], baseSalary: 2_800_000, currency: 'CDF');

        $result = $this->computePayroll($employee);

        $this->assertSame(1.0, $result->exchangeRate);
        $this->assertNull($this->findLine($result, 'IERE_ER'));
        $this->assertEqualsWithDelta(508_559.55, $this->line($result, 'IPR')['amount'], 0.01);
    }

    public function test_taxable_base_never_goes_negative(): void
    {
        // Brut composé uniquement d'un avantage exonéré d'IPR mais soumis à CNSS :
        // la retenue CNSS ne doit pas rendre l'assiette imposable négative.
        $employee = $this->employee([], baseSalary: 0, currency: 'CDF');
        $allowance = SalaryComponent::query()->create([
            'company_id' => $this->company->id,
            'country_id' => $this->rdc->id,
            'code' => 'PRIME_NON_IMPOSABLE',
            'name' => 'Prime non imposable',
            'type' => SalaryComponent::TYPE_EARNING,
            'calculation_type' => SalaryComponent::CALC_FIXED,
            'default_value' => 150_000,
            'is_taxable' => false,
            'affects_gross' => true,
            'affects_net' => true,
            'sequence' => 30,
        ]);
        $employee->salaryStructures()->first()->lines()->create([
            'salary_component_id' => $allowance->id,
            'sequence' => 5,
            'is_active' => true,
        ]);

        $result = $this->computePayroll($employee->fresh());

        $this->assertGreaterThan(0.0, $this->line($result, 'CNSS_RDC')['amount']);
        $this->assertSame(0.0, $result->taxable);
    }

    public function test_inpp_rate_drops_with_headcount(): void
    {
        $employee = $this->employee([], baseSalary: 1_000_000, currency: 'CDF');
        for ($i = 0; $i < 60; $i++) {
            Employee::query()->create([
                'company_id' => $this->company->id,
                'country_id' => $this->rdc->id,
                'matricule' => 'FILL-'.$i,
                'first_name' => 'Agent',
                'last_name' => (string) $i,
                'hired_at' => '2025-01-01',
            ]);
        }

        $result = $this->computePayroll($employee);

        $this->assertSame(61.0, $result->variables['HEADCOUNT']);
        // 51-300 salariés ⇒ 2 %.
        $this->assertEqualsWithDelta($result->gross * 0.02, $this->line($result, 'INPP_ER')['amount'], 0.01);
    }

    public function test_missing_exchange_rate_blocks_the_payroll(): void
    {
        $employee = $this->employee([], baseSalary: 1000, currency: 'USD');

        $this->expectException(PayrollException::class);
        $this->expectExceptionMessage('Aucun taux de change USD→CDF');

        $this->computePayroll($employee);
    }

    public function test_dated_tax_version_changes_only_the_months_from_its_effective_date(): void
    {
        $employee = $this->employee([], baseSalary: 2_800_000, currency: 'CDF');
        $tax = LegalTax::query()->where('country_id', $this->rdc->id)->where('code', 'CNSS_RDC')->firstOrFail();
        $before = $this->line($this->computePayroll($employee), 'CNSS_RDC')['amount'];
        $url = "/api/v1/legal-taxes/{$tax->id}/versions";
        $platform = User::query()->create(['name' => 'Plateforme', 'email' => 'plateforme@test.cd', 'password' => 'secret-password', 'role' => 'super_admin']);
        $values = [
            'employer_rate' => (float) $tax->employer_rate,
            'employee_rate' => (float) $tax->employee_rate * 2,
            'ceiling' => $tax->ceiling,
            'legal_reference' => 'Arrêté de test',
        ];

        // Réservé à la plateforme.
        $admin = User::query()->create(['name' => 'RH', 'email' => 'rh@test.cd', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $this->company->id]);
        $this->actingAs($admin, 'sanctum')->postJson($url, ['effective_from' => '2026-11-01'] + $values)->assertForbidden();

        $this->actingAs($platform, 'sanctum');
        $this->postJson($url, ['effective_from' => '2026-11-15'] + $values)->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->postJson($url, ['effective_from' => '2026-11-01', 'formula' => 'BASE *'] + $values)->assertUnprocessable();
        $this->postJson($url, ['effective_from' => '2026-11-01'] + $values)
            ->assertCreated()
            ->assertJsonPath('locked_payrolls', 0)
            ->assertJsonPath('data.versions.0.effective_from', '2026-11-01')
            ->assertJsonPath('data.versions.0.is_current', true)
            ->assertJsonPath('data.initial.is_current', false);
        $this->postJson($url, ['effective_from' => '2026-11-01'] + $values)->assertUnprocessable();
        // La liste des cotisations montre les valeurs en vigueur.
        $listed = collect($this->getJson("/api/v1/legal-taxes?country_id={$this->rdc->id}&per_page=50")->json('data'))->firstWhere('code', 'CNSS_RDC');
        $this->assertSame('2026-11-01', $listed['current']['effective_from']);
        $this->assertEqualsWithDelta($values['employee_rate'], $listed['current']['employee_rate'], 0.00001);

        // Novembre suit la nouvelle version, octobre garde l'ancienne ; la fiche ne change pas.
        $november = $this->computePayroll($employee->fresh());
        $this->assertEqualsWithDelta($before * 2, $this->line($november, 'CNSS_RDC')['amount'], 0.01);
        $this->assertEqualsWithDelta($before, $this->line($this->computePayroll($employee->fresh(), '2026-10'), 'CNSS_RDC')['amount'], 0.01);
        $this->assertEqualsWithDelta((float) $values['employee_rate'] / 2, (float) $tax->fresh()->employee_rate, 0.00001);

        // Une version déjà utilisée par un bulletin validé ne se supprime pas.
        $payroll = Payroll::query()->create([
            'company_id' => $this->company->id, 'employee_id' => $employee->id, 'country_id' => $this->rdc->id,
            'period' => '2026-11', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'gross' => 1, 'taxable' => 1, 'net' => 1, 'currency' => 'CDF', 'status' => Payroll::STATUS_VALIDATED,
        ]);
        $versionId = $tax->versions()->value('id');
        $this->deleteJson("{$url}/{$versionId}")->assertUnprocessable();
        $payroll->update(['status' => Payroll::STATUS_COMPUTED]);
        $this->deleteJson("{$url}/{$versionId}")->assertOk()->assertJsonCount(0, 'data.versions');
        $this->assertSame(2, \App\Domain\Audit\Models\AuditLog::query()->where('event', 'like', 'legal_tax.version_%')->count());
    }

    public function test_editing_a_tax_used_by_validated_payslips_requires_a_correction_reason(): void
    {
        $employee = $this->employee([], baseSalary: 2_800_000, currency: 'CDF');
        $tax = LegalTax::query()->where('country_id', $this->rdc->id)->where('code', 'CNSS_RDC')->firstOrFail();
        $tax->update(['applies_if' => 'BASE > 0']);
        $url = "/api/v1/legal-taxes/{$tax->id}";
        $this->actingAs(User::query()->create(['name' => 'Plateforme', 'email' => 'plateforme@test.cd', 'password' => 'secret-password', 'role' => 'super_admin']), 'sanctum');

        // Sans bulletin validé : modification libre, tracée ; une modification partielle garde la condition.
        $this->putJson($url, ['employee_rate' => 0.06])->assertOk();
        $this->assertSame('BASE > 0', $tax->fresh()->applies_if);

        Payroll::query()->create([
            'company_id' => $this->company->id, 'employee_id' => $employee->id, 'country_id' => $this->rdc->id,
            'period' => '2026-10', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'gross' => 1, 'taxable' => 1, 'net' => 1, 'currency' => 'CDF', 'status' => Payroll::STATUS_PAID,
        ]);
        // Le libellé reste modifiable ; pas le taux, sauf correction motivée.
        $this->putJson($url, ['name' => 'CNSS (renommée)'])->assertOk();
        $this->putJson($url, ['employee_rate' => 0.07])->assertUnprocessable()->assertJsonValidationErrors('correction_reason');
        $this->assertEqualsWithDelta(0.06, (float) $tax->fresh()->employee_rate, 0.00001);
        $this->putJson($url, ['employee_rate' => 0.07, 'correction_reason' => 'Erreur de saisie du taux'])->assertOk();
        $this->assertEqualsWithDelta(0.07, (float) $tax->fresh()->employee_rate, 0.00001);

        // Avec une version dès octobre, la fiche ne sert plus qu'aux mois antérieurs, sans bulletin validé : modification libre.
        $tax->versions()->create(['effective_from' => '2026-10-01', 'employer_rate' => 0.13, 'employee_rate' => 0.05]);
        $this->putJson($url, ['employee_rate' => 0.08])->assertOk();

        $audit = \App\Domain\Audit\Models\AuditLog::query()->where('event', 'legal_tax.calculation_corrected')->get();
        $this->assertCount(3, $audit);
        $this->assertSame('Erreur de saisie du taux', $audit[1]->payload['reason']);
    }

    public function test_same_matricule_is_allowed_in_two_companies(): void
    {
        $other = Company::query()->create([
            'country_id' => $this->rdc->id,
            'name' => 'Lubumbashi Test SARL',
            'currency' => 'CDF',
        ]);

        foreach ([$this->company, $other] as $company) {
            Employee::query()->create([
                'company_id' => $company->id,
                'country_id' => $this->rdc->id,
                'matricule' => 'EMP001',
                'first_name' => 'Jean',
                'last_name' => 'Mbuyi',
            ]);
        }

        $this->assertSame(2, Employee::query()->where('matricule', 'EMP001')->count());
    }

    /** @param array<string, mixed> $attributes */
    private function employee(array $attributes, float $baseSalary, string $currency): Employee
    {
        $employee = Employee::query()->create($attributes + [
            'company_id' => $this->company->id,
            'country_id' => $this->rdc->id,
            'matricule' => 'CD-'.uniqid(),
            'first_name' => 'Patrick',
            'last_name' => 'Ilunga',
            'hired_at' => '2024-01-01',
            'currency' => $currency,
        ]);

        $transport = SalaryComponent::query()->firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'PRIME_TRANSPORT'],
            [
                'country_id' => $this->rdc->id,
                'name' => 'Prime de transport',
                'type' => SalaryComponent::TYPE_EARNING,
                'calculation_type' => SalaryComponent::CALC_FIXED,
                'default_value' => 150_000,
                'is_taxable' => false,
                'affects_gross' => true,
                'affects_net' => true,
                'excluded_tax_codes' => ['CNSS_RDC'],
                'sequence' => 10,
            ],
        );
        $housing = SalaryComponent::query()->firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'PRIME_LOGEMENT'],
            [
                'country_id' => $this->rdc->id,
                'name' => 'Indemnité de logement',
                'type' => SalaryComponent::TYPE_EARNING,
                'calculation_type' => SalaryComponent::CALC_PERCENT,
                'default_value' => 0.10,
                'base_target' => 'BASE',
                'is_taxable' => true,
                'affects_gross' => true,
                'affects_net' => true,
                'exemption_cap_formula' => 'BASE_SALARY * 0.3',
                'excluded_tax_codes' => ['CNSS_RDC'],
                'sequence' => 20,
            ],
        );

        $structure = EmployeeSalaryStructure::query()->create([
            'employee_id' => $employee->id,
            'name' => 'Contrat',
            'base_salary' => $baseSalary,
            'currency' => $currency,
            'effective_from' => '2026-01-01',
            'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
        ]);
        foreach ([$transport, $housing] as $i => $component) {
            $structure->lines()->create([
                'salary_component_id' => $component->id,
                'sequence' => $i,
                'is_active' => true,
            ]);
        }

        return $employee->fresh();
    }

    private function computePayroll(Employee $employee, string $period = '2026-11'): PayrollResult
    {
        return app(PayrollEngine::class)->run($employee, $period, assumeUnrecordedAttendancePayable: true);
    }

    /** @return array{base: float, amount: float} */
    private function line(PayrollResult $result, string $code): array
    {
        $line = $this->findLine($result, $code);
        $this->assertNotNull($line, "Ligne {$code} absente du bulletin.");

        return $line;
    }

    /** @return array{base: float, amount: float}|null */
    private function findLine(PayrollResult $result, string $code): ?array
    {
        foreach ($result->lines as $line) {
            if ($line->code === $code) {
                return ['base' => $line->baseAmount, 'amount' => $line->amount];
            }
        }

        return null;
    }
}
