<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Services\Compliance\Exports\DeclarationExportDataset;
use App\Application\Services\Compliance\Exports\MaCnssBdsExporter;
use App\Engines\Exceptions\PayrollException;
use PHPUnit\Framework\TestCase;

final class MaCnssBdsExporterTest extends TestCase
{
    public function test_generates_fixed_width_dsc_file(): void
    {
        $dataset = $this->dataset([
            [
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
                'contributions' => [
                    'CNSS' => ['employee' => 100.0, 'employer' => 200.0],
                    'AMO' => ['employee' => 50.0, 'employer' => 50.0],
                ],
                'employee_total' => 150.0,
                'employer_total' => 250.0,
            ],
        ]);

        $export = (new MaCnssBdsExporter())->export($dataset);

        $this->assertSame('DSC_1234567_012099.txt', $export['filename']);
        $this->assertStringContainsString('text/plain', $export['mime']);

        $lines = array_values(array_filter(
            preg_split("/\r\n/", $export['content']) ?: [],
            static fn (string $line): bool => $line !== '',
        ));
        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertSame(260, strlen($line), 'Chaque ligne BDS doit faire 260 caractères.');
        }
        $this->assertStringStartsWith('B00', $lines[0]);
        $this->assertStringStartsWith('B01', $lines[1]);
        $this->assertStringStartsWith('B03', $lines[2]);
        $this->assertStringStartsWith('B04', $lines[3]);
        $this->assertStringStartsWith('B05', $lines[4]);
        $this->assertStringStartsWith('B06', $lines[5]);
        $this->assertFalse($export['meta']['certified']);
    }

    public function test_requires_affiliation_number(): void
    {
        $dataset = $this->dataset([], affiliation: '');

        $this->expectException(PayrollException::class);
        $this->expectExceptionMessage('cnss_affiliation_number');
        (new MaCnssBdsExporter())->export($dataset);
    }

    /**
     * @param  list<array<string, mixed>>  $employees
     */
    private function dataset(array $employees, string $affiliation = '1234567'): DeclarationExportDataset
    {
        return new DeclarationExportDataset(
            company: [
                'id' => 1,
                'name' => 'Acme MA',
                'legal_name' => 'Acme Maroc SARL',
                'tax_id' => '001234567000012',
                'registration_number' => 'IF123',
                'currency' => 'MAD',
                'country_code' => 'MA',
                'country_name' => 'Maroc',
                'cnss_affiliation_number' => $affiliation,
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
            reportRow: [
                'due_date' => '2099-02-15',
                'is_complete' => true,
            ],
            duePeriod: '2099-02',
            referencePeriodLabel: 'janvier 2099',
            referenceStart: '2099-01-01',
            referenceEnd: '2099-01-31',
            linkedCodes: ['CNSS', 'AMO'],
            employees: $employees,
            warnings: [],
            isComplete: true,
        );
    }
}
