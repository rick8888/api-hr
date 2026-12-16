<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\FinalSettlementPdfService;
use App\Application\Services\FinalSettlementService;
use App\Application\Services\PayslipPdfService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\FinalSettlement;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Engines\Exceptions\PayrollException;
use App\Engines\PayrollEngine;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DrcTaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class FinalSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(DrcTaxSeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();

        $company = Company::query()->create([
            'country_id' => $rdc->id,
            'name' => 'Matadi Logistique',
            'currency' => 'CDF',
            'settings' => ['payroll' => ['lop_deduction_enabled' => false]],
        ]);

        $this->employee = Employee::query()->create([
            'company_id' => $company->id,
            'country_id' => $rdc->id,
            'matricule' => 'ML-001',
            'first_name' => 'Christelle',
            'last_name' => 'Kanku',
            'hired_at' => '2021-03-01',
            'terminated_at' => '2026-11-20',
            'currency' => 'CDF',
        ]);

        EmployeeSalaryStructure::query()->create([
            'employee_id' => $this->employee->id,
            'name' => 'Contrat',
            'base_salary' => 2_600_000,
            'currency' => 'CDF',
            'effective_from' => '2021-03-01',
            'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
        ]);

        $leaveType = LeaveType::query()->create([
            'company_id' => $company->id,
            'name' => 'Congé annuel',
            'code' => 'CONGE_ANNUEL',
            'allow_encashment' => true,
            'is_active' => true,
        ]);
        LeaveBalance::query()->create([
            'company_id' => $company->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $leaveType->id,
            'year' => 2026,
            'entitled' => 18,
            'carried_forward' => 0,
            'additional' => 0,
        ]);

        $this->actor = User::query()->create([
            'name' => 'RH',
            'email' => 'rh@matadi.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);
    }

    public function test_drc_dismissal_computes_notice_and_unused_leave(): void
    {
        $preview = $this->service()->compute($this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
            'notice_worked' => false,
        ]);

        // Pas d'historique de paie : salaire contractuel 2 600 000 / 26 jours = 100 000 par jour.
        $this->assertSame('contract_base', $preview['details']['salary_reference_source']);
        $this->assertEqualsWithDelta(100_000.0, $preview['daily_rate'], 0.001);
        // 5 ans révolus ⇒ 14 + 7 × 5 = 49 jours ouvrables de préavis.
        $this->assertEqualsWithDelta(49.0, $preview['notice_days'], 0.001);
        $this->assertEqualsWithDelta(4_900_000.0, $preview['notice_indemnity'], 0.01);
        // 18 jours de congés encaissables non pris.
        $this->assertEqualsWithDelta(18.0, $preview['leave_days'], 0.001);
        $this->assertEqualsWithDelta(1_800_000.0, $preview['leave_indemnity'], 0.01);
        $this->assertEqualsWithDelta(0.0, $preview['severance_indemnity'], 0.01);
        $this->assertEqualsWithDelta(6_700_000.0, $preview['total_gross'], 0.01);
        $this->assertSame('2026-11', $preview['payroll_period']);
    }

    public function test_platform_dated_termination_rules_apply_from_their_date(): void
    {
        $url = '/api/v1/country-rules/CD/termination';
        $this->actingAs($this->actor, 'sanctum');
        $rules = $this->getJson($url)->assertOk()->assertJsonPath('data.file_is_current', true)->json('data.file_default');

        $this->postJson($url, ['effective_from' => '2026-11-01', 'payload' => ['notice_days_formula' => '14 +'] + $rules])->assertUnprocessable();
        $this->postJson($url, ['effective_from' => '2026-11-01', 'payload' => ['notice_applies_to' => ['firing']] + $rules])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Motif de rupture inconnu : firing.');
        $this->postJson($url, [
            'effective_from' => '2026-11-01',
            'payload' => ['notice_days_formula' => '10 + 5 * FLOOR(SENIORITY_YEARS)'] + $rules,
            'legal_reference' => 'Avis du cabinet',
        ])->assertCreated()->assertJsonPath('data.file_is_current', false);

        $input = ['reason' => FinalSettlement::REASON_DISMISSAL, 'notice_worked' => false];
        // Sortie en novembre : nouvelle règle (10 + 5 × 5 = 35 jours) ; en octobre : règle du fichier (49 jours).
        $this->assertEqualsWithDelta(35.0, $this->service()->compute($this->employee, $input + ['termination_date' => '2026-11-20'])['notice_days'], 0.001);
        $this->assertEqualsWithDelta(49.0, $this->service()->compute($this->employee, $input + ['termination_date' => '2026-10-20'])['notice_days'], 0.001);

        // Version future : supprimable ; version en vigueur : non.
        $future = $this->postJson($url, ['effective_from' => '2099-01-01', 'payload' => $rules])->assertCreated()->json('data.versions.0');
        $this->assertTrue($future['is_future']);
        $this->deleteJson("{$url}/{$future['id']}")->assertOk()->assertJsonCount(1, 'data.versions');
        $current = $this->getJson($url)->json('data.versions.0.id');
        $this->deleteJson("{$url}/{$current}")->assertUnprocessable();

        $admin = User::query()->create(['name' => 'RH', 'email' => 'rh2@matadi.test', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $this->employee->company_id]);
        $this->actingAs($admin, 'sanctum')->getJson($url)->assertForbidden();
    }

    public function test_resignation_or_worked_notice_gives_no_notice_indemnity(): void
    {
        foreach ([
            ['reason' => FinalSettlement::REASON_RESIGNATION, 'notice_worked' => false],
            ['reason' => FinalSettlement::REASON_DISMISSAL, 'notice_worked' => true],
        ] as $input) {
            $preview = $this->service()->compute($this->employee, $input + ['termination_date' => '2026-11-20']);
            $this->assertEqualsWithDelta(0.0, $preview['notice_indemnity'], 0.01);
            $this->assertEqualsWithDelta(1_800_000.0, $preview['leave_indemnity'], 0.01);
        }
    }

    public function test_validation_injects_indemnities_into_exit_month_payroll_and_cancel_removes_them(): void
    {
        $settlement = $this->service()->createDraftForActor($this->actor, $this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
            'severance_amount' => 500_000, // convention collective
        ]);
        $this->assertSame(FinalSettlement::STATUS_DRAFT, $settlement->status);

        $settlement = $this->service()->validateForActor($this->actor, $settlement);
        $this->assertSame(FinalSettlement::STATUS_VALIDATED, $settlement->status);
        $this->assertSame(3, PayrollModifier::query()->where('employee_id', $this->employee->id)->count());

        $result = app(PayrollEngine::class)->run($this->employee->fresh(), '2026-11', true);
        $codes = array_map(fn ($line) => $line->code, $result->lines);
        $this->assertContains('STC_PREAVIS', $codes);
        $this->assertContains('STC_CONGES', $codes);
        $this->assertContains('STC_LICENCIEMENT', $codes);
        // Les indemnités entrent dans le brut et donc dans l'assiette CNSS / IPR.
        $this->assertGreaterThan(7_200_000.0, $result->gross);

        $cancelled = $this->service()->cancelForActor($this->actor, $settlement);
        $this->assertSame(FinalSettlement::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(0, PayrollModifier::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_cannot_validate_when_exit_payroll_is_locked(): void
    {
        $settlement = $this->service()->createDraftForActor($this->actor, $this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
        ]);

        Payroll::query()->create([
            'company_id' => $this->employee->company_id,
            'employee_id' => $this->employee->id,
            'country_id' => $this->employee->country_id,
            'period' => '2026-11',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => Payroll::STATUS_VALIDATED,
        ]);

        $this->expectException(PayrollException::class);
        $this->service()->validateForActor($this->actor, $settlement);
    }

    public function test_settlement_pdf_details_indemnities_and_exit_payslip_in_both_currencies(): void
    {
        $settlement = $this->service()->createDraftForActor($this->actor, $this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
        ]);

        Payroll::query()->create([
            'company_id' => $this->employee->company_id,
            'country_id' => $this->employee->country_id,
            'employee_id' => $this->employee->id,
            'period' => '2026-11',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'gross' => 7_500_000,
            'taxable' => 7_000_000,
            'net' => 5_600_000,
            'total_deductions' => 1_900_000,
            'currency' => 'CDF',
            'status' => Payroll::STATUS_DRAFT,
            'payment_currency' => 'USD',
            'exchange_rate' => 2800,
            'net_payment' => 2000,
        ]);

        $data = app(FinalSettlementPdfService::class)->build($settlement->fresh());
        $this->assertSame('BROUILLON', $data['watermark']);
        $this->assertSame('Licenciement', $data['reason']);
        $this->assertSame([
            'Indemnité compensatrice de préavis',
            'Indemnité compensatrice de congés payés',
        ], array_column($data['rows'], 'label'));
        $this->assertSame('5 600 000,00 CDF', $data['exit_payroll']['net']);
        $this->assertSame('2 000,00 USD', $data['exit_payroll']['net_payment']);

        $response = $this->actingAs($this->actor, 'sanctum')
            ->get("/api/v1/final-settlements/{$settlement->id}/pdf")
            ->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('solde-de-tout-compte-ML-001-20261120.pdf', (string) $response->headers->get('content-disposition'));
    }

    public function test_bi_currency_payslip_shows_net_paid_in_contract_currency(): void
    {
        $payroll = Payroll::query()->create([
            'company_id' => $this->employee->company_id,
            'country_id' => $this->employee->country_id,
            'employee_id' => $this->employee->id,
            'period' => '2026-10',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'base_salary' => 2_600_000,
            'gross' => 2_800_000,
            'taxable' => 2_600_000,
            'net' => 2_240_000,
            'currency' => 'CDF',
            'status' => Payroll::STATUS_DRAFT,
            'payment_currency' => 'USD',
            'exchange_rate' => 2800,
            'net_payment' => 800,
        ]);

        $bulletin = app(PayslipPdfService::class)->build($payroll);
        $this->assertSame('800,00 USD', $bulletin['payment']['amount']);
        $this->assertSame('1 USD = 2 800 CDF', $bulletin['payment']['rate']);
        $this->assertSame('NIF', $bulletin['company']['id_label']);
        $this->assertSame('RCCM', $bulletin['company']['naf_label']);

        $payroll->update(['payment_currency' => 'CDF', 'exchange_rate' => 1, 'net_payment' => 2_240_000]);
        $this->assertNull(app(PayslipPdfService::class)->build($payroll->fresh())['payment']);
    }

    public function test_pdf_documents_follow_the_interface_language(): void
    {
        $settlement = $this->service()->createDraftForActor($this->actor, $this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
        ]);
        $payroll = Payroll::query()->create([
            'company_id' => $this->employee->company_id,
            'country_id' => $this->employee->country_id,
            'employee_id' => $this->employee->id,
            'period' => '2026-10',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'base_salary' => 2_600_000,
            'gross' => 2_800_000,
            'taxable' => 2_600_000,
            'net' => 2_240_000,
            'currency' => 'CDF',
            'status' => Payroll::STATUS_DRAFT,
        ]);

        // Sans en-tête : français.
        $this->assertSame('fr', \App\Http\Middleware\SetRequestLocale::resolve(null));
        $this->assertSame('fr', \App\Http\Middleware\SetRequestLocale::resolve('de-DE,de;q=0.9'));
        $this->assertSame('en', \App\Http\Middleware\SetRequestLocale::resolve('en-US,en;q=0.9,fr;q=0.8'));

        $html = view('payslips.bulletin', ['b' => app(PayslipPdfService::class)->build($payroll)])->render();
        $this->assertStringContainsString('Fiche de paie', $html);
        $this->assertStringContainsString('SALAIRE BRUT', $html);

        app()->setLocale('en');
        $bulletin = app(PayslipPdfService::class)->build($payroll->fresh());
        $html = view('payslips.bulletin', ['b' => $bulletin])->render();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('Payslip', $html);
        $this->assertStringContainsString('GROSS SALARY', $html);
        $this->assertStringContainsString('Net pay', $html);
        $this->assertStringNotContainsString('Fiche de paie', $html);
        $this->assertSame('October 2026', $bulletin['period_month']);

        $data = app(FinalSettlementPdfService::class)->build($settlement->fresh());
        $this->assertSame('DRAFT', $data['watermark']);
        $this->assertSame('Dismissal', $data['reason']);
        $this->assertSame('Payment in lieu of notice', $data['rows'][0]['label']);
        $html = view('final-settlements.receipt', ['s' => $data])->render();
        $this->assertStringContainsString('FINAL SETTLEMENT STATEMENT', $html);
        $this->assertStringContainsString('I, the undersigned <strong>', $html);
        app()->setLocale('fr');

        // Par l'API : l'en-tête X-Locale choisit la langue du PDF ; Accept-Language du navigateur est ignoré.
        $this->actingAs($this->actor, 'sanctum')
            ->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->get("/api/v1/final-settlements/{$settlement->id}/pdf")
            ->assertOk();
        $this->assertSame('fr', app()->getLocale());
        $this->actingAs($this->actor, 'sanctum')
            ->withHeader('X-Locale', 'en')
            ->get("/api/v1/final-settlements/{$settlement->id}/pdf")
            ->assertOk();
        $this->assertSame('en', app()->getLocale());
    }

    public function test_reference_salary_ignores_incomplete_months_and_the_exit_month(): void
    {
        // Mois complets : brut 3 120 000 (> contrat 2 600 000) → historique retenu.
        $this->historyPayroll('2026-08', 3_120_000, 26, 26);
        $this->historyPayroll('2026-09', 3_120_000, 26, 26);
        // Mois incomplet (pointage manquant) : écarté.
        $this->historyPayroll('2026-10', 120_000, 0, 26);
        // Mois de sortie (porte déjà des indemnités) : écarté.
        $this->historyPayroll('2026-11', 9_999_999, 26, 26);
        // Paie annulée : écartée.
        $this->historyPayroll('2026-07', 50_000, 26, 26, Payroll::STATUS_CANCELLED);

        $preview = $this->service()->compute($this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
        ]);

        $this->assertSame('payroll_history', $preview['details']['salary_reference_source']);
        $this->assertEqualsWithDelta(3_120_000.0, $preview['average_monthly_salary'], 0.01);
        $this->assertSame(['2026-09', '2026-08'], $preview['details']['salary_reference']['history_months']);
        $this->assertSame('2026-10', $preview['details']['salary_reference']['excluded_months'][0]['period']);
        $this->assertStringContainsString('2026-10', implode(' ', $preview['details']['warnings']));
    }

    public function test_contract_salary_wins_when_history_is_lower(): void
    {
        // Historique d'avant augmentation : 2 000 000 < contrat actuel 2 600 000.
        $this->historyPayroll('2026-09', 2_000_000, 26, 26);

        $preview = $this->service()->compute($this->employee, [
            'termination_date' => '2026-11-20',
            'reason' => FinalSettlement::REASON_DISMISSAL,
        ]);

        $this->assertSame('contract_base', $preview['details']['salary_reference_source']);
        $this->assertEqualsWithDelta(2_600_000.0, $preview['average_monthly_salary'], 0.01);
        $this->assertEqualsWithDelta(2_000_000.0, $preview['details']['salary_reference']['history_average'], 0.01);
    }

    private function historyPayroll(string $period, float $gross, float $payableDays, float $workingDays, string $status = Payroll::STATUS_VALIDATED): Payroll
    {
        $start = \Carbon\Carbon::createFromFormat('Y-m-d', $period.'-01');

        return Payroll::query()->create([
            'company_id' => $this->employee->company_id,
            'employee_id' => $this->employee->id,
            'country_id' => $this->employee->country_id,
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $start->copy()->endOfMonth()->toDateString(),
            'gross' => $gross,
            'net' => $gross * 0.8,
            'currency' => 'CDF',
            'status' => $status,
            'snapshot' => ['variables' => ['PAYABLE_DAYS' => $payableDays, 'WORKING_DAYS' => $workingDays]],
        ]);
    }

    private function service(): FinalSettlementService
    {
        return app(FinalSettlementService::class);
    }
}
