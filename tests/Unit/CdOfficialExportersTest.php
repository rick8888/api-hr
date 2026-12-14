<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Services\Compliance\Exports\CdCnssDmfpExporter;
use App\Application\Services\Compliance\Exports\CdDgiIprExporter;
use App\Application\Services\Compliance\Exports\DeclarationExportDataset;
use App\Engines\Exceptions\PayrollException;
use PHPUnit\Framework\TestCase;

final class CdOfficialExportersTest extends TestCase
{
    public function test_dmfp_generates_twelve_column_csv(): void
    {
        $export = (new CdCnssDmfpExporter())->export($this->cnssDataset());

        $this->assertSame('DMFP_AB123456789_209901.csv', $export['filename']);
        $this->assertStringContainsString('text/csv', $export['mime']);
        $this->assertFalse($export['meta']['certified']);
        $this->assertSame(1, $export['meta']['employee_count']);
        $this->assertSame(450.0, $export['meta']['total_cotise']);

        $lines = preg_split("/\r\n|\n|\r/", trim($export['content'])) ?: [];
        $this->assertGreaterThanOrEqual(2, count($lines));
        $headers = str_getcsv(ltrim($lines[0], "\xEF\xBB\xBF"), ';');
        $this->assertSame(CdCnssDmfpExporter::HEADERS, $headers);
        $this->assertCount(12, $headers);

        $row = str_getcsv($lines[1], ';');
        $this->assertSame('98765432101', $row[0]);
        $this->assertSame('Mukendi', $row[1]);
        $this->assertSame('Jean', $row[3]);
        $this->assertSame('26', $row[6]);
        $this->assertSame('2500.00', $row[9]);
        $this->assertSame('450.00', $row[10]);
    }

    public function test_dmfp_requires_eleven_char_affiliation(): void
    {
        $this->expectException(PayrollException::class);
        $this->expectExceptionMessage('11 caractères');
        (new CdCnssDmfpExporter())->export($this->cnssDataset(affiliation: '1234567'));
    }

    public function test_ipr_annex_csv(): void
    {
        $export = (new CdDgiIprExporter())->export($this->iprDataset());

        $this->assertSame('IRPP_IPR_A1234567L_209901.csv', $export['filename']);
        $this->assertSame(180.5, $export['meta']['total_ipr']);

        $lines = preg_split("/\r\n|\n|\r/", trim($export['content'])) ?: [];
        $headers = str_getcsv(ltrim($lines[0], "\xEF\xBB\xBF"), ';');
        $this->assertSame(CdDgiIprExporter::HEADERS, $headers);
        $row = str_getcsv($lines[1], ';');
        $this->assertSame('A1234567L', $row[0]);
        $this->assertSame('209901', $row[1]);
        $this->assertSame('180.50', $row[7]);
    }

    public function test_ipr_requires_company_tax_id(): void
    {
        $this->expectException(PayrollException::class);
        $this->expectExceptionMessage('NIF');
        (new CdDgiIprExporter())->export($this->iprDataset(taxId: ''));
    }

    /**
     * @param  list<array<string, mixed>>|null  $employees
     */
    private function cnssDataset(?array $employees = null, string $affiliation = 'AB123456789'): DeclarationExportDataset
    {
        return new DeclarationExportDataset(
            company: [
                'id' => 1,
                'name' => 'Kinshasa Co',
                'legal_name' => 'Kinshasa Co SARL',
                'tax_id' => 'A1234567L',
                'registration_number' => 'RCCM-1',
                'currency' => 'CDF',
                'country_code' => 'CD',
                'country_name' => 'RDC',
                'cnss_affiliation_number' => $affiliation,
                'cnss_city_code' => '',
                'address' => 'Gombe',
                'email' => 'paie@kin.cd',
            ],
            obligation: [
                'id' => 20,
                'code' => 'CNSS_RDC_DECL',
                'name' => 'Déclaration CNSS RDC',
                'type' => 'social',
                'authority' => 'CNSS',
                'frequency' => 'monthly',
            ],
            reportRow: [],
            duePeriod: '2099-02',
            referencePeriodLabel: 'janvier 2099',
            referenceStart: '2099-01-01',
            referenceEnd: '2099-01-31',
            linkedCodes: ['CNSS_RDC'],
            employees: $employees ?? [[
                'employee_id' => 1,
                'matricule' => 'E-01',
                'first_name' => 'Jean',
                'last_name' => 'Mukendi',
                'national_id' => 'ID1',
                'social_security_number' => '98765432101',
                'date_of_birth' => '01/01/1990',
                'gender' => 'M',
                'payroll_period' => '2099-01',
                'payroll_status' => 'validated',
                'currency' => 'CDF',
                'gross' => 2500.0,
                'taxable' => 2300.0,
                'net' => 2000.0,
                'payable_days' => 26,
                'declared_days' => 26,
                'capped_gross' => 2500.0,
                'situation_code' => '  ',
                'hired_at' => '2090-01-01',
                'terminated_at' => null,
                'contributions' => [
                    'CNSS_RDC' => ['employee' => 125.0, 'employer' => 325.0],
                ],
                'employee_total' => 125.0,
                'employer_total' => 325.0,
            ]],
            warnings: [],
            isComplete: true,
        );
    }

    private function iprDataset(string $taxId = 'A1234567L'): DeclarationExportDataset
    {
        return new DeclarationExportDataset(
            company: [
                'id' => 1,
                'name' => 'Kinshasa Co',
                'legal_name' => 'Kinshasa Co SARL',
                'tax_id' => $taxId,
                'registration_number' => 'RCCM-1',
                'currency' => 'CDF',
                'country_code' => 'CD',
                'country_name' => 'RDC',
                'cnss_affiliation_number' => 'AB123456789',
                'cnss_city_code' => '',
                'address' => 'Gombe',
                'email' => 'paie@kin.cd',
            ],
            obligation: [
                'id' => 21,
                'code' => 'IPR_DECL',
                'name' => 'Déclaration IPR',
                'type' => 'fiscal',
                'authority' => 'DGI',
                'frequency' => 'monthly',
            ],
            reportRow: [],
            duePeriod: '2099-02',
            referencePeriodLabel: 'janvier 2099',
            referenceStart: '2099-01-01',
            referenceEnd: '2099-01-31',
            linkedCodes: ['IPR'],
            employees: [[
                'employee_id' => 1,
                'matricule' => 'E-01',
                'first_name' => 'Jean',
                'last_name' => 'Mukendi',
                'national_id' => 'ID1',
                'social_security_number' => '98765432101',
                'date_of_birth' => '01/01/1990',
                'gender' => 'M',
                'payroll_period' => '2099-01',
                'payroll_status' => 'validated',
                'currency' => 'CDF',
                'gross' => 2500.0,
                'taxable' => 2300.0,
                'net' => 2000.0,
                'payable_days' => 26,
                'declared_days' => 26,
                'capped_gross' => 2500.0,
                'situation_code' => '  ',
                'hired_at' => '2090-01-01',
                'terminated_at' => null,
                'contributions' => [
                    'IPR' => ['employee' => 180.5, 'employer' => 0.0],
                ],
                'employee_total' => 180.5,
                'employer_total' => 0.0,
            ]],
            warnings: [],
            isComplete: true,
        );
    }
}
