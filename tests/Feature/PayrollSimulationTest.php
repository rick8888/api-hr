<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\PayrollSimulationService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Currency\Models\ExchangeRate;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DrcTaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 : simulateur brut ↔ net (moteur réel, aucune écriture persistée).
 */
final class PayrollSimulationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $actor;

    private SalaryComponent $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(DrcTaxSeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create([
            'country_id' => $rdc->id,
            'name' => 'Bukavu Services',
            'currency' => 'CDF',
            'settings' => ['payroll' => ['lop_deduction_enabled' => false]],
        ]);
        $this->transport = SalaryComponent::query()->create([
            'company_id' => $this->company->id,
            'country_id' => $rdc->id,
            'code' => 'PRIME_TRANSPORT',
            'name' => 'Indemnité de transport',
            'type' => 'earning',
            'calculation_type' => 'fixed',
            'default_value' => 150_000,
            'is_taxable' => false,
            'affects_gross' => true,
            'affects_net' => true,
            'is_active' => true,
        ]);
        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'CDF',
            'rate' => 2800,
            'rate_date' => '2026-11-01',
            'source' => 'BCC',
        ]);
        $this->actor = User::query()->create([
            'name' => 'RH',
            'email' => 'rh@bukavu.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);
    }

    public function test_gross_to_net_uses_the_real_engine_and_persists_nothing(): void
    {
        $result = $this->service()->simulateForActor($this->actor, $this->company->id, [
            'mode' => PayrollSimulationService::MODE_GROSS_TO_NET,
            'amount' => 2_000_000,
            'period' => '2026-11',
            'dependents' => 2,
            'components' => [['id' => $this->transport->id]],
        ]);

        $this->assertEqualsWithDelta(2_000_000.0, $result['base_salary'], 0.01);
        $this->assertEqualsWithDelta(2_150_000.0, $result['summary']['gross'], 0.01);
        $codes = array_column($result['lines'], 'code');
        $this->assertContains('PRIME_TRANSPORT', $codes);
        $this->assertContains('CNSS_RDC', $codes);
        $this->assertContains('IPR', $codes);
        $this->assertLessThan(2_150_000.0, $result['net_payment']);
        $this->assertGreaterThan($result['summary']['gross'], $result['employer_cost']);

        // Plus de personnes à charge → IPR plus faible → net plus élevé.
        $single = $this->service()->simulateForActor($this->actor, $this->company->id, [
            'mode' => PayrollSimulationService::MODE_GROSS_TO_NET,
            'amount' => 2_000_000,
            'period' => '2026-11',
            'components' => [['id' => $this->transport->id]],
        ]);
        $this->assertGreaterThan($single['net_payment'], $result['net_payment']);

        $this->assertSame(0, Employee::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, EmployeeSalaryStructure::query()->count());
        $this->assertSame(0, EmployeeDependent::query()->withoutGlobalScopes()->count());
    }

    public function test_net_to_gross_finds_the_base_salary_for_a_usd_net(): void
    {
        $result = $this->service()->simulateForActor($this->actor, $this->company->id, [
            'mode' => PayrollSimulationService::MODE_NET_TO_GROSS,
            'amount' => 1500,
            'currency' => 'USD',
            'period' => '2026-11',
            'is_expatriate' => true,
        ]);

        $this->assertSame('USD', $result['contract_currency']);
        $this->assertSame('CDF', $result['fiscal_currency']);
        $this->assertEqualsWithDelta(1500.0, $result['net_payment'], 0.01);
        $this->assertGreaterThan(1500.0, $result['base_salary']);
        $this->assertContains('IERE_ER', array_column($result['lines'], 'code'));

        // Aller-retour : le brut trouvé redonne le même net.
        $check = $this->service()->simulateForActor($this->actor, $this->company->id, [
            'mode' => PayrollSimulationService::MODE_GROSS_TO_NET,
            'amount' => $result['base_salary'],
            'currency' => 'USD',
            'period' => '2026-11',
            'is_expatriate' => true,
        ]);
        $this->assertEqualsWithDelta(1500.0, $check['net_payment'], 0.05);
    }

    public function test_http_endpoints_validate_and_isolate_components(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->getJson('/api/v1/payroll/simulator/components?company_id='.$this->company->id)
            ->assertOk()->assertJsonPath('data.0.code', 'PRIME_TRANSPORT');

        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/payroll/simulator', ['company_id' => $this->company->id, 'mode' => 'net_to_gross'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/payroll/simulator', [
                'company_id' => $this->company->id,
                'mode' => 'gross_to_net',
                'amount' => 1_000_000,
                'period' => '2026-11',
            ])
            ->assertOk()->assertJsonPath('data.base_salary', 1000000);

        // Une rubrique d'une autre société est refusée.
        $other = Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre', 'currency' => 'CDF']);
        $foreign = $this->transport->replicate()->fill(['company_id' => $other->id]);
        $foreign->save();
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/payroll/simulator', [
                'company_id' => $this->company->id,
                'mode' => 'gross_to_net',
                'amount' => 1_000_000,
                'period' => '2026-11',
                'components' => [['id' => $foreign->id]],
            ])
            ->assertUnprocessable()->assertJsonPath('message', "Rubrique #{$foreign->id} inconnue pour cette société.");
    }

    public function test_pdf_for_a_candidate_hides_the_employer_cost_unless_requested(): void
    {
        $input = [
            'company_id' => $this->company->id,
            'mode' => 'net_to_gross',
            'amount' => 1000,
            'currency' => 'USD',
            'period' => '2026-11',
            'dependents' => 2,
            'candidate_name' => 'Aïcha Mbuyi',
            'job_title' => 'Comptable',
        ];
        $response = $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/payroll/simulator/pdf', $input)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('simulation-salaire-aicha-mbuyi-2026-11.pdf', (string) $response->headers->get('content-disposition'));

        $document = $this->service()->documentForActor($this->actor, $this->company->id, $input);
        $html = view('payroll.simulation', ['s' => $document])->render();
        $this->assertStringContainsString('Aïcha Mbuyi', $html);
        $this->assertStringContainsString('1 000,00 USD', $html);
        $this->assertStringContainsString('novembre 2026', $html);
        $this->assertStringContainsString('sans valeur contractuelle', $html);
        $this->assertStringNotContainsString('Coût total mensuel', $html);

        $html = view('payroll.simulation', ['s' => ['show_employer_cost' => true] + $document])->render();
        $this->assertStringContainsString('Coût total mensuel', $html);
        $this->assertSame(0, Employee::query()->withoutGlobalScopes()->count());
    }

    private function service(): PayrollSimulationService
    {
        return app(PayrollSimulationService::class);
    }
}
