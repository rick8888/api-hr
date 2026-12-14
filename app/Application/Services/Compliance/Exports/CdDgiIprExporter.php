<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;

/**
 * Annexe IPR / IRPP (retenue à la source) — DGI RDC.
 *
 * CSV nominatif compatible préparatoire i-impôts / desec.dgi.cd
 * (famille IRPPDR1 / déclaration mensuelle des rémunérations).
 */
final class CdDgiIprExporter
{
    public const FORMAT_ID = 'cd_dgi_ipr';

    /** @var list<string> */
    public const HEADERS = [
        'NIF_Employeur',
        'Periode',
        'Matricule',
        'Nom',
        'Prenom',
        'Identifiant_Fiscal_Salarie',
        'Base_Imposable',
        'IPR_Retenu',
        'Brut',
        'Net',
        'Devise',
    ];

    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    public function export(DeclarationExportDataset $dataset): array
    {
        $nif = trim((string) ($dataset->company['tax_id'] ?? ''));
        if ($nif === '') {
            throw new PayrollException(
                'Export IPR impossible : renseignez le NIF / identifiant fiscal de l’entreprise (tax_id).'
            );
        }

        if ($dataset->employees === []) {
            throw new PayrollException(
                'Export IPR impossible : aucun salarié avec retenue IPR sur la période.'
            );
        }

        $periodToken = Carbon::parse($dataset->referenceStart)->format('Ym');
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADERS, ';');

        $totalIpr = 0.0;
        $totalTaxable = 0.0;
        $exported = 0;

        foreach ($dataset->employees as $employee) {
            $ipr = (float) ($employee['contributions']['IPR']['employee'] ?? $employee['employee_total'] ?? 0);
            $taxable = (float) ($employee['taxable'] ?? 0);

            fputcsv($handle, [
                $nif,
                $periodToken,
                (string) ($employee['matricule'] ?? ''),
                (string) ($employee['last_name'] ?? ''),
                (string) ($employee['first_name'] ?? ''),
                (string) ($employee['national_id'] ?? ''),
                number_format($taxable, 2, '.', ''),
                number_format($ipr, 2, '.', ''),
                number_format((float) ($employee['gross'] ?? 0), 2, '.', ''),
                number_format((float) ($employee['net'] ?? 0), 2, '.', ''),
                (string) ($employee['currency'] ?: ($dataset->company['currency'] ?? 'CDF')),
            ], ';');

            $totalIpr += $ipr;
            $totalTaxable += $taxable;
            $exported++;
        }

        rewind($handle);
        $content = stream_get_contents($handle) ?: '';
        fclose($handle);

        $safeNif = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nif) ?: 'employeur';

        return [
            'filename' => sprintf('IRPP_IPR_%s_%s.csv', $safeNif, $periodToken),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
            'meta' => [
                'format' => self::FORMAT_ID,
                'employee_count' => $exported,
                'total_ipr' => round($totalIpr, 2),
                'total_taxable' => round($totalTaxable, 2),
                'certified' => false,
                'portal' => 'https://desec.dgi.cd/',
                'notice' => 'Annexe IPR BravoRH (CSV). À rapprocher du modèle IRPPDR1 / déclaration mensuelle DGI avant téléversement sur i-impôts / desec.dgi.cd.',
            ],
        ];
    }
}
