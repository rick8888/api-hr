<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\PayrollService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Integration\Models\WebhookDelivery;
use App\Domain\Payroll\Models\Payroll;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 3.3 : API ouverte (clés d'API par société) et webhooks signés. */
final class OpenApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CountrySeeder::class, RoleSeeder::class]);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Kolwezi Mining', 'currency' => 'USD']);
        $this->other = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Autre', 'currency' => 'CDF']);
        $this->admin = User::query()->create(['name' => 'RH', 'email' => 'rh@kol.test', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $this->company->id]);
        foreach ([[$this->company, 'KO-1'], [$this->company, 'KO-2'], [$this->other, 'XX-1']] as [$company, $matricule]) {
            Employee::query()->create(['company_id' => $company->id, 'country_id' => $rdc->id, 'matricule' => $matricule, 'first_name' => 'Agent', 'last_name' => $matricule, 'email' => strtolower($matricule).'@test.cd']);
        }
    }

    public function test_api_key_reads_only_its_company_within_its_scopes(): void
    {
        $created = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/integrations/api-keys', ['name' => 'ERP Odoo', 'scopes' => ['employees.read']])
            ->assertCreated()
            ->json('data');
        $token = $created['token'];
        $this->assertStringStartsWith('sirh_', $token);
        // Seule l'empreinte est conservée.
        $this->assertDatabaseMissing('api_keys', ['token_hash' => $token]);
        $this->app['auth']->forgetGuards();

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $list = $this->getJson('/api/public/v1/employees', $headers)->assertOk()->json();
        $this->assertSame(['KO-1', 'KO-2'], array_column($list['data'], 'matricule'));
        $this->assertSame(2, $list['meta']['total']);
        $this->getJson('/api/public/v1/employees/KO-2', $headers)->assertOk()->assertJsonPath('data.last_name', 'KO-2');
        $this->getJson('/api/public/v1/employees/XX-1', $headers)->assertNotFound();
        $this->getJson('/api/public/v1/payrolls?period=2026-11', $headers)->assertForbidden();
        $this->getJson('/api/public/v1/employees', ['Authorization' => 'Bearer sirh_faux', 'Accept' => 'application/json'])->assertUnauthorized();

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/integrations/api-keys/{$created['key']['id']}/revoke")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/v1/employees', $headers)->assertUnauthorized();

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/integrations/api-keys', ['name' => 'X', 'scopes' => ['payroll.write']])->assertUnprocessable();
    }

    public function test_webhooks_are_signed_and_sent_for_subscribed_events(): void
    {
        $down = false;
        Http::fake(function () use (&$down) {
            return $down ? Http::response('down', 503) : Http::response(['ok' => true], 200);
        });
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson('/api/v1/integrations/webhooks', ['url' => 'ftp://hooks.example.test/x', 'events' => ['employee.created']])->assertUnprocessable();
        $this->postJson('/api/v1/integrations/webhooks', ['url' => 'https://hooks.example.test/sirh', 'events' => ['salary.hacked']])->assertUnprocessable();
        $created = $this->postJson('/api/v1/integrations/webhooks', ['url' => 'https://hooks.example.test/sirh', 'events' => ['employee.created', 'payroll.validated']])
            ->assertCreated()->json('data');
        $secret = $created['secret'];

        $this->postJson('/api/v1/employees', [
            'matricule' => 'KO-3', 'first_name' => 'Nadia', 'last_name' => 'Kalala', 'email' => 'nadia@kol.test', 'create_user' => false,
        ])->assertCreated();

        Http::assertSent(function (HttpRequest $request) use ($secret) {
            $expected = 'sha256='.hash_hmac('sha256', $request->header('X-Sirh-Timestamp')[0].'.'.$request->body(), $secret);

            return $request->url() === 'https://hooks.example.test/sirh'
                && $request->header('X-Sirh-Event')[0] === 'employee.created'
                && hash_equals($expected, $request->header('X-Sirh-Signature')[0])
                && $request['data']['matricule'] === 'KO-3';
        });

        // Bulletin validé : événement abonné ; employé modifié : non abonné.
        $employee = Employee::query()->where('matricule', 'KO-1')->firstOrFail();
        $payroll = Payroll::query()->create([
            'company_id' => $this->company->id, 'employee_id' => $employee->id, 'country_id' => $this->company->country_id,
            'period' => '2026-11', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'gross' => 1000, 'taxable' => 900, 'net' => 800, 'currency' => 'USD', 'status' => Payroll::STATUS_COMPUTED,
        ]);
        app(PayrollService::class)->updateStatus($payroll, Payroll::STATUS_VALIDATED, $this->admin->id);
        $this->assertSame(2, WebhookDelivery::query()->where('status', WebhookDelivery::STATUS_DELIVERED)->count());
        $this->assertSame(['employee.created', 'payroll.validated'], WebhookDelivery::query()->orderBy('id')->pluck('event')->all());

        // Test manuel (« ping ») et journal des envois.
        $this->postJson("/api/v1/integrations/webhooks/{$created['webhook']['id']}/ping")->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->getJson("/api/v1/integrations/webhooks/{$created['webhook']['id']}/deliveries")->assertOk()->assertJsonCount(3, 'data');

        // Adresse en panne : l'envoi échoue sans bloquer l'opération métier.
        $down = true;
        $this->postJson('/api/v1/employees', ['matricule' => 'KO-4', 'first_name' => 'Eli', 'last_name' => 'Mwamba', 'email' => 'eli@kol.test', 'create_user' => false])->assertCreated();
        $this->assertSame(503, WebhookDelivery::query()->latest('id')->value('response_code'));

        // Une autre société ne voit pas ces webhooks.
        $outsider = User::query()->create(['name' => 'RH2', 'email' => 'rh@autre.test', 'password' => 'secret-password', 'role' => 'admin', 'company_id' => $this->other->id]);
        $this->actingAs($outsider, 'sanctum')->getJson('/api/v1/integrations')->assertOk()->assertJsonCount(0, 'data.webhooks');
        $this->actingAs($outsider, 'sanctum')->deleteJson("/api/v1/integrations/webhooks/{$created['webhook']['id']}")->assertNotFound();
    }
}
