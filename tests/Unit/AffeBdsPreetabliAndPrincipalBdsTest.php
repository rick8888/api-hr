<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Services\Compliance\Exports\AffeBdsPreetabliParser;
use App\Application\Services\Compliance\Exports\DeclarationExportDataset;
use App\Application\Services\Compliance\Exports\MaCnssBdsExporter;
use PHPUnit\Framework\TestCase;

final class AffeBdsPreetabliAndPrincipalBdsTest extends TestCase
{
    public function test_parser_reads_synthesized_affe_bds(): void
    {
        $parser = new AffeBdsPreetabliParser();
        $content = $parser->synthesize('1234567', '012099', [
            ['cnss' => '123456789', 'last_name' => 'Exemple', 'first_name' => 'Amine', 'national_id' => 'AA123456'],
            ['cnss' => '987654321', 'last_name' => 'Sortie', 'first_name' => 'Sam', 'national_id' => 'BB999999'],
        ]);

        $preetabli = $parser->parse($content, 'AFFEBDS_1234567_012099.txt', '1234567', '012099');

        $this->assertSame('1234567', $preetabli->affiliation);
        $this->assertSame('012099', $preetabli->periodToken);
        $this->assertSame(2, $preetabli->count());
        $this->assertSame(['123456789', '987654321'], $preetabli->cnssNumbers());
    }

    public function test_principal_bds_uses_b02_and_marks_missing_as_sortie(): void
    {
        $parser = new AffeBdsPreetabliParser();
        $content = $parser->synthesize('1234567', '012099', [
            ['cnss' => '123456789', 'last_name' => 'Exemple', 'first_name' => 'Amine'],
            ['cnss' => '987654321', 'last_name' => 'Absent', 'first_name' => 'Paie'],
        ]);
        $preetabli = $parser->parse($content, 'AFFEBDS_1234567_012099.txt');

        $dataset = new DeclarationExportDataset(
            company: [
                'id' => 1,
                'name' => 'Acme MA',
                'legal_name' => 'Acme Maroc SARL',
                'tax_id' => '001234567000012',
                'registration_number' => 'IF123',
                'currency' => 'MAD',
                'country_code' => 'MA',
                'country_name' => 'Maroc',
                'cnss_affiliation_number' => '1234567',
                'cnss_city_code' => '01',
                'address' => 'Casablanca',
                'email' => 'paie@acme.ma',
            ],
            obligation: [
                'id' => 10,
                'code' => 'CNSS_DECL',
                'name' => 'Déclaration CNSS',
                'type' => 'social',
                'authority' => 'CNSS',
                'frequency' => 'monthly',
            ],
            reportRow: ['due_date' => '2099-02-15', 'is_complete' => true],
            duePeriod: '2099-02',
            referencePeriodLabel: 'janvier 2099',
            referenceStart: '2099-01-01',
            referenceEnd: '2099-01-31',
            linkedCodes: ['CNSS', 'AMO'],
            employees: [[
                'employee_id' => 1,
                'matricule' => 'E001',
                'first_name' => 'Amine',
                'last_name' => 'Exemple',
                'national_id' => 'AA123456',
                'social_security_number' => '123456789',
                'payroll_period' => '2099-01',
                'payroll_status' => 'validated',
                'currency' => 'MAD',
                'gross' => 4500.5,
                'taxable' => 4000.0,
                'net' => 3500.0,
                'payable_days' => 26,
                'declared_days' => 26,
                'capped_gross' => 4500.5,
                'situation_code' => '  ',
                'hired_at' => '2098-01-01',
                'terminated_at' => null,
                'contributions' => ['CNSS' => ['employee' => 100.0, 'employer' => 200.0]],
                'employee_total' => 100.0,
                'employer_total' => 200.0,
            ], [
                'employee_id' => 2,
                'matricule' => 'E002',
                'first_name' => 'Nouveau',
                'last_name' => 'Entrant',
                'national_id' => 'CC111111',
                'social_security_number' => '111222333',
                'payroll_period' => '2099-01',
                'payroll_status' => 'validated',
                'currency' => 'MAD',
                'gross' => 3000.0,
                'taxable' => 2800.0,
                'net' => 2500.0,
                'payable_days' => 20,
                'declared_days' => 20,
                'capped_gross' => 3000.0,
                'situation_code' => '  ',
                'hired_at' => '2099-01-05',
                'terminated_at' => null,
                'contributions' => ['CNSS' => ['employee' => 80.0, 'employer' => 160.0]],
                'employee_total' => 80.0,
                'employer_total' => 160.0,
            ]],
            warnings: [],
            isComplete: true,
        );

        $export = (new MaCnssBdsExporter())->export($dataset, $preetabli);
        $this->assertSame('DS_1234567_012099.txt', $export['filename']);
        $this->assertSame('DS_principal', $export['meta']['variant']);
        $this->assertSame(1, $export['meta']['sortie_count']);
        $this->assertSame(1, $export['meta']['entrant_count']);
        $this->assertSame(1, $export['meta']['matched_count']);

        $lines = array_values(array_filter(
            preg_split("/\r\n/", $export['content']) ?: [],
            static fn (string $line): bool => $line !== '',
        ));
        $types = array_map(static fn (string $line): string => substr($line, 0, 3), $lines);
        $this->assertContains('B02', $types);
        $this->assertContains('B04', $types);
        $this->assertSame(2, count(array_filter($types, static fn ($t) => $t === 'B02')));
        $this->assertSame(1, count(array_filter($types, static fn ($t) => $t === 'B04')));
    }
}
