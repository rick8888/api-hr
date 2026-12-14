<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;

/**
 * Export DMFP CNSS RDC (e-declaration.cnss.cd).
 *
 * Fichier CSV 12 colonnes prêt à charger sur le portail de télédéclaration.
 * Les en-têtes suivent le modèle Feuille de paie (guide employeur CNSS RDC) :
 * immatriculation, identité, jours/heures, brut imposable, montant cotisé.
 *
 * @see https://edeclaration.cnss.cd/guide/guide_employeur.pdf
 */
final class CdCnssDmfpExporter
{
    public const FORMAT_ID = 'cd_cnss_dmfp';

    /** @var list<string> */
    public const HEADERS = [
        'Numero_Immatriculation',
        'Nom',
        'Postnom',
        'Prenom',
        'Date_Naissance',
        'Sexe',
        'Nombre_Jours',
        'Nombre_Heures',
        'Salaire_Base',
        'Montant_Brut_Imposable',
        'Montant_Cotise',
        'Matricule_Interne',
    ];

    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    public function export(DeclarationExportDataset $dataset): array
    {
        $affiliation = preg_replace('/\s+/', '', (string) ($dataset->company['cnss_affiliation_number'] ?? '')) ?? '';
        if (strlen($affiliation) !== 11) {
            throw new PayrollException(
                'Export DMFP impossible : renseignez company.settings.cnss_affiliation_number (11 caractères CNSS RDC).'
            );
        }

        if ($dataset->employees === []) {
            throw new PayrollException(
                'Export DMFP impossible : aucun salarié avec cotisation CNSS_RDC sur la période.'
            );
        }

        $handle = fopen('php://temp', 'r+');
        // Portail CNSS : souvent Latin-1 / sans BOM ; on reste UTF-8 avec BOM pour Excel local.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADERS, ';');

        $totalCotise = 0.0;
        $totalBrut = 0.0;
        $exported = 0;

        foreach ($dataset->employees as $employee) {
            $ssn = preg_replace('/\s+/', '', (string) ($employee['social_security_number'] ?? '')) ?? '';
            $employeePart = (float) ($employee['contributions']['CNSS_RDC']['employee'] ?? 0);
            $employerPart = (float) ($employee['contributions']['CNSS_RDC']['employer'] ?? 0);
            $cotise = round($employeePart + $employerPart, 2);
            if ($cotise <= 0.0 && $employeePart <= 0.0 && $employerPart <= 0.0) {
                // Fallback si agrégat total déjà filtré sur l'obligation.
                $cotise = round(
                    (float) ($employee['employee_total'] ?? 0) + (float) ($employee['employer_total'] ?? 0),
                    2
                );
            }

            $brut = round((float) ($employee['gross'] ?? 0), 2);
            $days = (int) ($employee['declared_days'] ?? 0);
            $nameParts = $this->splitNames(
                (string) ($employee['last_name'] ?? ''),
                (string) ($employee['first_name'] ?? ''),
            );

            fputcsv($handle, [
                $ssn,
                $nameParts['nom'],
                $nameParts['postnom'],
                $nameParts['prenom'],
                (string) ($employee['date_of_birth'] ?? ''),
                (string) ($employee['gender'] ?? ''),
                (string) $days,
                '', // heures : laisser vide si jours renseignés (règle CNSS)
                number_format($brut, 2, '.', ''),
                number_format($brut, 2, '.', ''),
                number_format($cotise, 2, '.', ''),
                (string) ($employee['matricule'] ?? ''),
            ], ';');

            $totalCotise += $cotise;
            $totalBrut += $brut;
            $exported++;
        }

        rewind($handle);
        $content = stream_get_contents($handle) ?: '';
        fclose($handle);

        $periodToken = Carbon::parse($dataset->referenceStart)->format('Ym');

        return [
            'filename' => sprintf('DMFP_%s_%s.csv', $affiliation, $periodToken),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
            'meta' => [
                'format' => self::FORMAT_ID,
                'employee_count' => $exported,
                'affiliation' => $affiliation,
                'total_brut' => round($totalBrut, 2),
                'total_cotise' => round($totalCotise, 2),
                'certified' => false,
                'portal' => 'https://edeclaration.cnss.cd/',
                'notice' => 'DMFP CNSS RDC (CSV 12 colonnes). À charger sur e-declaration.cnss.cd — vérifier les en-têtes contre le modèle officiel du portail avant dépôt.',
            ],
        ];
    }

    /**
     * @return array{nom: string, postnom: string, prenom: string}
     */
    private function splitNames(string $lastName, string $firstName): array
    {
        $lastParts = preg_split('/\s+/', trim($lastName)) ?: [];
        $nom = (string) ($lastParts[0] ?? '');
        $postnom = count($lastParts) > 1
            ? trim(implode(' ', array_slice($lastParts, 1)))
            : '';

        return [
            'nom' => $nom,
            'postnom' => $postnom,
            'prenom' => trim($firstName),
        ];
    }
}
