<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Services\PayrollService;
use App\Application\Services\TenantContactUserService;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\Country;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeDependent;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Payroll\Models\EmployeeSalaryStructure;
use App\Domain\Payroll\Models\Payroll;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\Subscription\Models\SubscriptionPlan;
use App\Domain\Tax\Models\LegalTax;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Entreprise démo RDC (Kinshasa) + tenant + employés + paies validées.
 * Destinée aux tests CNSS DMFP / IPR / échéances.
 */
final class DemoRdcSeeder extends Seeder
{
    private const COMPANY_CODE = 'KIN-DEMO-CD';

    private const TENANT_EMAIL = 'tenant.rdc@bravorh.demo';

    private const TENANT_PASSWORD = 'password123';

    private const ADMIN_EMAIL = 'admin.rdc@bravorh.demo';

    public function run(): void
    {
        DemoEnvironmentGuard::ensureAllowed(self::class);

        // S'assurer que les taxes RDC sont actives (CNSS_RDC, IPR, …).
        $this->call(DrcTaxSeeder::class);
        $this->call(ComplianceSeeder::class);

        $country = Country::query()->where('code', 'CD')->firstOrFail();

        $company = Company::query()->updateOrCreate(
            ['code' => self::COMPANY_CODE],
            [
                'country_id' => $country->id,
                'name' => 'Congo Business Solutions SARL',
                'legal_name' => 'Congo Business Solutions SARL',
                'tax_id' => 'A1234567L',
                'registration_number' => 'CD/KIN/RCCM/23-B-01234',
                'email' => self::TENANT_EMAIL,
                'phone' => '+243 81 000 1122',
                'address' => 'Avenue du Commerce 18, Gombe, Kinshasa',
                'currency' => 'CDF',
                'is_active' => true,
                'settings' => [
                    'demo_fixture' => true,
                    'subdomain' => 'congo-bs',
                    'legal_form' => 'SARL',
                    'vat_number' => 'A1234567L',
                    'industry' => 'Services',
                    'language' => 'fr',
                    'timezone' => 'Africa/Kinshasa',
                    'headcount_range' => '11-50',
                    'plan' => 'Business',
                    'cnss_affiliation_number' => 'AB123456789',
                    'website' => 'https://congo-bs.demo',
                    'address' => [
                        'street' => 'Avenue du Commerce 18',
                        'city' => 'Kinshasa',
                        'postal_code' => '00000',
                        'state' => 'Kinshasa',
                    ],
                    'primary_contact' => [
                        'title' => 'M.',
                        'first_name' => 'Patrick',
                        'last_name' => 'Mbala',
                        'job_title' => 'Directeur général',
                        'email' => self::TENANT_EMAIL,
                        'phone' => '+243 81 000 1122',
                        'mobile' => '+243 97 000 3344',
                        'language' => 'fr',
                        'role' => 'tenant',
                    ],
                    'payroll' => [
                        'statutory_mode' => 'automatic',
                        'auto_generation_enabled' => false,
                        // Démo sans pointage : paie au forfait (aucune déduction pour jours non pointés).
                        'lop_deduction_enabled' => false,
                    ],
                ],
            ],
        );

        $tenant = app(TenantContactUserService::class)->syncForCompany(
            $company,
            config('app.demo_seed_password') ?: self::TENANT_PASSWORD,
        );

        User::query()->updateOrCreate(
            ['email' => self::ADMIN_EMAIL],
            [
                'name' => 'Grace Ilunga',
                'role' => 'admin',
                'company_id' => $company->id,
                'password' => Hash::make(config('app.demo_seed_password') ?: self::TENANT_PASSWORD),
            ],
        );

        $this->ensureActiveSubscription($company);

        $components = $this->seedSalaryComponents($company, $country);
        $employees = $this->seedEmployees($company, $country, $components);
        $this->seedExchangeRates($company);
        $this->seedLeave($company, $employees);
        $this->seedPayrolls($employees);

        $this->command?->info('Demo RDC prête.');
        $this->command?->table(
            ['Compte', 'Email', 'Mot de passe'],
            [
                ['Tenant', self::TENANT_EMAIL, config('app.demo_seed_password') ?: self::TENANT_PASSWORD],
                ['Admin RH', self::ADMIN_EMAIL, config('app.demo_seed_password') ?: self::TENANT_PASSWORD],
            ],
        );
        $this->command?->info(sprintf(
            'Entreprise %s — affiliation CNSS %s — NIF %s — %d employés — tenant #%s',
            $company->code,
            $company->settings['cnss_affiliation_number'] ?? '',
            $company->tax_id,
            $employees->count(),
            $tenant?->id ?? 'n/a',
        ));
    }

    /** @return array<string, SalaryComponent> */
    private function seedSalaryComponents(Company $company, Country $country): array
    {
        $defs = [
            [
                'code' => 'PRIME_TRANSPORT',
                'name' => 'Prime de transport',
                'type' => SalaryComponent::TYPE_EARNING,
                'calculation_type' => SalaryComponent::CALC_FIXED,
                'default_value' => 150_000,
                'is_taxable' => false,
                // [À VALIDER] Indemnité de transport hors assiette CNSS.
                'excluded_tax_codes' => ['CNSS_RDC'],
                'affects_gross' => true,
                'affects_net' => true,
                'sequence' => 10,
            ],
            [
                'code' => 'PRIME_LOGEMENT',
                'name' => 'Indemnité de logement',
                'type' => SalaryComponent::TYPE_EARNING,
                'calculation_type' => SalaryComponent::CALC_PERCENT,
                'default_value' => 0.10,
                'base_target' => 'BASE',
                'is_taxable' => true,
                // [À VALIDER] Logement exonéré d'IPR et hors assiette CNSS
                // jusqu'à 30 % du salaire de base ; l'excédent est imposable.
                'exemption_cap_formula' => 'BASE_SALARY * 0.3',
                'excluded_tax_codes' => ['CNSS_RDC'],
                'affects_gross' => true,
                'affects_net' => true,
                'sequence' => 20,
            ],
            [
                'code' => 'PRIME_ANCIENNETE',
                'name' => 'Prime d\'ancienneté',
                'type' => SalaryComponent::TYPE_EARNING,
                'calculation_type' => SalaryComponent::CALC_PERCENT,
                'default_value' => 0.05,
                'base_target' => 'BASE',
                'is_taxable' => true,
                'affects_gross' => true,
                'affects_net' => true,
                'sequence' => 30,
            ],
        ];

        $models = [];
        foreach ($defs as $def) {
            $models[$def['code']] = SalaryComponent::query()->updateOrCreate(
                ['company_id' => $company->id, 'code' => $def['code']],
                array_merge($def, [
                    'country_id' => $country->id,
                    'is_active' => true,
                    'is_statutory' => false,
                ]),
            );
        }

        return $models;
    }

    /**
     * @param  array<string, SalaryComponent>  $components
     * @return \Illuminate\Support\Collection<int, Employee>
     */
    private function seedEmployees(Company $company, Country $country, array $components)
    {
        $people = [
            [
                'matricule' => 'CD-EMP-001',
                'first_name' => 'Joseph',
                'last_name' => 'Mukendi Kalala',
                'email' => 'joseph.mukendi@congo-bs.demo',
                'job_title' => 'Responsable commercial',
                'department' => 'Commercial',
                'hired_at' => '2022-03-01',
                'national_id' => '1-72-KIB-00123',
                'social_security_number' => '10020030001',
                'base_salary' => 2_500_000,
                'marital_status' => 'married',
                'payment' => ['method' => 'bank', 'bank_account' => 'CD08 0101 0000 0012 3456 7890 112'],
                'dependents' => [
                    ['relationship' => 'spouse', 'first_name' => 'Chantal', 'date_of_birth' => '1990-04-12'],
                    ['relationship' => 'child', 'first_name' => 'Grâce', 'date_of_birth' => '2014-09-03'],
                    ['relationship' => 'child', 'first_name' => 'Daniel', 'date_of_birth' => '2017-01-21'],
                    ['relationship' => 'child', 'first_name' => 'Ruth', 'date_of_birth' => '2021-06-30'],
                ],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                    ['code' => 'PRIME_LOGEMENT', 'sequence' => 20, 'rate_override' => 0.12],
                    ['code' => 'PRIME_ANCIENNETE', 'sequence' => 30, 'rate_override' => 0.08],
                ],
            ],
            [
                'matricule' => 'CD-EMP-002',
                'first_name' => 'Amina',
                'last_name' => 'Lusamba',
                'email' => 'amina.lusamba@congo-bs.demo',
                'job_title' => 'Comptable',
                'department' => 'Finance',
                'hired_at' => '2023-06-15',
                'national_id' => '1-85-GOM-00456',
                'social_security_number' => '10020030002',
                'base_salary' => 1_800_000,
                'marital_status' => 'single',
                'payment' => ['method' => 'mobile_money', 'operator' => 'orange_money', 'number' => '+243890000002'],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                    ['code' => 'PRIME_LOGEMENT', 'sequence' => 20],
                ],
            ],
            [
                'matricule' => 'CD-EMP-003',
                'first_name' => 'David',
                'last_name' => 'Ilunga Kasongo',
                'email' => 'david.ilunga@congo-bs.demo',
                'job_title' => 'Développeur',
                'department' => 'IT',
                'hired_at' => '2024-01-10',
                'national_id' => '1-90-LIM-00789',
                'social_security_number' => '10020030003',
                'base_salary' => 2_200_000,
                'marital_status' => 'single',
                'payment' => ['method' => 'bank', 'bank_account' => 'CD08 0202 0000 0098 7654 3210 445'],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                    ['code' => 'PRIME_ANCIENNETE', 'sequence' => 30, 'rate_override' => 0.03],
                ],
            ],
            [
                'matricule' => 'CD-EMP-004',
                'first_name' => 'Sarah',
                'last_name' => 'Mwamba',
                'email' => 'sarah.mwamba@congo-bs.demo',
                'job_title' => 'Assistante RH',
                'department' => 'RH',
                'hired_at' => '2025-02-01',
                'national_id' => '1-95-NGI-00901',
                'social_security_number' => '10020030004',
                'base_salary' => 1_200_000,
                'marital_status' => 'married',
                'payment' => ['method' => 'mobile_money', 'operator' => 'mpesa', 'number' => '+243810000004'],
                'dependents' => [
                    ['relationship' => 'child', 'first_name' => 'Nathan', 'date_of_birth' => '2022-11-08'],
                ],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                ],
            ],
            [
                'matricule' => 'CD-EMP-005',
                'first_name' => 'Eric',
                'last_name' => 'Lukusa',
                'email' => 'eric.lukusa@congo-bs.demo',
                'job_title' => 'Magasinier',
                'department' => 'Logistique',
                'hired_at' => '2021-11-20',
                'national_id' => '1-68-MAS-00234',
                'social_security_number' => '10020030005',
                'base_salary' => 950_000,
                'marital_status' => 'married',
                'payment' => ['method' => 'mobile_money', 'operator' => 'airtel_money', 'number' => '+243970000005'],
                'dependents' => [
                    ['relationship' => 'spouse', 'first_name' => 'Annie', 'date_of_birth' => '1985-02-17'],
                    ['relationship' => 'child', 'first_name' => 'Moïse', 'date_of_birth' => '2012-05-14'],
                ],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                    ['code' => 'PRIME_ANCIENNETE', 'sequence' => 30, 'rate_override' => 0.10],
                ],
            ],
            [
                // Expatrié sous contrat en USD : paie calculée en CDF (CNSS, IPR, IERE),
                // net versé en USD au taux du mois.
                'matricule' => 'CD-EMP-006',
                'first_name' => 'Laurent',
                'last_name' => 'Mercier',
                'email' => 'laurent.mercier@congo-bs.demo',
                'job_title' => 'Directeur des opérations',
                'department' => 'Direction',
                'hired_at' => '2024-09-01',
                'national_id' => 'P-FR-19820614',
                'social_security_number' => '10020030006',
                'base_salary' => 3_500,
                'currency' => 'USD',
                'nationality' => 'FR',
                'is_expatriate' => true,
                'marital_status' => 'married',
                'payment' => ['method' => 'bank', 'bank_account' => 'CD08 0303 0000 0055 0011 2233 778'],
                'dependents' => [
                    ['relationship' => 'spouse', 'first_name' => 'Claire', 'date_of_birth' => '1984-03-02'],
                    ['relationship' => 'child', 'first_name' => 'Hugo', 'date_of_birth' => '2016-10-19'],
                ],
                'lines' => [
                    ['code' => 'PRIME_TRANSPORT', 'sequence' => 10],
                    ['code' => 'PRIME_LOGEMENT', 'sequence' => 20],
                ],
            ],
        ];

        $employees = collect();

        foreach ($people as $person) {
            $employee = Employee::query()->updateOrCreate(
                ['matricule' => $person['matricule']],
                [
                    'company_id' => $company->id,
                    'country_id' => $country->id,
                    'first_name' => $person['first_name'],
                    'last_name' => $person['last_name'],
                    'email' => $person['email'],
                    'job_title' => $person['job_title'],
                    'department' => $person['department'],
                    'contract_type' => 'CDI',
                    'hired_at' => $person['hired_at'],
                    'national_id' => $person['national_id'],
                    'social_security_number' => $person['social_security_number'],
                    'tax_number' => 'NIF-'.$person['matricule'],
                    'base_salary' => $person['base_salary'],
                    'currency' => $person['currency'] ?? 'CDF',
                    'nationality' => $person['nationality'] ?? 'CD',
                    'is_expatriate' => $person['is_expatriate'] ?? false,
                    'marital_status' => $person['marital_status'] ?? null,
                    'payment_method' => $person['payment']['method'] ?? 'bank',
                    'bank_account' => $person['payment']['bank_account'] ?? null,
                    'mobile_money_operator' => $person['payment']['operator'] ?? null,
                    'mobile_money_number' => $person['payment']['number'] ?? null,
                    'date_of_birth' => Carbon::parse($person['hired_at'])->subYears(28)->toDateString(),
                    'metadata' => [
                        'demo_fixture' => true,
                        'gender' => in_array($person['first_name'], ['Amina', 'Sarah'], true) ? 'F' : 'M',
                    ],
                    'is_active' => true,
                ],
            );

            $structure = EmployeeSalaryStructure::withTrashed()->updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'name' => 'Structure démo RDC 2026',
                ],
                [
                    'base_salary' => $person['base_salary'],
                    'currency' => $person['currency'] ?? 'CDF',
                    'effective_from' => '2025-01-01',
                    'effective_to' => null,
                    'status' => EmployeeSalaryStructure::STATUS_ACTIVE,
                    'metadata' => ['demo_fixture' => true],
                ],
            );

            if ($structure->trashed()) {
                $structure->restore();
            }

            $structure->lines()->delete();
            foreach ($person['lines'] as $line) {
                $structure->lines()->create([
                    'salary_component_id' => $components[$line['code']]->id,
                    'amount_override' => $line['amount_override'] ?? null,
                    'rate_override' => $line['rate_override'] ?? null,
                    'sequence' => $line['sequence'],
                    'is_active' => true,
                ]);
            }

            EmployeeDependent::query()->where('employee_id', $employee->id)->delete();
            foreach ($person['dependents'] ?? [] as $dependent) {
                EmployeeDependent::query()->create($dependent + [
                    'company_id' => $company->id,
                    'employee_id' => $employee->id,
                    'last_name' => $person['last_name'],
                    'is_tax_dependent' => true,
                ]);
            }

            $employees->push($employee);
        }

        return $employees;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     */
    private function seedPayrolls($employees): void
    {
        $periods = [
            now()->subMonthsNoOverflow(3)->format('Y-m'),
            now()->subMonthsNoOverflow(2)->format('Y-m'),
            now()->subMonthNoOverflow()->format('Y-m'),
        ];
        $payrolls = app(PayrollService::class);

        foreach ($employees as $employee) {
            foreach ($periods as $period) {
                $existing = Payroll::query()
                    ->where('employee_id', $employee->id)
                    ->where('period', $period)
                    ->first();

                if ($existing !== null && in_array($existing->status, [
                    Payroll::STATUS_VALIDATED,
                    Payroll::STATUS_PAID,
                ], true)) {
                    continue;
                }

                $payroll = $existing?->status === Payroll::STATUS_COMPUTED
                    ? $existing
                    : $payrolls->generate($employee, $period);

                if ($payroll->status !== Payroll::STATUS_VALIDATED) {
                    $payrolls->updateStatus($payroll, Payroll::STATUS_VALIDATED);
                }
            }
        }
    }

    /**
     * Taux USD→CDF propres à la société démo (1er de chaque mois), indispensables
     * à la paie du contrat en USD. Valeurs indicatives, source « DEMO ».
     */
    private function seedExchangeRates(Company $company): void
    {
        $rates = [3 => 2_830.0, 2 => 2_845.0, 1 => 2_860.0, 0 => 2_870.0];
        foreach ($rates as $monthsAgo => $rate) {
            ExchangeRate::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'base_currency' => 'USD',
                    'quote_currency' => 'CDF',
                    'rate_date' => now()->subMonthsNoOverflow($monthsAgo)->startOfMonth()->toDateString(),
                ],
                ['rate' => $rate, 'source' => 'DEMO'],
            );
        }
    }

    /**
     * Congés RDC : congé annuel de 12 jours ouvrables (1 jour par mois de service),
     * majoré d'un jour par tranche de 5 ans d'ancienneté — [À VALIDER] Code du travail
     * art. 141. Report de l'année précédente et congés déjà pris pour que le bulletin
     * et le décompte final affichent des soldes réalistes.
     *
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     */
    private function seedLeave(Company $company, $employees): void
    {
        $types = [
            ['code' => 'CONGE_ANNUEL', 'name' => 'Congé annuel', 'accrual_rate' => 1.0, 'carry' => true, 'encash' => true],
            ['code' => 'CONGE_CIRCONSTANCE', 'name' => 'Congé de circonstance', 'accrual_rate' => null, 'carry' => false, 'encash' => false],
            ['code' => 'CONGE_MALADIE', 'name' => 'Congé maladie', 'accrual_rate' => null, 'carry' => false, 'encash' => false],
        ];
        $leaveTypes = [];
        foreach ($types as $type) {
            $leaveTypes[$type['code']] = LeaveType::query()->updateOrCreate(
                ['company_id' => $company->id, 'code' => $type['code']],
                [
                    'name' => $type['name'],
                    'description' => 'Type de congé de la démo RDC.',
                    'enable_automatic_accrual' => $type['accrual_rate'] !== null,
                    'accrual_frequency' => $type['accrual_rate'] !== null ? 'monthly' : null,
                    'accrual_rate' => $type['accrual_rate'],
                    'allow_carry_forward' => $type['carry'],
                    'max_carry_forward_days' => $type['carry'] ? 12 : null,
                    'allow_encashment' => $type['encash'],
                    'is_active' => true,
                ],
            );
        }

        // Report N-1 et jours déjà pris par matricule.
        $profiles = [
            'CD-EMP-001' => ['carried' => 3, 'taken' => 6],
            'CD-EMP-002' => ['carried' => 0, 'taken' => 4],
            'CD-EMP-003' => ['carried' => 2, 'taken' => 0],
            'CD-EMP-004' => ['carried' => 0, 'taken' => 2],
            'CD-EMP-005' => ['carried' => 5, 'taken' => 10],
            'CD-EMP-006' => ['carried' => 0, 'taken' => 5],
        ];
        $year = now()->year;
        // Congés pris avant la fenêtre des bulletins démo pour ne pas modifier la paie.
        $leaveStart = now()->subMonthsNoOverflow(6)->startOfMonth()->addDays(6);

        foreach ($employees as $employee) {
            $profile = $profiles[$employee->matricule] ?? ['carried' => 0, 'taken' => 0];
            $seniorityYears = $employee->hired_at ? (int) floor($employee->hired_at->diffInYears(now())) : 0;

            LeaveBalance::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveTypes['CONGE_ANNUEL']->id,
                    'year' => $year,
                ],
                [
                    'entitled' => 12 + intdiv($seniorityYears, 5),
                    'carried_forward' => $profile['carried'],
                    'additional' => 0,
                ],
            );

            LeaveRequest::query()
                ->where('company_id', $company->id)
                ->where('employee_id', $employee->id)
                ->where('reason', 'Démo RDC : congé annuel')
                ->delete();
            if ($profile['taken'] > 0) {
                $start = $leaveStart->copy();
                $end = $start->copy();
                for ($days = 1; $days < $profile['taken']; ) {
                    $end->addDay();
                    if (! $end->isSunday()) {
                        $days++;
                    }
                }
                LeaveRequest::query()->create([
                    'company_id' => $company->id,
                    'employee_id' => $employee->id,
                    'leave_type' => 'CONGE_ANNUEL',
                    'duration_kind' => 'full',
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'total_days' => $profile['taken'],
                    'status' => 'approved',
                    'reason' => 'Démo RDC : congé annuel',
                    'manager_name' => 'Grace Ilunga',
                    'reviewed_at' => $start->copy()->subWeeks(2),
                ]);
            }
        }
    }

    private function ensureActiveSubscription(Company $company): void
    {
        $plan = SubscriptionPlan::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('code', 'premium')
                    ->orWhere('code', 'business')
                    ->orWhereRaw('LOWER(name) like ?', ['%business%'])
                    ->orWhereRaw('LOWER(name) like ?', ['%premium%']);
            })
            ->orderBy('sort_order')
            ->first()
            ?? SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->first();

        if ($plan === null) {
            return;
        }

        $startsAt = now()->startOfMonth()->toDateString();
        $endsAt = now()->addYear()->toDateString();

        Subscription::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'status' => Subscription::STATUS_ACTIVE,
            ],
            [
                'subscription_plan_id' => $plan->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'cancelled_at' => null,
            ],
        );

        Invoice::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'invoice_number' => 'DEMO-CD-'.now()->format('Ym').'-001',
            ],
            [
                'plan_code' => $plan->code,
                'status' => Invoice::STATUS_PAID,
                'currency' => 'USD',
                'amount' => 100,
                'amount_paid' => 100,
                'period_start' => $startsAt,
                'period_end' => now()->endOfMonth()->toDateString(),
                'issue_date' => now()->toDateString(),
                'due_date' => now()->toDateString(),
                'paid_at' => now()->toDateString(),
                'description' => 'Abonnement démo RDC',
            ],
        );
    }
}
