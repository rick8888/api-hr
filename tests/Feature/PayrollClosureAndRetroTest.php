<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\PayrollPeriodClosureService;
use App\Application\Services\PayrollRetroAdjustmentService;
use App\Application\Services\PayrollRetroBulkService;
use App\Application\Services\PayrollService;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\PayrollModifier;
use App\Domain\Payroll\Models\PayrollRetroAdjustment;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DrcTaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 : clôture des mois de paie et rappels rétroactifs.
 */
final class PayrollClosureAndRetroTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Employee $employee;

    private EmployeeSalaryStructure $structure;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(DrcTaxSeeder::class);
        $rdc = Country::query()->where('code', 'CD')->firstOrFail();

        $this->company = Company::query()->create([
            'country_id' => $rdc->id,
            'name' => 'Kisangani Agro',
            'currency' => 'CDF',
            'settings' => ['payroll' => ['lop_deduction_enabled' => false]],
        ]);
        $this->employee = Employee::query()->create([
            'company_id' => $this->company->id,
            'country_id' => $rdc->id,
            'matricule' => 'KA-001',
            'first_name' => 'Patience',
            'last_name' => 'Ilunga',
            'hired_at' => '2022-01-01',
            'currency' => 'CDF',
        ]);
        $this->structure = EmployeeSalaryStructure::query()->create([
            'employee_id' => $this->employee->id,
            'name' => 'Contrat',
            'base_salary' => 2_600_000,
            'currency' => 'CDF',
            'effective_from' => '2022-01-01',
            'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
        ]);
        $this->actor = User::query()->create([
            'name' => 'RH',
            'email' => 'rh@kisangani.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);
    }

    public function test_closed_period_freezes_payslips_until_reopened(): void
    {
        $payroll = $this->validatedPayroll('2026-09');
        $closure = $this->closures()->closeForActor($this->actor, $this->company->id, '2026-09');

        $this->assertSame(1, $closure->totals['payrolls']);
        $this->assertEqualsWithDelta((float) $payroll->net, $closure->totals['by_currency'][0]['net'], 0.01);

        $this->assertRefused(fn () => $this->payrolls()->updateStatus($payroll, Payroll::STATUS_COMPUTED));
        $this->assertRefused(fn () => $this->payrolls()->delete($payroll));
        $this->assertRefused(fn () => $this->payrolls()->generate($this->employee, '2026-09'));
        $report = $this->payrolls()->generateForCompany($this->company, '2026-09', ['force' => true]);
        $this->assertSame(0, $report['generated']);
        $this->assertSame('période 2026-09 clôturée', $report['details'][0]['reason']);

        // Le paiement d'un bulletin validé reste possible après clôture.
        $paid = $this->payrolls()->updateStatus($payroll, Payroll::STATUS_PAID);
        $this->assertSame(Payroll::STATUS_PAID, $paid->status);

        $this->assertRefused(fn () => $this->closures()->closeForActor($this->actor, $this->company->id, '2026-09'), 'déjà clôturée');

        $reopened = $this->closures()->reopenForActor($this->actor, $closure, 'Erreur de prime à corriger');
        $this->assertNotNull($reopened->reopened_at);
        $this->assertSame('Erreur de prime à corriger', $reopened->reopen_reason);

        // Période rouverte : les bulletins redeviennent modifiables.
        $this->payrolls()->ensurePeriodOpen($this->company->id, '2026-09');
        $this->assertTrue($this->closures()->statusForActor($this->actor, $this->company->id, '2026-09')['closed'] === false);
    }

    public function test_period_cannot_be_closed_with_payslips_still_to_validate(): void
    {
        $this->payrolls()->generate($this->employee, '2026-09');

        $status = $this->closures()->statusForActor($this->actor, $this->company->id, '2026-09');
        $this->assertFalse($status['can_close']);
        $this->assertSame(1, $status['counts'][Payroll::STATUS_COMPUTED]);

        $this->assertRefused(
            fn () => $this->closures()->closeForActor($this->actor, $this->company->id, '2026-09'),
            '1 bulletin(s) encore à valider ou à annuler.',
        );
    }

    public function test_retroactive_raise_is_paid_as_a_recall_in_the_next_open_month(): void
    {
        $this->validatedPayroll('2026-09');
        $this->closures()->closeForActor($this->actor, $this->company->id, '2026-09');

        // Augmentation rétroactive au 1er septembre.
        $this->structure->update(['base_salary' => 2_900_000]);

        $preview = $this->retro()->previewForActor($this->actor, $this->employee, '2026-09');
        $this->assertEqualsWithDelta(300_000.0, $preview['delta_taxable'], 0.01);
        $this->assertEqualsWithDelta(0.0, $preview['delta_non_taxable'], 0.01);
        $this->assertSame('BASE_SALARY', $preview['lines'][0]['code']);
        $this->assertStringContainsString('[À VALIDER]', $preview['rule_note']);

        // Pas de versement dans une période antérieure ou clôturée.
        $this->assertRefused(fn () => $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-09', null), 'postérieure');

        $adjustment = $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-10', 'Avenant du 15/10');
        $this->assertSame(PayrollRetroAdjustment::STATUS_APPLIED, $adjustment->status);
        $modifier = PayrollModifier::query()->findOrFail($adjustment->modifier_ids[0]);
        $this->assertSame('RAPPEL_202609', $modifier->code);
        $this->assertSame('Rappel de salaire 09/2026', $modifier->name);
        $this->assertSame(PayrollModifier::TARGET_GROSS, $modifier->target);
        $this->assertSame('+', $modifier->sign);

        // Le bulletin d'octobre intègre le rappel (soumis à CNSS et IPR).
        $october = $this->payrolls()->generate($this->employee->fresh(), '2026-10');
        $this->assertContains('RAPPEL_202609', $october->lines->pluck('code')->all());
        $this->assertEqualsWithDelta(3_200_000.0, (float) $october->gross, 0.01);

        // Le bulletin d'origine n'a pas bougé, et l'écart déjà régularisé n'est pas repayé.
        $this->assertEqualsWithDelta(2_600_000.0, (float) Payroll::query()->where('period', '2026-09')->value('gross'), 0.01);
        $again = $this->retro()->previewForActor($this->actor, $this->employee, '2026-09');
        $this->assertEqualsWithDelta(0.0, $again['delta_taxable'], 0.01);
        $this->assertCount(1, $again['already_applied']);
        $this->assertRefused(fn () => $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-11', null), 'Aucun écart');

        // Annulation tant que le bulletin d'octobre n'est pas validé.
        $cancelled = $this->retro()->cancelForActor($this->actor, $adjustment);
        $this->assertSame(PayrollRetroAdjustment::STATUS_CANCELLED, $cancelled->status);
        $this->assertTrue($cancelled->details['target_payroll_to_regenerate']);
        $this->assertNull(PayrollModifier::query()->find($modifier->id));
    }

    public function test_overpayment_becomes_a_deduction_and_locked_targets_are_refused(): void
    {
        $this->validatedPayroll('2026-09');
        $this->validatedPayroll('2026-10');
        $this->structure->update(['base_salary' => 2_500_000]);

        // Octobre est déjà validé : le trop-perçu doit aller sur novembre.
        $this->assertRefused(fn () => $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-10', null), 'déjà validated');

        $this->closures()->closeForActor($this->actor, $this->company->id, '2026-10');
        $this->assertRefused(fn () => $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-10', null), 'clôturée');

        $adjustment = $this->retro()->applyForActor($this->actor, $this->employee, '2026-09', '2026-11', null);
        $this->assertEqualsWithDelta(-100_000.0, (float) $adjustment->delta_taxable, 0.01);
        $modifier = PayrollModifier::query()->findOrFail($adjustment->modifier_ids[0]);
        $this->assertSame('-', $modifier->sign);
        $this->assertSame('Trop-perçu 09/2026', $modifier->name);
    }

    public function test_http_endpoints_and_tenant_isolation(): void
    {
        $this->validatedPayroll('2026-09');
        $base = '/api/v1/payroll';

        $this->actingAs($this->actor, 'sanctum')
            ->getJson("{$base}/period-closures/status?period=2026-09&company_id={$this->company->id}")
            ->assertOk()->assertJsonPath('data.can_close', true);

        $closureId = $this->actingAs($this->actor, 'sanctum')
            ->postJson("{$base}/period-closures", ['period' => '2026-09', 'company_id' => $this->company->id])
            ->assertCreated()->json('data.id');

        $this->actingAs($this->actor, 'sanctum')
            ->postJson("{$base}/period-closures/{$closureId}/reopen", [])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->structure->update(['base_salary' => 2_700_000]);
        $this->actingAs($this->actor, 'sanctum')
            ->postJson("{$base}/retro-adjustments/preview", ['employee_id' => $this->employee->id, 'source_period' => '2026-09'])
            ->assertOk()->assertJsonPath('data.delta_taxable', 100000);
        $this->actingAs($this->actor, 'sanctum')
            ->postJson("{$base}/retro-adjustments", ['employee_id' => $this->employee->id, 'source_period' => '2026-09'])
            ->assertUnprocessable()->assertJsonValidationErrors('target_period');
        $this->actingAs($this->actor, 'sanctum')
            ->postJson("{$base}/retro-adjustments", ['employee_id' => $this->employee->id, 'source_period' => '2026-09', 'target_period' => '2026-10'])
            ->assertCreated()->assertJsonPath('data.target_period', '2026-10');
        $this->actingAs($this->actor, 'sanctum')
            ->getJson("{$base}/retro-adjustments?company_id={$this->company->id}")
            ->assertOk()->assertJsonCount(1, 'data');

        // Un admin d'une autre société ne voit ni la clôture ni le salarié.
        $other = Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre SARL', 'currency' => 'CDF']);
        $otherAdmin = User::query()->create([
            'name' => 'Admin autre',
            'email' => 'admin@autre.test',
            'password' => 'secret-password',
            'role' => 'super_admin',
        ]);
        $otherAdmin->forceFill(['role' => 'admin', 'company_id' => $other->id])->save();
        $this->assertRefused(
            fn () => $this->closures()->reopenForActor($otherAdmin, \App\Domain\Payroll\Models\PayrollPeriodClosure::query()->withoutGlobalScopes()->findOrFail($closureId), 'Tentative externe'),
            null,
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        );
        $this->assertRefused(
            fn () => $this->retro()->previewForActor($otherAdmin, $this->employee, '2026-09'),
            null,
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        );
        $this->assertCount(0, $this->closures()->listForActor($otherAdmin, $this->company->id));
    }

    public function test_collective_recall_applies_to_everyone_and_reports_blocked_employees(): void
    {
        $colleague = $this->colleague('KA-002', 'Ventes');
        $leaver = $this->colleague('KA-003', 'Production');
        $unchanged = $this->colleague('KA-004', 'Production');
        $this->colleague('KA-005', 'Ventes');   // sans bulletin : ignoré
        foreach ([$this->employee, $colleague, $leaver, $unchanged] as $employee) {
            $this->payrolls()->updateStatus($this->payrolls()->generate($employee->fresh(), '2026-09'), Payroll::STATUS_VALIDATED);
        }
        EmployeeSalaryStructure::query()->where('employee_id', '!=', $unchanged->id)->increment('base_salary', 100_000);
        $leaver->update(['terminated_at' => '2026-09-30']);

        $url = '/api/v1/payroll/retro-adjustments';
        $payload = ['company_id' => $this->company->id, 'source_period' => '2026-09', 'target_period' => '2026-10'];
        $this->actingAs($this->actor, 'sanctum');

        $this->postJson("{$url}/bulk-preview", ['target_period' => '2026-09'] + $payload)->assertUnprocessable();
        $this->postJson("{$url}/bulk-preview", ['department' => 'Ventes'] + $payload)->assertOk()->assertJsonCount(1, 'data.employees');

        $preview = $this->postJson("{$url}/bulk-preview", $payload)->assertOk()->json('data');
        $this->assertSame([4, 1], [$preview['examined'], $preview['unchanged']]);
        $this->assertCount(3, $preview['employees']);
        $this->assertEqualsWithDelta(200_000.0, $preview['totals']['delta_taxable'], 0.01);
        $blocked = collect($preview['employees'])->firstWhere('matricule', 'KA-003');
        $this->assertStringContainsString('décompte final', $blocked['blocked']);

        $this->postJson("{$url}/bulk", $payload)->assertUnprocessable()->assertJsonValidationErrors('employee_ids');
        $ids = [$this->employee->id, $colleague->id, $leaver->id];
        $result = $this->postJson("{$url}/bulk", $payload + ['employee_ids' => $ids, 'reason' => 'Augmentation générale'])->assertOk()->json('data');
        $this->assertSame(2, $result['applied']);
        $this->assertSame(['KA-003'], array_column($result['skipped'], 'matricule'));
        $this->assertSame(2, PayrollModifier::query()->where('code', 'RAPPEL_202609')->count());
        // Le département est figé sur le bulletin au calcul (tableau de bord RH).
        $this->assertSame('Ventes', Payroll::query()->withoutGlobalScopes()->where('employee_id', $colleague->id)->value('department'));

        // Deuxième envoi : rien n'est versé deux fois.
        $this->postJson("{$url}/bulk", $payload + ['employee_ids' => $ids])->assertOk()->assertJsonPath('data.applied', 0);
        $this->assertSame(2, PayrollRetroAdjustment::query()->withoutGlobalScopes()->count());

        // Une autre société ne peut pas viser ces salariés.
        $other = Company::query()->create(['country_id' => $this->company->country_id, 'name' => 'Autre SARL', 'currency' => 'CDF']);
        $result = app(PayrollRetroBulkService::class)
            ->applyForActor($this->actor, $other->id, '2026-09', '2026-11', $ids, null);
        $this->assertSame(['applied' => 0, 'skipped' => []], $result);
    }

    private function colleague(string $matricule, string $department): Employee
    {
        $employee = $this->employee->replicate()->fill(['matricule' => $matricule, 'department' => $department, 'last_name' => $matricule]);
        $employee->save();
        $this->structure->replicate()->fill(['employee_id' => $employee->id])->save();

        return $employee;
    }

    private function validatedPayroll(string $period): Payroll
    {
        $payroll = $this->payrolls()->generate($this->employee->fresh(), $period);

        return $this->payrolls()->updateStatus($payroll, Payroll::STATUS_VALIDATED);
    }

    /** @param class-string<\Throwable> $exception */
    private function assertRefused(callable $action, ?string $message = 'clôturée', string $exception = PayrollException::class): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e, $e->getMessage());
            if ($message !== null) {
                $this->assertStringContainsString($message, $e->getMessage());
            }

            return;
        }
        $this->fail('Action acceptée alors qu\'elle devait être refusée.');
    }

    private function payrolls(): PayrollService
    {
        return app(PayrollService::class);
    }

    private function closures(): PayrollPeriodClosureService
    {
        return app(PayrollPeriodClosureService::class);
    }

    private function retro(): PayrollRetroAdjustmentService
    {
        return app(PayrollRetroAdjustmentService::class);
    }
}
