<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyProfileCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_track_company_profile_completion(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $country = Country::query()->create([
            'code' => 'TST',
            'name' => 'Testland',
            'currency' => 'EUR',
        ]);
        $company = Company::query()->create([
            'country_id' => $country->id,
            'code' => 'PROFILE-TEST',
            'name' => 'Example Company',
            'settings' => [],
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonPath('data.0.profile_completion.percentage', 13)
            ->assertJsonPath('data.0.profile_completion.completed_fields', 1)
            ->assertJsonPath('data.0.profile_completion.total_fields', 8)
            ->assertJsonPath('data.0.profile_completion.missing_fields', [
                'phone',
                'website',
                'tax_id',
                'address.street',
                'address.city',
                'address.state',
                'address.postal_code',
            ]);

        $company->update([
            'phone' => '+243000000000',
            'tax_id' => 'TAX-123',
            'settings' => [
                'website' => 'https://example.test',
                'vat_number' => 'TAX-123',
                'address' => [
                    'street' => '1 Main Street',
                    'city' => 'Kinshasa',
                    'state' => 'Kinshasa',
                    'postal_code' => '00000',
                ],
            ],
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonPath('data.0.profile_completion.percentage', 100)
            ->assertJsonPath('data.0.profile_completion.completed_fields', 8)
            ->assertJsonPath('data.0.profile_completion.missing_fields', []);
    }
}
