<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\PaymentBatchService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payment\Models\PaymentBatch;
use App\Domain\Payroll\Models\Payroll;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PaymentBatchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, \Database\Seeders\RoleSeeder::class]);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();
        $this->company = Company::query()->create(['country_id' => $rdc->id, 'name' => 'Goma Services', 'currency' => 'CDF']);
        $this->actor = User::query()->create([
            'name' => 'Paie',
            'email' => 'paie@goma.test',
            'password' => 'secret-password',
            'role' => 'admin',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_mobile_money_batches_group_by_operator_and_currency_and_skip_incomplete_profiles(): void
    {
        $this->payroll($this->employee('E1', ['payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '+243 81 000 0001']), 'USD', 450.5);
        $this->payroll($this->employee('E2', ['payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '+243810000002']), 'USD', 300);
        $this->payroll($this->employee('E3', ['payment_method' => 'mobile_money', 'mobile_money_operator' => 'airtel_money', 'mobile_money_number' => '+243990000003']), 'USD', 200);
        $this->payroll($this->employee('E4', ['payment_method' => 'mobile_money']), 'USD', 100); // numéro manquant
        $this->payroll($this->employee('E5', ['payment_method' => 'bank', 'bank_account' => 'CD08 0001']), 'USD', 999); // autre mode
        $this->payroll($this->employee('E6', ['payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '+243810000006']), 'USD', 50, Payroll::STATUS_COMPUTED); // non validée

        $result = $this->service()->prepareForActor($this->actor, null, '2026-11', PaymentBatch::METHOD_MOBILE_MONEY);

        $batches = collect($result['batches'])->keyBy('operator');
        $this->assertCount(2, $batches);
        $this->assertSame(2, $batches['mpesa']->items_count);
        $this->assertEqualsWithDelta(750.5, (float) $batches['mpesa']->total_amount, 0.001);
        $this->assertSame('USD', $batches['mpesa']->currency);
        $this->assertSame(1, $batches['airtel_money']->items_count);
        $this->assertSame(['E4'], array_column($result['skipped'], 'matricule'));

        // Une paie déjà en lot n'est pas reprise.
        $again = $this->service()->prepareForActor($this->actor, null, '2026-11', PaymentBatch::METHOD_MOBILE_MONEY);
        $this->assertSame([], $again['batches']);

        $file = $this->service()->exportForActor($this->actor, $batches['mpesa'], 'generic_mobile');
        $this->assertStringContainsString('+243810000001;mpesa;450.50;USD', $file['content']);
        $this->assertSame(PaymentBatch::STATUS_EXPORTED, $batches['mpesa']->fresh()->status);

        $paid = $this->service()->markPaidForActor($this->actor, $batches['mpesa']->fresh());
        $this->assertSame(PaymentBatch::STATUS_PAID, $paid->status);
        $this->assertSame(2, Payroll::query()->where('status', Payroll::STATUS_PAID)->count());
    }

    public function test_operator_formats_normalise_drc_numbers_and_flag_suspicious_ones(): void
    {
        $this->payroll($this->employee('M1', ['first_name' => 'Ana', 'payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '081 000 0001']), 'USD', 120);
        // Préfixe Airtel déclaré M-Pesa : lot préparé, mais signalé.
        $this->payroll($this->employee('M2', ['first_name' => 'Ben', 'payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '+243 99 000 0002']), 'USD', 80);
        $this->payroll($this->employee('M3', ['payment_method' => 'mobile_money', 'mobile_money_operator' => 'mpesa', 'mobile_money_number' => '12345']), 'USD', 50);
        $this->payroll($this->employee('A1', ['first_name' => 'Carl', 'payment_method' => 'mobile_money', 'mobile_money_operator' => 'airtel_money', 'mobile_money_number' => '00243970000003']), 'CDF', 250000);

        $result = $this->service()->prepareForActor($this->actor, null, '2026-11', PaymentBatch::METHOD_MOBILE_MONEY);
        $this->assertSame(['M3'], array_column($result['skipped'], 'matricule'));
        $this->assertSame(['M2'], array_column($result['warnings'], 'matricule'));
        $batches = collect($result['batches'])->keyBy('operator');

        // M-Pesa : format B2C par défaut, numéros 243XXXXXXXXX.
        $mpesa = $this->service()->exportForActor($this->actor, $batches['mpesa'])['content'];
        $this->assertStringContainsString('"Phone Number",Amount,Name,Reason', $mpesa);
        $this->assertStringContainsString('243810000001,120.00,"Ana M1","Salaire 2026-11"', $mpesa);
        $airtel = $this->service()->exportForActor($this->actor, $batches['airtel_money'])['content'];
        $this->assertStringContainsString('243970000003,250000.00,CDF,"Salaire 2026-11"', $airtel);

        // Un format bancaire ne convient pas à un lot Mobile Money.
        $this->expectException(\App\Engines\Exceptions\PayrollException::class);
        $this->service()->exportForActor($this->actor, $batches['mpesa'], 'rawbank_multi');
    }

    public function test_iso20022_and_company_custom_format(): void
    {
        $this->payroll($this->employee('B1', ['first_name' => 'Dora & Co', 'payment_method' => 'bank', 'bank_account' => '05100 01234567 89']), 'USD', 1500.5);
        $this->payroll($this->employee('B2', ['first_name' => 'Eli', 'payment_method' => 'bank', 'bank_account' => '05100-99']), 'USD', 499.5);
        $batch = $this->service()->prepareForActor($this->actor, null, '2026-11', PaymentBatch::METHOD_BANK)['batches'][0];
        $this->actingAs($this->actor, 'sanctum');

        // ISO 20022 : compte de la société exigé.
        $this->get("/api/v1/payment-batches/{$batch->id}/export?format=iso20022_pain001", ['Accept' => 'application/json'])->assertUnprocessable();
        $this->putJson('/api/v1/payment-file-settings', ['debtor' => ['account' => '00011 0000123', 'bic' => 'RAWBCDKI']])->assertOk();
        $xml = $this->get("/api/v1/payment-batches/{$batch->id}/export?format=iso20022_pain001")->assertOk()->getContent();
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml));
        $this->assertStringContainsString('<NbOfTxs>2</NbOfTxs><CtrlSum>2000.00</CtrlSum>', $xml);
        $this->assertStringContainsString('<Nm>Dora &amp; Co B1</Nm>', $xml);
        $this->assertStringContainsString('<Id>051000123456789</Id>', $xml);
        $this->assertStringContainsString('<BIC>RAWBCDKI</BIC>', $xml);

        // Format personnalisé de la société, puis choisi par défaut pour les virements.
        $settings = $this->putJson('/api/v1/payment-file-settings', [
            'custom' => [[
                'label' => 'TMB salaires', 'method' => 'bank', 'delimiter' => '|', 'header' => false, 'decimal' => ',',
                'columns' => [['header' => 'N', 'field' => 'line_number'], ['header' => 'Compte', 'field' => 'account'], ['header' => 'Montant', 'field' => 'amount'], ['header' => 'Mat', 'field' => 'matricule']],
            ]],
            'defaults' => ['bank' => 'custom_tmb_salaires', 'mobile_money' => ['mpesa' => 'mpesa_b2c']],
        ])->assertOk()->json('data');
        $this->assertSame('custom_tmb_salaires', $settings['defaults']['bank']);
        $csv = $this->get("/api/v1/payment-batches/{$batch->id}/export")->assertOk()->getContent();
        $this->assertStringContainsString("1|\"05100 01234567 89\"|1500,50|B1", $csv);
        $this->assertStringNotContainsString('Compte', $csv);

        $this->putJson('/api/v1/payment-file-settings', ['custom' => [['label' => 'X', 'method' => 'bank', 'columns' => [['field' => 'salaire']]]]])
            ->assertUnprocessable()->assertJsonPath('message', 'Format « X » : champ inconnu « salaire ».');
        $this->putJson('/api/v1/payment-file-settings', ['defaults' => ['bank' => 'mpesa_b2c']])->assertUnprocessable();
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
        ]);
    }

    private function payroll(Employee $employee, string $paymentCurrency, float $netPayment, string $status = Payroll::STATUS_VALIDATED): Payroll
    {
        return Payroll::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'country_id' => $this->company->country_id,
            'period' => '2026-11',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'net' => $netPayment * 2800,
            'currency' => 'CDF',
            'payment_currency' => $paymentCurrency,
            'exchange_rate' => 2800,
            'net_payment' => $netPayment,
            'status' => $status,
        ]);
    }

    private function service(): PaymentBatchService
    {
        return app(PaymentBatchService::class);
    }
}
