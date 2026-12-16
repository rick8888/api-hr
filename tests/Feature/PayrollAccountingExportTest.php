<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\PayrollAccountingExportService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollLine;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 : journal de paie SYSCOHADA (équilibre, ventilation national /
 * expatrié, surcharges société, CSV, isolation des sociétés).
 */
final class PayrollAccountingExportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create([
            'country_id' => $rdc->id,
            'code' => 'CPT-CD',
            'name' => 'Lubumbashi Mines SARL',
            'currency' => 'CDF',
        ]);
        $this->admin = User::query()->create([
            'name' => 'Comptable',
            'email' => 'compta@lubumbashi.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);

        $local = $this->employee('LM-001', ['nationality' => 'CD']);
        $expat = $this->employee('LM-002', ['nationality' => 'BE', 'is_expatriate' => true]);

        // Local : brut 1 150 000 (base 1 000 000 + transport 150 000), CNSS 5 % sur 1 000 000, IPR 100 000.
        $this->payroll($local, net: 1_000_000, lines: [
            ['component', 'earning', 'BASE_SALARY', 1_000_000],
            ['component', 'earning', 'PRIME_TRANSPORT', 150_000],
            ['tax_employee', 'deduction', 'CNSS_RDC', 50_000],
            ['tax_employee', 'deduction', 'IPR', 100_000],
            ['tax_employer', 'info', 'CNSS_RDC_ER', 130_000],
            ['tax_employer', 'info', 'INPP_ER', 34_500],
        ]);
        // Expatrié : brut 5 000 000 + logement 500 000, CNSS 250 000, IPR 1 400 000, avance 100 000, IERE 1 375 000.
        $this->payroll($expat, net: 3_750_000, lines: [
            ['component', 'earning', 'BASE_SALARY', 5_000_000],
            ['component', 'earning', 'PRIME_LOGEMENT', 500_000],
            ['tax_employee', 'deduction', 'CNSS_RDC', 250_000],
            ['tax_employee', 'deduction', 'IPR', 1_400_000],
            ['modifier', 'deduction', 'AVANCE_SALAIRE', 100_000],
            ['tax_employer', 'info', 'CNSS_RDC_ER', 650_000],
            ['tax_employer', 'info', 'IERE_ER', 1_375_000],
        ]);
        // Bulletin non validé : exclu.
        $this->payroll($this->employee('LM-003', []), net: 999, lines: [
            ['component', 'earning', 'BASE_SALARY', 999],
        ], status: Payroll::STATUS_COMPUTED);
    }

    public function test_journal_is_balanced_and_split_between_national_and_foreign_staff(): void
    {
        $export = app(PayrollAccountingExportService::class)->build($this->company->fresh('country'), '2026-11');

        $this->assertSame('SYSCOHADA', $export['plan']);
        $this->assertSame('SAL-202611', $export['piece']);
        $this->assertSame('2026-11-30', $export['entry_date']);
        $this->assertSame(2, $export['payrolls_included']);
        $this->assertTrue($export['totals']['balanced']);
        // Débits = bruts (6 650 000) + charges patronales (2 189 500).
        $this->assertEqualsWithDelta(8_839_500.0, $export['totals']['debit'], 0.001);
        $this->assertContains('1 bulletin(s) non validé(s) exclu(s) de l\'export.', $export['warnings']);

        $this->assertEqualsWithDelta(1_000_000.0, $this->debit($export, '6611'), 0.001);
        $this->assertEqualsWithDelta(5_000_000.0, $this->debit($export, '6621'), 0.001);
        $this->assertEqualsWithDelta(150_000.0, $this->debit($export, '6634'), 0.001);
        $this->assertEqualsWithDelta(500_000.0, $this->debit($export, '6631'), 0.001);
        $this->assertEqualsWithDelta(130_000.0, $this->debit($export, '6641'), 0.001);
        $this->assertEqualsWithDelta(650_000.0, $this->debit($export, '6642'), 0.001);
        $this->assertEqualsWithDelta(34_500.0, $this->debit($export, '6415'), 0.001);
        $this->assertEqualsWithDelta(1_375_000.0, $this->debit($export, '6413'), 0.001);

        // CNSS salariale + patronale, IPR, INPP, IERE, avance, nets par matricule.
        $this->assertEqualsWithDelta(1_080_000.0, $this->credit($export, '4311'), 0.001);
        $this->assertEqualsWithDelta(1_500_000.0, $this->credit($export, '4472'), 0.001);
        $this->assertEqualsWithDelta(34_500.0, $this->credit($export, '4380'), 0.001);
        $this->assertEqualsWithDelta(1_375_000.0, $this->credit($export, '4421'), 0.001);
        $this->assertEqualsWithDelta(100_000.0, $this->credit($export, '4210', 'LM-002'), 0.001);
        $this->assertEqualsWithDelta(1_000_000.0, $this->credit($export, '4220', 'LM-001'), 0.001);
        $this->assertEqualsWithDelta(3_750_000.0, $this->credit($export, '4220', 'LM-002'), 0.001);
    }

    public function test_company_can_override_accounts_and_journal(): void
    {
        $this->company->update(['settings' => ['accounting' => [
            'journal' => 'PAIE',
            'accounts' => ['personnel_payable' => '42200000'],
            'codes' => ['PRIME_TRANSPORT' => '66380000'],
        ]]]);

        $export = app(PayrollAccountingExportService::class)->build($this->company->fresh('country'), '2026-11');

        $this->assertSame('PAIE-202611', $export['piece']);
        $this->assertEqualsWithDelta(150_000.0, $this->debit($export, '66380000'), 0.001);
        $this->assertEqualsWithDelta(1_000_000.0, $this->credit($export, '42200000', 'LM-001'), 0.001);
        $this->assertTrue($export['totals']['balanced']);
    }

    public function test_accounts_are_customised_from_the_api(): void
    {
        $this->company->update(['settings' => ['payroll' => ['lop_deduction_enabled' => false]]]);
        $url = '/api/v1/payroll/accounting-settings?company_id='.$this->company->id;
        $this->actingAs($this->admin, 'sanctum');

        $shown = $this->getJson($url)->assertOk()->assertJsonPath('data.default_journal', 'SAL')->json('data');
        $this->assertContains('PRIME_TRANSPORT', array_column($shown['available_codes'], 'code'));

        $this->putJson($url, ['accounts' => ['inconnu' => '4000'], 'codes' => []])->assertUnprocessable();
        $this->putJson($url, ['accounts' => ['personnel_payable' => '42-20'], 'codes' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('accounts.personnel_payable');

        $this->putJson($url, [
            'journal' => 'PAIE',
            'accounts' => ['personnel_payable' => '42200000', 'salary_national' => '6611', 'withholding_tax' => null],
            'codes' => [['code' => 'prime_transport', 'account' => '66380000']],
        ])->assertOk()->assertJsonPath('data.codes.0.code', 'PRIME_TRANSPORT');

        // Seuls les écarts avec le plan sont gardés ; les autres réglages sont conservés.
        $settings = $this->company->fresh()->settings;
        $this->assertSame(['personnel_payable' => '42200000'], $settings['accounting']['accounts']);
        $this->assertFalse($settings['payroll']['lop_deduction_enabled']);

        $export = app(PayrollAccountingExportService::class)->build($this->company->fresh('country'), '2026-11');
        $this->assertSame('PAIE-202611', $export['piece']);
        $this->assertEqualsWithDelta(1_000_000.0, $this->credit($export, '42200000', 'LM-001'), 0.001);
        $this->assertStringStartsWith('Personnel, rémunérations dues', collect($export['entries'])->firstWhere('account', '42200000')['label']);

        $this->putJson($url, ['journal' => null, 'accounts' => [], 'codes' => []])->assertOk();
        $this->assertSame([], $this->company->fresh()->settings['accounting']);
    }

    public function test_platform_dated_plan_applies_from_its_month(): void
    {
        $url = '/api/v1/country-rules/cd/accounting';
        $this->actingAs($this->admin, 'sanctum');
        $plan = $this->getJson($url)->assertOk()->assertJsonPath('data.name', 'SYSCOHADA')->json('data.file_default');

        $broken = $plan;
        $broken['default_earning_account'] = 'inexistant';
        $this->postJson($url, ['effective_from' => '2026-11-01', 'payload' => $broken])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Comptes inconnus du plan : inexistant.');

        $plan['accounts']['personnel_payable']['number'] = '42210000';
        $this->postJson($url, ['effective_from' => '2026-11-01', 'payload' => $plan, 'legal_reference' => 'Note expert-comptable'])
            ->assertCreated()
            ->assertJsonPath('data.versions.0.effective_from', '2026-11-01');

        $service = app(PayrollAccountingExportService::class);
        $this->assertEqualsWithDelta(1_000_000.0, $this->credit($service->build($this->company->fresh('country'), '2026-11'), '42210000', 'LM-001'), 0.001);
        // Une version déjà en vigueur ne se supprime pas.
        $id = $this->getJson($url)->json('data.versions.0.id');
        $this->deleteJson("{$url}/{$id}")->assertUnprocessable();
    }

    public function test_csv_download_and_api_preview(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/payroll/accounting-export?period=2026-11&company_id='.$this->company->id)
            ->assertOk()
            ->assertJsonPath('data.plan', 'SYSCOHADA')
            ->assertJsonPath('data.totals.balanced', true);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/v1/payroll/accounting-export/csv?period=2026-11&company_id='.$this->company->id)
            ->assertOk();

        $this->assertStringContainsString('journal-paie-SYSCOHADA-2026-11.csv', (string) $response->headers->get('content-disposition'));
        $csv = $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Journal;Date;Pièce;Compte;"Compte auxiliaire";Libellé;Débit;Crédit;Devise', $csv);
        $this->assertStringContainsString('SAL;30/11/2026;SAL-202611;4220;LM-002;', $csv);
        $this->assertStringContainsString(';3750000,00;CDF', $csv);
    }

    public function test_unsupported_country_and_other_tenants_are_rejected(): void
    {
        $morocco = Country::query()->where('code', 'MA')->firstOrFail();
        $other = Company::query()->create(['country_id' => $morocco->id, 'code' => 'CPT-MA', 'name' => 'Casa SARL', 'currency' => 'MAD']);
        $tenantAdmin = User::query()->create([
            'name' => 'Admin Casa',
            'email' => 'admin@casa.test',
            'password' => 'secret-password',
            'role' => 'admin',
            'company_id' => $other->id,
        ]);

        // Plan SYSCOHADA non applicable au Maroc.
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/payroll/accounting-export?period=2026-11&company_id='.$other->id)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Aucun plan comptable paramétré pour le pays « MA ».');

        // Un admin ne peut pas exporter une autre société, même en passant company_id :
        // la société demandée est ignorée au profit de la sienne (ici marocaine).
        $this->expectException(\App\Engines\Exceptions\PayrollException::class);
        $this->expectExceptionMessage('Aucun plan comptable paramétré pour le pays « MA ».');
        app(PayrollAccountingExportService::class)->buildForActor($tenantAdmin, $this->company->id, '2026-11');
    }

    /** @param array<string, mixed> $attributes */
    private function employee(string $matricule, array $attributes): Employee
    {
        return Employee::query()->create($attributes + [
            'company_id' => $this->company->id,
            'country_id' => $this->company->country_id,
            'matricule' => $matricule,
            'first_name' => 'Agent',
            'last_name' => $matricule,
            'hired_at' => '2024-01-01',
            'currency' => 'CDF',
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: float}> $lines */
    private function payroll(Employee $employee, float $net, array $lines, string $status = Payroll::STATUS_VALIDATED): void
    {
        $payroll = Payroll::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'country_id' => $this->company->country_id,
            'period' => '2026-11',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'net' => $net,
            'currency' => 'CDF',
            'status' => $status,
        ]);
        foreach ($lines as $i => [$kind, $type, $code, $amount]) {
            $payroll->lines()->create([
                'kind' => $kind,
                'type' => $type,
                'code' => $code,
                'label' => $code,
                'amount' => $amount,
                'affects_gross' => $kind === PayrollLine::KIND_COMPONENT,
                'affects_net' => in_array($kind, [PayrollLine::KIND_COMPONENT, PayrollLine::KIND_MODIFIER, PayrollLine::KIND_TAX_EMPLOYEE], true),
                'sequence' => $i,
            ]);
        }
    }

    /** @param array<string, mixed> $export */
    private function debit(array $export, string $account, ?string $auxiliary = null): float
    {
        return $this->sum($export, $account, $auxiliary, 'debit');
    }

    /** @param array<string, mixed> $export */
    private function credit(array $export, string $account, ?string $auxiliary = null): float
    {
        return $this->sum($export, $account, $auxiliary, 'credit');
    }

    /** @param array<string, mixed> $export */
    private function sum(array $export, string $account, ?string $auxiliary, string $side): float
    {
        return (float) collect($export['entries'])
            ->filter(fn (array $e) => $e['account'] === $account && ($auxiliary === null || $e['auxiliary'] === $auxiliary))
            ->sum($side);
    }
}
