<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Services\PayrollAttendanceCalculator;
use App\Application\Services\StatutoryComponentSyncService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\EmployeeSalaryStructureLine;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Tax\Models\LegalTax;
use App\Engines\FormulaEngine;
use App\Engines\ModifierEngine;
use App\Engines\PayrollEngine;
use App\Engines\TaxEngine;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PayrollEngineManualCalcTaxTest extends TestCase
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

        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name')->nullable();
            $table->string('currency')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('country_id')->nullable();
            $table->string('name')->nullable();
            $table->string('currency')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('country_id')->nullable();
            $table->string('currency')->nullable();
            $table->date('hired_at')->nullable();
            $table->date('terminated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_salary_structures', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->decimal('base_salary', 18, 2)->default(0);
            $table->string('currency')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_salary_structure_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_salary_structure_id');
            $table->unsignedBigInteger('salary_component_id');
            $table->decimal('amount_override', 18, 6)->nullable();
            $table->decimal('rate_override', 12, 6)->nullable();
            $table->text('formula_override')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sequence')->default(100);
            $table->timestamps();
        });

        Schema::create('salary_components', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('legal_tax_id')->nullable();
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type');
            $table->string('calculation_type');
            $table->decimal('default_value', 18, 6)->default(0);
            $table->text('formula')->nullable();
            $table->string('base_target')->nullable();
            $table->boolean('is_taxable')->default(true);
            $table->boolean('affects_gross')->default(true);
            $table->boolean('affects_net')->default(true);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_statutory')->default(false);
            $table->unsignedInteger('sequence')->default(100);
            $table->json('depends_on')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('legal_taxes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('country_id');
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('base_target');
            $table->decimal('employer_rate', 8, 4)->default(0);
            $table->decimal('employee_rate', 8, 4)->default(0);
            $table->decimal('ceiling', 18, 2)->nullable();
            $table->decimal('floor', 18, 2)->nullable();
            $table->text('formula')->nullable();
            $table->boolean('reduces_taxable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sequence')->default(100);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tax_brackets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legal_tax_id');
            $table->decimal('min_amount', 18, 2);
            $table->decimal('max_amount', 18, 2)->nullable();
            $table->decimal('rate', 8, 4);
            $table->decimal('fixed_deduction', 18, 2)->default(0);
            $table->unsignedInteger('sequence')->default(0);
            $table->timestamps();
        });

        Schema::create('legal_tax_versions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legal_tax_id');
            $table->date('effective_from');
            $table->decimal('employer_rate', 8, 4)->default(0);
            $table->decimal('employee_rate', 8, 4)->default(0);
            $table->decimal('ceiling', 18, 2)->nullable();
            $table->decimal('floor', 18, 2)->nullable();
            $table->text('formula')->nullable();
            $table->text('employer_formula')->nullable();
            $table->string('applies_if')->nullable();
            $table->json('brackets')->nullable();
            $table->string('legal_reference')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_dependents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('relationship', 20);
            $table->string('first_name');
            $table->boolean('is_tax_dependent')->default(true);
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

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

        Schema::create('company_taxes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('legal_tax_id');
            $table->decimal('override_employer_rate', 8, 4)->nullable();
            $table->decimal('override_employee_rate', 8, 4)->nullable();
            $table->decimal('override_ceiling', 18, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('attendance_date');
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_out_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->string('status');
            $table->softDeletes();
        });

        Schema::create('leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('leave_type');
            $table->string('duration_kind')->nullable();
            $table->softDeletes();
        });

        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('date')->nullable();
            $table->boolean('recurring')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        // Jours futurs = payables avec assumeUnrecordedAttendancePayable.
        Carbon::setTestNow('2025-12-15');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_manual_calc_tax_applies_progressive_ir_after_taxable_is_ready(): void
    {
        [$employee, $tax] = $this->seedManualPayroll(baseSalary: 10000.0);

        $result = $this->engine()->run($employee, '2026-01', assumeUnrecordedAttendancePayable: true);

        $irLine = collect($result->lines)->first(
            fn ($line) => $line->code === $tax->code && $line->kind === 'tax_employee'
        );

        $this->assertNotNull($irLine);
        // Base 10000 in bracket 5000–∞ @ 20% on slice above 5000 → 1000
        $this->assertSame(1000.0, $irLine->amount);
        $this->assertSame(9000.0, $result->net);
        $this->assertSame(10000.0, $result->taxable);
    }

    public function test_base_modifier_enters_taxable_and_raises_manual_ir(): void
    {
        [$employee, $tax] = $this->seedManualPayroll(baseSalary: 10000.0);

        PayrollModifier::query()->create([
            'scope' => PayrollModifier::SCOPE_EMPLOYEE,
            'employee_id' => $employee->id,
            'code' => 'RETRO',
            'name' => 'Rappel',
            'target' => PayrollModifier::TARGET_BASE,
            'type' => PayrollModifier::TYPE_FIXED,
            'value' => 5000,
            'sign' => '+',
            'is_active' => true,
            'sequence' => 10,
        ]);

        $result = $this->engine()->run($employee, '2026-01', assumeUnrecordedAttendancePayable: true);

        $this->assertSame(15000.0, $result->base);
        $this->assertSame(15000.0, $result->gross);
        $this->assertSame(15000.0, $result->taxable);

        $irLine = collect($result->lines)->first(
            fn ($line) => $line->code === $tax->code && $line->kind === 'tax_employee'
        );
        $this->assertNotNull($irLine);
        // 15000 → slice (15000-5000)*0.2 = 2000
        $this->assertSame(2000.0, $irLine->amount);
        $this->assertSame(13000.0, $result->net);
    }

    /**
     * @return array{0: Employee, 1: LegalTax}
     */
    private function seedManualPayroll(float $baseSalary): array
    {
        $country = Country::query()->create([
            'code' => 'MA',
            'name' => 'Maroc',
            'currency' => 'MAD',
        ]);

        $company = Company::query()->create([
            'country_id' => $country->id,
            'name' => 'Test Co',
            'currency' => 'MAD',
            'settings' => [
                'payroll' => [
                    'statutory_mode' => StatutoryComponentSyncService::MODE_MANUAL,
                ],
            ],
        ]);
        $company->setRelation('country', $country);
        $company->setRelation('companyTaxes', collect());

        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'country_id' => $country->id,
            'currency' => 'MAD',
            'hired_at' => '2025-01-01',
        ]);
        $employee->setRelation('company', $company);
        $employee->setRelation('country', $country);

        $tax = LegalTax::query()->create([
            'country_id' => $country->id,
            'code' => 'IR',
            'name' => 'Impôt sur le revenu',
            'type' => LegalTax::TYPE_PROGRESSIVE,
            'base_target' => LegalTax::BASE_TAXABLE,
            'employer_rate' => 0,
            'employee_rate' => 0,
            'reduces_taxable' => false,
            'is_active' => true,
            'sequence' => 50,
        ]);
        $tax->brackets()->createMany([
            ['min_amount' => 0, 'max_amount' => 5000, 'rate' => 0.0, 'fixed_deduction' => 0, 'sequence' => 0],
            ['min_amount' => 5000, 'max_amount' => null, 'rate' => 0.2, 'fixed_deduction' => 0, 'sequence' => 1],
        ]);

        $component = SalaryComponent::query()->create([
            'company_id' => $company->id,
            'country_id' => $country->id,
            'legal_tax_id' => $tax->id,
            'code' => 'IR_MANUAL',
            'name' => 'IR (manuel)',
            'type' => SalaryComponent::TYPE_DEDUCTION,
            'calculation_type' => SalaryComponent::CALC_TAX,
            'default_value' => 0,
            'base_target' => LegalTax::BASE_TAXABLE,
            'is_taxable' => false,
            'affects_gross' => false,
            'affects_net' => true,
            'is_active' => true,
            'is_statutory' => true,
            'sequence' => 50,
        ]);

        $structure = EmployeeSalaryStructure::query()->create([
            'employee_id' => $employee->id,
            'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
            'base_salary' => $baseSalary,
            'currency' => 'MAD',
            'effective_from' => '2025-01-01',
            'effective_to' => null,
        ]);

        EmployeeSalaryStructureLine::query()->create([
            'employee_salary_structure_id' => $structure->id,
            'salary_component_id' => $component->id,
            'is_active' => true,
            'sequence' => 50,
        ]);

        return [$employee->fresh(), $tax];
    }

    private function engine(): PayrollEngine
    {
        return new PayrollEngine(
            new FormulaEngine(),
            new TaxEngine(new FormulaEngine()),
            new ModifierEngine(new FormulaEngine()),
            new PayrollAttendanceCalculator(),
        );
    }
}
