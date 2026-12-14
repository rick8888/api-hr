<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use Carbon\Carbon;
use DOMDocument;

/**
 * Export XML retenue à la source IR (Maroc / DGI) — schéma BravoRH v1.
 * Destiné à préparer Simpl-IR / téléprocédure ; à mapper au XSD officiel DGI si fourni.
 */
final class MaDgiIrXmlExporter
{
    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    public function export(DeclarationExportDataset $dataset): array
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElement('DeclarationIR');
        $root->setAttribute('version', 'bravorh-1.0');
        $root->setAttribute('generatedAt', Carbon::now()->toIso8601String());
        $dom->appendChild($root);

        $employeur = $dom->createElement('Employeur');
        $employeur->appendChild($dom->createElement('RaisonSociale', (string) ($dataset->company['legal_name'] ?: $dataset->company['name'])));
        $employeur->appendChild($dom->createElement('ICE', (string) ($dataset->company['tax_id'] ?? '')));
        $employeur->appendChild($dom->createElement('IdentifiantFiscal', (string) ($dataset->company['registration_number'] ?? '')));
        $employeur->appendChild($dom->createElement('Adresse', (string) ($dataset->company['address'] ?? '')));
        $root->appendChild($employeur);

        $periode = $dom->createElement('Periode');
        $periode->appendChild($dom->createElement('Echeance', $dataset->duePeriod));
        $periode->appendChild($dom->createElement('ReferenceDebut', $dataset->referenceStart));
        $periode->appendChild($dom->createElement('ReferenceFin', $dataset->referenceEnd));
        $periode->appendChild($dom->createElement('Libelle', $dataset->referencePeriodLabel));
        $root->appendChild($periode);

        $salaries = $dom->createElement('Salaries');
        $totalIr = 0.0;
        $totalTaxable = 0.0;

        foreach ($dataset->employees as $employee) {
            $irEmployee = (float) ($employee['contributions']['IR']['employee'] ?? $employee['employee_total'] ?? 0);
            $totalIr += $irEmployee;
            $totalTaxable += (float) $employee['taxable'];

            $node = $dom->createElement('Salarie');
            $node->appendChild($dom->createElement('Matricule', $employee['matricule']));
            $node->appendChild($dom->createElement('CIN', $employee['national_id']));
            $node->appendChild($dom->createElement('Nom', $employee['last_name']));
            $node->appendChild($dom->createElement('Prenom', $employee['first_name']));
            $node->appendChild($dom->createElement('PeriodePaie', $employee['payroll_period']));
            $node->appendChild($dom->createElement('BaseImposable', number_format((float) $employee['taxable'], 2, '.', '')));
            $node->appendChild($dom->createElement('IRRetenu', number_format($irEmployee, 2, '.', '')));
            $node->appendChild($dom->createElement('Brut', number_format((float) $employee['gross'], 2, '.', '')));
            $node->appendChild($dom->createElement('Net', number_format((float) $employee['net'], 2, '.', '')));
            $salaries->appendChild($node);
        }
        $root->appendChild($salaries);

        $totaux = $dom->createElement('Totaux');
        $totaux->appendChild($dom->createElement('NombreSalaries', (string) $dataset->employeeCount()));
        $totaux->appendChild($dom->createElement('TotalBaseImposable', number_format($totalTaxable, 2, '.', '')));
        $totaux->appendChild($dom->createElement('TotalIRRetenu', number_format($totalIr, 2, '.', '')));
        $root->appendChild($totaux);

        $safeAff = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($dataset->company['tax_id'] ?: $dataset->company['name'])) ?: 'employeur';
        $periodToken = Carbon::parse($dataset->referenceStart)->format('Ym');

        return [
            'filename' => sprintf('IR_RAS_%s_%s.xml', $safeAff, $periodToken),
            'mime' => 'application/xml; charset=UTF-8',
            'content' => $dom->saveXML() ?: '',
            'meta' => [
                'format' => 'ma_dgi_ir',
                'employee_count' => $dataset->employeeCount(),
                'total_ir' => round($totalIr, 2),
                'certified' => false,
                'notice' => 'XML IR BravoRH v1 (retenue à la source). À mapper sur le XSD Simpl-IR / DGI officiel avant téléprocédure.',
            ],
        ];
    }
}
