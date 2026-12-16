<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Platform\Models\Role;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 3.1 : tableau de bord RH (effectif, turnover, masse salariale, coût par site).
 */
final class HrAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $kinshasa;

    private Site $lubumbashi;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, RoleSeeder::class]);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Katanga Mining', 'currency' => 'CDF']);
        $this->kinshasa = Site::query()->create(['company_id' => $this->company->id, 'name' => 'Kinshasa', 'code' => 'KIN']);
        $this->lubumbashi = Site::query()->create(['company_id' => $this->company->id, 'name' => 'Lubumbashi', 'code' => 'LUB']);
        $this->actor = User::query()->create([
            'name' => 'DRH',
            'email' => 'drh@katanga.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);

        $ana = $this->employee('KM-001', '2025-01-15', null, 'Ventes', $this->kinshasa);
        $ben = $this->employee('KM-002', '2026-02-10', null, 'Production', $this->lubumbashi);
        $carl = $this->employee('KM-003', '2024-06-01', '2026-02-20', 'Ventes', null);
        // Ni la fiche du dirigeant ni une fiche supprimée ne comptent.
        $this->employee('KM-000', '2020-01-01', null, 'Direction', null, ['metadata' => ['role' => 'tenant']]);
        $this->employee('KM-009', '2020-01-01', null, 'Ventes', null)->delete();

        $this->payroll($ana, '2026-01', 2_800_000, 364_000, $this->kinshasa, 'Ventes');
        $this->payroll($carl, '2026-01', 1_400_000, 182_000, null, 'Ventes');
        $this->payroll($ana, '2026-02', 2_800_000, 364_000, $this->kinshasa, 'Ventes');
        $this->payroll($ben, '2026-02', 1_400_000, 182_000, $this->lubumbashi, 'Production', Payroll::STATUS_PAID);
        $this->payroll($ben, '2026-03', 9_999_999, 0, $this->lubumbashi, 'Production', Payroll::STATUS_COMPUTED);

        ExchangeRate::query()->create(['base_currency' => 'USD', 'quote_currency' => 'CDF', 'rate' => 2800, 'rate_date' => '2026-01-01', 'source' => 'BCC']);
    }

    public function test_workforce_turnover_and_cost_by_site(): void
    {
        $data = $this->actingAs($this->actor, 'sanctum')
            ->getJson($this->url('2026-01', '2026-02'))
            ->assertOk()
            ->json('data');

        $workforce = $data['workforce'];
        $this->assertSame([['period' => '2026-01', 'headcount' => 2, 'hires' => 0, 'exits' => 0], ['period' => '2026-02', 'headcount' => 2, 'hires' => 1, 'exits' => 1]], $workforce['months']);
        $this->assertSame([2, 2, 1, 1], [$workforce['headcount_start'], $workforce['headcount_end'], $workforce['hires'], $workforce['exits']]);
        $this->assertEquals(50.0, $workforce['turnover_rate']);
        $this->assertEquals(300.0, $workforce['annualised_turnover_rate']);
        $this->assertEqualsCanonicalizing(['Kinshasa', 'Lubumbashi'], array_column($workforce['by_site'], 'label'));

        $payroll = $data['payroll'];
        $this->assertSame('CDF', $data['currency']);
        $this->assertSame(4, $payroll['totals']['payrolls']);
        $this->assertEqualsWithDelta(8_400_000.0, $payroll['totals']['gross'], 0.01);
        $this->assertEqualsWithDelta(8_400_000.0 + 1_092_000.0, $payroll['totals']['employer_cost'], 0.01);
        $this->assertSame(3, $payroll['employees_paid']);

        $sites = collect($payroll['by_site'])->keyBy(fn (array $r) => $r['label'] ?? '-');
        $this->assertEqualsWithDelta(2 * 3_164_000.0, $sites['Kinshasa']['employer_cost'], 0.01);
        $this->assertEqualsWithDelta(3_164_000.0, $sites['Kinshasa']['average_monthly_cost'], 0.01);
        $this->assertEqualsWithDelta(66.7, $sites['Kinshasa']['share'], 0.01);
        $this->assertSame(1, $sites['-']['employees']);
        $this->assertSame('Ventes', $payroll['by_department'][0]['label']);
    }

    public function test_amounts_in_usd_and_missing_rate_warning(): void
    {
        $usd = $this->actingAs($this->actor, 'sanctum')
            ->getJson($this->url('2026-01', '2026-02').'&currency=USD')
            ->assertOk()
            ->json('data');
        $this->assertEqualsWithDelta(3_000.0, $usd['payroll']['totals']['gross'], 0.01);
        $this->assertEqualsWithDelta(1_500.0, $usd['payroll']['months'][0]['gross'], 0.01);
        $this->assertSame([], $usd['warnings']);

        $eur = $this->getJson($this->url('2026-01', '2026-02').'&currency=EUR')->assertOk()->json('data');
        $this->assertSame(0, $eur['payroll']['totals']['payrolls']);
        $this->assertCount(2, $eur['warnings']);
    }

    public function test_payroll_figures_need_a_payroll_permission_and_tenants_are_isolated(): void
    {
        Role::query()->where('slug', 'admin')->firstOrFail()->update(['permissions' => ['reports.view']]);
        $hr = User::query()->create([
            'name' => 'RH',
            'email' => 'rh@katanga.test',
            'password' => 'secret-password',
            'role' => 'admin',
            'company_id' => $this->company->id,
        ]);
        $this->actingAs($hr, 'sanctum')
            ->getJson('/api/v1/hr-analytics?from=2026-01&to=2026-02')
            ->assertOk()
            ->assertJsonPath('data.payroll', null)
            ->assertJsonPath('data.workforce.headcount_end', 2);

        $other = Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre SARL', 'currency' => 'CDF']);
        $outsider = User::query()->create([
            'name' => 'Autre RH',
            'email' => 'rh@autre.test',
            'password' => 'secret-password',
            'role' => 'admin',
            'company_id' => $other->id,
        ]);
        $this->actingAs($outsider, 'sanctum')
            ->getJson($this->url('2026-01', '2026-02'))
            ->assertOk()
            ->assertJsonPath('data.workforce.headcount_end', 0);

        $this->getJson($this->url('2026-03', '2026-01'))->assertUnprocessable();
        $this->getJson($this->url('2024-01', '2026-02'))->assertUnprocessable();
        $this->getJson('/api/v1/hr-analytics?from=2026-13&to=2026-02')->assertUnprocessable();
    }

    public function test_employee_site_is_saved_and_checked_against_the_company(): void
    {
        $employee = Employee::query()->withoutGlobalScopes()->where('matricule', 'KM-001')->firstOrFail();
        $foreignSite = Site::query()->create([
            'company_id' => Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre', 'currency' => 'CDF'])->id,
            'name' => 'Goma',
            'code' => 'GOM',
        ]);
        $admin = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin@katanga.test',
            'password' => 'secret-password',
            'role' => 'admin',
            'company_id' => $this->company->id,
        ]);
        $this->actingAs($admin, 'sanctum');

        $this->putJson("/api/v1/employees/{$employee->id}", ['site_id' => $foreignSite->id])->assertUnprocessable();
        $this->putJson("/api/v1/employees/{$employee->id}", ['site_id' => $this->lubumbashi->id])
            ->assertOk()
            ->assertJsonPath('data.site_id', $this->lubumbashi->id);
        $this->getJson("/api/v1/employees/{$employee->id}")->assertJsonPath('data.site_name', 'Lubumbashi');
        $this->putJson("/api/v1/employees/{$employee->id}", ['site_id' => null])->assertOk();
        $this->assertNull($employee->fresh()->site_id);
    }

    private function url(string $from, string $to): string
    {
        return "/api/v1/hr-analytics?company_id={$this->company->id}&from={$from}&to={$to}";
    }

    /** @param array<string, mixed> $extra */
    private function employee(string $matricule, string $hired, ?string $left, string $department, ?Site $site, array $extra = []): Employee
    {
        return Employee::query()->create($extra + [
            'company_id' => $this->company->id,
            'country_id' => $this->company->country_id,
            'matricule' => $matricule,
            'first_name' => 'Prénom',
            'last_name' => $matricule,
            'hired_at' => $hired,
            'terminated_at' => $left,
            'department' => $department,
            'site_id' => $site?->id,
            'currency' => 'CDF',
        ]);
    }

    private function payroll(Employee $employee, string $period, float $gross, float $employerCharges, ?Site $site, string $department, string $status = Payroll::STATUS_VALIDATED): void
    {
        Payroll::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'country_id' => $this->company->country_id,
            'site_id' => $site?->id,
            'department' => $department,
            'period' => $period,
            'period_start' => $period.'-01',
            'period_end' => $period.'-28',
            'gross' => $gross,
            'taxable' => $gross,
            'net' => $gross * 0.8,
            'total_employer_charges' => $employerCharges,
            'currency' => 'CDF',
            'status' => $status,
        ]);
    }
}
