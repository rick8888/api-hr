<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CompanyCnssSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_persist_cnss_settings_on_company(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $country = Country::query()->create([
            'code' => 'MA',
            'name' => 'Maroc',
            'currency' => 'MAD',
        ]);
        $company = Company::query()->create([
            'country_id' => $country->id,
            'code' => 'CNSS-CO',
            'name' => 'CNSS Co',
            'settings' => ['payroll' => ['statutory_mode' => 'manual']],
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/companies/{$company->id}", [
                'cnss_affiliation_number' => '1 234-567',
                'cnss_city_code' => '01',
            ])
            ->assertOk()
            ->assertJsonPath('data.cnss_affiliation_number', '1234567')
            ->assertJsonPath('data.cnss_city_code', '01');

        $company->refresh();
        $this->assertSame('1234567', $company->settings['cnss_affiliation_number']);
        $this->assertSame('01', $company->settings['cnss_city_code']);
        $this->assertSame('manual', $company->settings['payroll']['statutory_mode']);
    }

    public function test_tenant_can_update_cnss_settings_on_profile(): void
    {
        $this->seed(RoleSeeder::class);

        $country = Country::query()->create([
            'code' => 'MA',
            'name' => 'Maroc',
            'currency' => 'MAD',
        ]);
        $company = Company::query()->create([
            'country_id' => $country->id,
            'code' => 'TENANT-MA',
            'name' => 'Tenant MA',
            'settings' => ['subdomain' => 'tenant-ma'],
            'is_active' => true,
        ]);
        $tenant = User::factory()->create([
            'role' => 'tenant',
            'company_id' => $company->id,
        ]);

        $this->actingAs($tenant, 'sanctum')
            ->putJson('/api/v1/tenant/profile', [
                'name' => 'Tenant MA',
                'cnss_affiliation_number' => '7654321',
                'cnss_city_code' => '12',
            ])
            ->assertOk()
            ->assertJsonPath('cnss_affiliation_number', '7654321')
            ->assertJsonPath('cnss_city_code', '12')
            ->assertJsonPath('country_code', 'MA');

        $company->refresh();
        $this->assertSame('7654321', $company->settings['cnss_affiliation_number']);
        $this->assertSame('12', $company->settings['cnss_city_code']);
        $this->assertSame('tenant-ma', $company->settings['subdomain']);
    }

    public function test_invalid_cnss_affiliation_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $country = Country::query()->create([
            'code' => 'MA',
            'name' => 'Maroc',
            'currency' => 'MAD',
        ]);
        $company = Company::query()->create([
            'country_id' => $country->id,
            'code' => 'BAD-CNSS',
            'name' => 'Bad CNSS',
            'settings' => [],
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/companies/{$company->id}", [
                'cnss_affiliation_number' => '12 34!!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cnss_affiliation_number']);
    }
}
