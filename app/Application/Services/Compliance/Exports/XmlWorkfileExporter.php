<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use Carbon\Carbon;
use DOMDocument;

/** Workfile XML générique multi-pays (audit / interop). */
final class XmlWorkfileExporter
{
    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    public function export(DeclarationExportDataset $dataset): array
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElement('ComplianceDeclarationExport');
        $root->setAttribute('version', '1.0');
        $root->setAttribute('generatedAt', Carbon::now()->toIso8601String());
        $dom->appendChild($root);

        $company = $dom->createElement('Company');
        foreach ([
            'id', 'name', 'legal_name', 'tax_id', 'registration_number', 'currency',
            'country_code', 'cnss_affiliation_number', 'cnss_city_code',
        ] as $key) {
            $company->appendChild($dom->createElement($this->tag($key), (string) ($dataset->company[$key] ?? '')));
        }
        $root->appendChild($company);

        $obligation = $dom->createElement('Obligation');
        foreach (['id', 'code', 'name', 'type', 'authority', 'frequency'] as $key) {
            $obligation->appendChild($dom->createElement($this->tag($key), (string) ($dataset->obligation[$key] ?? '')));
        }
        $root->appendChild($obligation);

        $period = $dom->createElement('Period');
        $period->appendChild($dom->createElement('DuePeriod', $dataset->duePeriod));
        $period->appendChild($dom->createElement('ReferenceStart', $dataset->referenceStart));
        $period->appendChild($dom->createElement('ReferenceEnd', $dataset->referenceEnd));
        $period->appendChild($dom->createElement('ReferenceLabel', $dataset->referencePeriodLabel));
        $root->appendChild($period);

        $employees = $dom->createElement('Employees');
        foreach ($dataset->employees as $employee) {
            $node = $dom->createElement('Employee');
            foreach ([
                'employee_id', 'matricule', 'last_name', 'first_name', 'national_id',
                'social_security_number', 'payroll_period', 'payroll_status', 'currency',
                'gross', 'taxable', 'net', 'declared_days', 'capped_gross', 'situation_code',
                'employee_total', 'employer_total',
            ] as $key) {
                $node->appendChild($dom->createElement($this->tag($key), (string) ($employee[$key] ?? '')));
            }
            $contribs = $dom->createElement('Contributions');
            foreach ($employee['contributions'] as $code => $amounts) {
                $c = $dom->createElement('Contribution');
                $c->setAttribute('code', (string) $code);
                $c->setAttribute('employee', number_format((float) $amounts['employee'], 2, '.', ''));
                $c->setAttribute('employer', number_format((float) $amounts['employer'], 2, '.', ''));
                $contribs->appendChild($c);
            }
            $node->appendChild($contribs);
            $employees->appendChild($node);
        }
        $root->appendChild($employees);

        if ($dataset->warnings !== []) {
            $warnings = $dom->createElement('Warnings');
            foreach ($dataset->warnings as $warning) {
                $warnings->appendChild($dom->createElement('Warning', $warning));
            }
            $root->appendChild($warnings);
        }

        $country = $dataset->countryCode();
        $code = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $dataset->obligation['code']) ?: 'obligation';

        return [
            'filename' => sprintf('export-declaration-%s-%s-%s.xml', $country, $code, $dataset->duePeriod),
            'mime' => 'application/xml; charset=UTF-8',
            'content' => $dom->saveXML() ?: '',
            'meta' => [
                'format' => 'xml',
                'employee_count' => $dataset->employeeCount(),
                'notice' => 'Workfile XML BravoRH (interop / audit), pas un fichier téléprocédure organisme.',
            ],
        ];
    }

    private function tag(string $key): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $key)));
    }
}
