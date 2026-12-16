<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Site d'affectation dans l'import / export CSV des employés. */
final class EmployeeCsvSiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_export_and_import_carry_the_site(): void
    {
        $this->seed([CountrySeeder::class, RoleSeeder::class]);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Katanga Mining', 'currency' => 'CDF']);
        $other = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Autre', 'currency' => 'CDF']);
        $kin = Site::query()->create(['company_id' => $company->id, 'name' => 'Kinshasa', 'code' => 'KIN']);
        $lub = Site::query()->create(['company_id' => $company->id, 'name' => 'Lubumbashi', 'code' => 'LUB']);
        Site::query()->create(['company_id' => $other->id, 'name' => 'Goma', 'code' => 'GOM']);
        $admin = User::query()->create(['name' => 'RH', 'email' => 'rh@km.test', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $company->id]);
        Employee::query()->create([
            'company_id' => $company->id, 'country_id' => $rdc->id, 'matricule' => 'KM-1', 'first_name' => 'Ana', 'last_name' => 'Kanku',
            'email' => 'ana@km.test', 'site_id' => $kin->id,
        ]);
        $this->actingAs($admin, 'sanctum');

        $csv = $this->get('/api/v1/employees/export')->assertOk()->streamedContent();
        $lines = explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv)));
        $this->assertStringEndsWith(';site', trim($lines[0]));
        $this->assertStringEndsWith(';Kinshasa', trim($lines[1]));

        $import = implode("\n", [
            'matricule;first_name;last_name;email;site',
            'KM-2;Ben;Ilunga;ben@km.test;lub',          // code du site, casse indifférente
            'KM-3;Carl;Mukendi;carl@km.test;Goma',       // site d'une autre société : refusé
            'KM-4;Dora;Kabila;dora@km.test;',            // sans site
        ]);
        $result = $this->post('/api/v1/employees/import', ['file' => UploadedFile::fake()->createWithContent('e.csv', $import)], ['Accept' => 'application/json'])
            ->assertOk()
            ->json();
        $result = $result['data'] ?? $result;
        $this->assertSame(2, $result['imported']);
        $this->assertSame(1, $result['failed']);
        $this->assertStringContainsString('Site inconnu : « Goma »', $result['errors'][0]['message']);
        $this->assertSame($lub->id, Employee::query()->where('matricule', 'KM-2')->value('site_id'));
        $this->assertNull(Employee::query()->where('matricule', 'KM-4')->value('site_id'));
        $this->assertFalse(Employee::query()->where('matricule', 'KM-3')->exists());
    }
}
