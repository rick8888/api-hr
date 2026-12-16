<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveType;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class LegalLeaveTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CountrySeeder::class);
        $this->seed(RoleSeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Kinshasa Services', 'currency' => 'CDF']);
        $this->admin = User::query()->create([
            'name' => 'RH', 'email' => 'rh@kin.test', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $this->company->id,
        ]);
        $people = [
            // 12 mois, 11 ans d'ancienneté : 12 + 2 = 14 jours.
            ['KS-1', '2015-03-01', null, '1985-01-01'],
            // Embauché le 1er juillet : 6 mois × 1 = 6 jours.
            ['KS-2', '2026-07-01', null, '1990-01-01'],
            // Moins de 18 ans : 12 × 1,5 = 18 jours.
            ['KS-3', '2025-01-01', null, '2010-06-01'],
            // Sorti le 31 mars : 3 mois.
            ['KS-4', '2024-01-01', '2026-03-31', '1980-01-01'],
            // Sorti avant l'année : exclu.
            ['KS-5', '2020-01-01', '2025-06-30', '1980-01-01'],
        ];
        foreach ($people as [$matricule, $hired, $out, $birth]) {
            Employee::query()->create([
                'company_id' => $this->company->id, 'country_id' => $rdc->id, 'matricule' => $matricule,
                'first_name' => 'Agent', 'last_name' => $matricule, 'hired_at' => $hired, 'terminated_at' => $out, 'date_of_birth' => $birth,
            ]);
        }
    }

    public function test_preview_computes_drc_legal_entitlements_and_apply_never_lowers_a_balance(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $preview = $this->getJson('/api/v1/legal-leave/entitlements?year=2026')->assertOk()->json('data');

        $days = collect($preview['rows'])->pluck('days', 'matricule')->all();
        $this->assertEquals(['KS-1' => 14.0, 'KS-2' => 6.0, 'KS-3' => 18.0, 'KS-4' => 3.0], $days);
        $this->assertSame(['CONGE_ANNUEL', 'CONGE_MATERNITE', 'CONGE_CIRCONSTANCE', 'CONGE_MALADIE'], array_column($preview['missing_types'], 'code'));

        // Un droit conventionnel supérieur est conservé.
        $result = $this->postJson('/api/v1/legal-leave/entitlements', ['year' => 2026])->assertOk()->json('data');
        $this->assertSame(4, $result['raised']);
        $annual = LeaveType::query()->where('company_id', $this->company->id)->where('code', 'CONGE_ANNUEL')->firstOrFail();
        $this->assertTrue($annual->allow_encashment);
        $ks1 = Employee::query()->where('matricule', 'KS-1')->value('id');
        LeaveBalance::query()->where('employee_id', $ks1)->update(['entitled' => 20]);

        $again = $this->postJson('/api/v1/legal-leave/entitlements', ['year' => 2026])->assertOk()->json('data');
        $this->assertSame(0, $again['raised']);
        $this->assertSame([], $again['created_types']);
        $this->assertEqualsWithDelta(20.0, (float) LeaveBalance::query()->where('employee_id', $ks1)->value('entitled'), 0.001);
        $this->assertSame('above', collect($again['preview']['rows'])->firstWhere('matricule', 'KS-1')['status']);
        $this->assertSame(4, \App\Domain\Leave\Models\LeaveBalanceAdjustment::query()->where('type', 'legal_entitlement')->count());
    }

    public function test_monthly_mode_credits_each_full_month_once_and_catches_up(): void
    {
        $this->travelTo('2026-07-10');
        $this->actingAs($this->admin, 'sanctum');
        $data = $this->putJson('/api/v1/legal-leave/mode', ['mode' => 'monthly', 'year' => 2026])->assertOk()->json('data');

        // Janvier à juin : KS-1 6 × (1 + 2/12) = 7 ; KS-3 (moins de 18 ans) 6 × 1,5 = 9 ;
        // KS-4 sorti le 31 mars : 3 mois ; KS-2 embauché en juillet : rien.
        $this->assertSame(6 + 6 + 3, $data['credited']);
        $this->assertSame('monthly', $data['preview']['mode']);
        $accrued = collect($data['preview']['rows'])->pluck('accrued', 'matricule')->all();
        $this->assertEquals(['KS-1' => 7.0, 'KS-2' => 0.0, 'KS-3' => 9.0, 'KS-4' => 3.0], $accrued);
        $this->assertSame('monthly', $data['preview']['rows'][0]['status']);

        // Relancer le même jour ne crédite rien de plus.
        $this->artisan('hr:accrue-legal-leave', ['--date' => '2026-07-10'])->expectsOutputToContain('0 crédit(s)')->assertSuccessful();
        // Le mois suivant : juillet seulement (KS-1 8,17 cumulé, KS-2 1, KS-3 +1,5).
        $this->artisan('hr:accrue-legal-leave', ['--date' => '2026-08-02'])->expectsOutputToContain('3 crédit(s)')->assertSuccessful();
        $balance = fn (string $m) => (float) LeaveBalance::query()->where('employee_id', Employee::query()->where('matricule', $m)->value('id'))->value('entitled');
        $this->assertEqualsWithDelta(8.17, $balance('KS-1'), 0.001);
        $this->assertEqualsWithDelta(1.0, $balance('KS-2'), 0.001);
        $this->assertEqualsWithDelta(10.5, $balance('KS-3'), 0.001);
        $this->assertSame(1, \App\Domain\Leave\Models\LeaveBalanceAdjustment::query()->where('period', '2026-07')->where('employee_id', Employee::query()->where('matricule', 'KS-1')->value('id'))->count());
    }

    public function test_a_year_already_credited_in_one_go_is_not_credited_again_monthly(): void
    {
        $this->travelTo('2026-07-10');
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson('/api/v1/legal-leave/entitlements', ['year' => 2026])->assertOk();
        $data = $this->putJson('/api/v1/legal-leave/mode', ['mode' => 'monthly', 'year' => 2026])->assertOk()->json('data');

        // Le droit de l'année a déjà été crédité en une fois : aucun crédit mensuel en plus.
        $this->assertSame(0, $data['credited']);
        $this->assertEqualsWithDelta(14.0, (float) LeaveBalance::query()->where('employee_id', Employee::query()->where('matricule', 'KS-1')->value('id'))->value('entitled'), 0.001);
    }

    public function test_platform_version_changes_the_rate_and_managers_cannot_apply(): void
    {
        $platform = User::query()->create(['name' => 'Plateforme', 'email' => 'p@kin.test', 'password' => 'secret-password', 'role' => 'super_admin']);
        $rules = $this->actingAs($platform, 'sanctum')->getJson('/api/v1/country-rules/CD/leave')->assertOk()->json('data.file_default');
        $this->assertTrue(str_contains($rules['description'], '[À VALIDER'));

        $bad = $rules;
        $bad['other_types'][] = ['code' => 'CONGE_ANNUEL', 'name' => 'Doublon'];
        $this->postJson('/api/v1/country-rules/CD/leave', ['effective_from' => '2026-01-01', 'payload' => $bad])->assertUnprocessable();
        $rules['annual']['days_per_month'] = 1.5;
        $this->postJson('/api/v1/country-rules/CD/leave', ['effective_from' => '2026-01-01', 'payload' => $rules])->assertCreated();

        $rows = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/legal-leave/entitlements?year=2026')->json('data.rows'));
        $this->assertEqualsWithDelta(20.0, $rows->firstWhere('matricule', 'KS-1')['days'], 0.001);
        // Avant la version : règle livrée.
        $rows2025 = collect($this->getJson('/api/v1/legal-leave/entitlements?year=2025')->json('data.rows'));
        $this->assertEqualsWithDelta(14.0, $rows2025->firstWhere('matricule', 'KS-1')['days'], 0.001);

        $manager = User::query()->create(['name' => 'Chef', 'email' => 'chef@kin.test', 'password' => 'secret-password', 'role' => 'team_manager', 'company_id' => $this->company->id]);
        $this->actingAs($manager, 'sanctum')->postJson('/api/v1/legal-leave/entitlements', ['year' => 2026])->assertForbidden();
    }
}
