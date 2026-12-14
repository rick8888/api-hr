<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Employee\Models\Employee;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseOneApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $otherCompany;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->company = Company::query()->where('code', 'ACME')->firstOrFail();
        $this->otherCompany = Company::query()->create([
            'country_id' => $this->company->country_id,
            'code' => 'OTHER',
            'name' => 'Other Company',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $this->actor = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
    }

    public function test_employee_creation_persists_statutory_and_payment_fields(): void
    {
        $payload = [
            'matricule' => 'CD-NEW-001',
            'first_name' => 'Grace',
            'last_name' => 'Mbuyi',
            'email' => 'grace.mbuyi@example.test',
            'hired_at' => '2026-12-01',
            'create_user' => false,
            'nationality' => 'CD',
            'marital_status' => 'married',
            'is_expatriate' => false,
            'payment_method' => 'mobile_money',
            'bank_account' => null,
            'mobile_money_operator' => 'mpesa',
            'mobile_money_number' => '+243810000001',
        ];

        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/employees', [...$payload, 'mobile_money_number' => null, 'matricule' => 'CD-NEW-000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mobile_money_number']);

        $response = $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/employees', $payload)
            ->assertCreated()
            ->assertJsonPath('data.nationality', 'CD')
            ->assertJsonPath('data.marital_status', 'married')
            ->assertJsonPath('data.payment_method', 'mobile_money')
            ->assertJsonPath('data.mobile_money_operator', 'mpesa')
            ->assertJsonPath('data.mobile_money_number', '+243810000001');

        $employee = Employee::query()->findOrFail($response->json('data.id'));
        $this->assertFalse($employee->is_expatriate);
        $this->assertSame('mobile_money', $employee->payment_method);
    }

    public function test_dependents_crud_is_tenant_isolated(): void
    {
        $own = Employee::query()->where('company_id', $this->company->id)->firstOrFail();
        $foreign = Employee::query()->create([
            'company_id' => $this->otherCompany->id,
            'country_id' => $this->otherCompany->country_id,
            'matricule' => 'OTHER-1',
            'first_name' => 'Autre',
            'last_name' => 'Tenant',
        ]);

        $created = $this->actingAs($this->actor, 'sanctum')
            ->postJson("/api/v1/employees/{$own->id}/dependents", [
                'relationship' => 'child',
                'first_name' => 'Exaucé',
                'date_of_birth' => '2019-05-10',
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_tax_dependent', true)
            ->json('data.id');

        $this->actingAs($this->actor, 'sanctum')
            ->getJson("/api/v1/employees/{$own->id}/dependents")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->actor, 'sanctum')
            ->patchJson("/api/v1/employees/{$own->id}/dependents/{$created}", ['ends_at' => '2026-12-31'])
            ->assertOk()
            ->assertJsonPath('data.ends_at', '2026-12-31');

        // Un salarié d'un autre tenant est introuvable.
        $this->actingAs($this->actor, 'sanctum')
            ->getJson("/api/v1/employees/{$foreign->id}/dependents")
            ->assertNotFound();
        $this->actingAs($this->actor, 'sanctum')
            ->postJson("/api/v1/employees/{$foreign->id}/dependents", ['relationship' => 'child', 'first_name' => 'X'])
            ->assertNotFound();
    }

    public function test_tenant_sees_official_and_own_rates_and_creates_only_its_own(): void
    {
        ExchangeRate::query()->create(['base_currency' => 'USD', 'quote_currency' => 'CDF', 'rate' => 2800, 'rate_date' => '2026-11-30', 'source' => 'BCC']);
        ExchangeRate::query()->create(['company_id' => $this->otherCompany->id, 'base_currency' => 'USD', 'quote_currency' => 'CDF', 'rate' => 2900, 'rate_date' => '2026-11-30']);

        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/exchange-rates', [
                'company_id' => $this->otherCompany->id, // ignoré : un tenant ne crée que ses propres taux
                'base_currency' => 'usd',
                'quote_currency' => 'cdf',
                'rate' => 2850,
                'rate_date' => '2026-11-30',
            ])
            ->assertCreated()
            ->assertJsonPath('data.company_id', $this->company->id)
            ->assertJsonPath('data.base_currency', 'USD');

        $rates = $this->actingAs($this->actor, 'sanctum')
            ->getJson('/api/v1/exchange-rates')
            ->assertOk()
            ->json('data');

        $this->assertEqualsCanonicalizing([2800.0, 2850.0], array_column($rates, 'rate'));
    }
}
