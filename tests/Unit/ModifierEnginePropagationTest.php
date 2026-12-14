<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\DTO\Payroll\PayrollContext;
use App\Application\DTO\Payroll\PayrollResult;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Engines\FormulaEngine;
use App\Engines\ModifierEngine;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ModifierEnginePropagationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');

        Schema::create('payroll_modifiers', function (Blueprint $table): void {
            $table->id();
            $table->string('scope')->default('employee');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('target');
            $table->string('type');
            $table->decimal('value', 18, 6)->default(0);
            $table->text('formula')->nullable();
            $table->string('sign')->default('+');
            $table->string('period_from', 7)->nullable();
            $table->string('period_to', 7)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sequence')->default(100);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_base_modifier_propagates_to_gross_net_and_is_taxable(): void
    {
        PayrollModifier::query()->create([
            'scope' => PayrollModifier::SCOPE_EMPLOYEE,
            'employee_id' => 1,
            'code' => 'RETRO',
            'name' => 'Rappel',
            'target' => PayrollModifier::TARGET_BASE,
            'type' => PayrollModifier::TYPE_FIXED,
            'value' => 500,
            'sign' => '+',
            'is_active' => true,
            'sequence' => 10,
        ]);

        $result = $this->buildResult(1000);
        $this->engine()->applyForTarget($this->context(), $result, PayrollModifier::TARGET_BASE);

        $this->assertSame(1500.0, $result->base);
        $this->assertSame(1500.0, $result->gross);
        $this->assertSame(1500.0, $result->net);
        $this->assertSame(500.0, $result->totalEarnings);
        $this->assertTrue($result->lines[0]->isTaxable);
        $this->assertTrue($result->lines[0]->affectsGross);
    }

    public function test_gross_modifier_updates_net_and_is_taxable(): void
    {
        PayrollModifier::query()->create([
            'scope' => PayrollModifier::SCOPE_EMPLOYEE,
            'employee_id' => 1,
            'code' => 'PRIME',
            'name' => 'Prime',
            'target' => PayrollModifier::TARGET_GROSS,
            'type' => PayrollModifier::TYPE_FIXED,
            'value' => 200,
            'sign' => '+',
            'is_active' => true,
            'sequence' => 10,
        ]);

        $result = $this->buildResult(1000);
        $this->engine()->applyForTarget($this->context(), $result, PayrollModifier::TARGET_GROSS);

        $this->assertSame(1000.0, $result->base);
        $this->assertSame(1200.0, $result->gross);
        $this->assertSame(1200.0, $result->net);
        $this->assertTrue($result->lines[0]->isTaxable);
        $this->assertTrue($result->lines[0]->affectsGross);
    }

    private function engine(): ModifierEngine
    {
        return new ModifierEngine(new FormulaEngine());
    }

    private function context(): PayrollContext
    {
        $company = new Company();
        $company->id = 1;
        $company->settings = [];

        $country = new Country();
        $country->id = 1;
        $country->code = 'MA';

        $employee = new Employee();
        $employee->id = 1;

        return new PayrollContext(
            employee: $employee,
            company: $company,
            country: $country,
            structure: new EmployeeSalaryStructure(),
            period: Carbon::parse('2026-01-01')->format('Y-m'),
            periodStart: '2026-01-01',
            periodEnd: '2026-01-31',
            baseSalary: 1000,
            currency: 'MAD',
        );
    }

    private function buildResult(float $amount): PayrollResult
    {
        $result = new PayrollResult();
        $result->base = $amount;
        $result->gross = $amount;
        $result->taxable = $amount;
        $result->net = $amount;

        return $result;
    }
}
