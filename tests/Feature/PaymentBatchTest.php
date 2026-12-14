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

        $this->seed(CountrySeeder::class);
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

        $file = $this->service()->exportForActor($this->actor, $batches['mpesa']);
        $this->assertStringContainsString('+243810000001;mpesa;450.50;USD', $file['content']);
        $this->assertSame(PaymentBatch::STATUS_EXPORTED, $batches['mpesa']->fresh()->status);

        $paid = $this->service()->markPaidForActor($this->actor, $batches['mpesa']->fresh());
        $this->assertSame(PaymentBatch::STATUS_PAID, $paid->status);
        $this->assertSame(2, Payroll::query()->where('status', Payroll::STATUS_PAID)->count());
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
