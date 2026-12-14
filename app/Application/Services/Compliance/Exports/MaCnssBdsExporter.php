<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;

/**
 * Générateur BDS CNSS / DAMANCOM (fichier texte largeur fixe 260).
 *
 * - Sans préétabli : DSC_ (entrants B04 uniquement)
 * - Avec préétabli AFFEBDS : DS_ principal (B02 + entrants B04)
 */
final class MaCnssBdsExporter
{
    public const LINE_LENGTH = 260;

    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    public function export(DeclarationExportDataset $dataset, ?AffeBdsPreetabli $preetabli = null): array
    {
        $affiliation = preg_replace('/\D+/', '', (string) ($dataset->company['cnss_affiliation_number'] ?? '')) ?? '';
        if ($preetabli !== null) {
            $affiliation = $preetabli->affiliation;
        }
        if (strlen($affiliation) !== 7) {
            throw new PayrollException(
                'Export BDS impossible : renseignez company.settings.cnss_affiliation_number (7 chiffres).'
            );
        }

        $referenceMonth = Carbon::parse($dataset->referenceStart);
        $periodToken = $preetabli?->periodToken ?: $referenceMonth->format('mY');
        $cityCode = $this->pad(
            (string) ($preetabli?->cityCode ?: ($dataset->company['cnss_city_code'] ?? '')),
            3,
            '0',
            STR_PAD_LEFT
        );

        $employeesByCnss = [];
        $skipped = 0;
        foreach ($dataset->employees as $employee) {
            $ssn = preg_replace('/\D+/', '', (string) $employee['social_security_number']) ?? '';
            if (strlen($ssn) !== 9) {
                $skipped++;
                continue;
            }
            // Un salarié peut avoir plusieurs périodes : on garde le dernier bulletin.
            $employeesByCnss[$ssn] = $employee + ['social_security_number' => $ssn];
        }

        if ($preetabli === null) {
            return $this->exportComplementary($dataset, $affiliation, $periodToken, $cityCode, $employeesByCnss, $skipped);
        }

        return $this->exportPrincipal($dataset, $preetabli, $affiliation, $periodToken, $cityCode, $employeesByCnss, $skipped);
    }

    /**
     * @param  array<string, array<string, mixed>>  $employeesByCnss
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    private function exportComplementary(
        DeclarationExportDataset $dataset,
        string $affiliation,
        string $periodToken,
        string $cityCode,
        array $employeesByCnss,
        int $skipped,
    ): array {
        if ($employeesByCnss === []) {
            throw new PayrollException(
                'Export BDS impossible : aucun salarié avec N° CNSS valide (9 chiffres).'
            );
        }

        $lines = [];
        $lines[] = $this->recordB00($affiliation, $periodToken, $cityCode);
        $lines[] = $this->recordB01($affiliation, $dataset, $periodToken, $cityCode);
        $lines[] = $this->recordRecap('B03', $affiliation, $periodToken, 0, 0, 0, 0);

        $totalDays = 0;
        $totalGrossCents = 0;
        $totalCappedCents = 0;
        $seq = 0;
        foreach ($employeesByCnss as $employee) {
            $seq++;
            $days = (int) $employee['declared_days'];
            $grossCents = $this->toCents((float) $employee['gross']);
            $cappedCents = $this->toCents((float) $employee['capped_gross']);
            $totalDays += $days;
            $totalGrossCents += $grossCents;
            $totalCappedCents += $cappedCents;
            $lines[] = $this->recordDetail('B04', $affiliation, $employee, $seq, $periodToken);
        }

        $lines[] = $this->recordRecap('B05', $affiliation, $periodToken, $seq, $totalDays, $totalGrossCents, $totalCappedCents);
        $lines[] = $this->recordB06($affiliation, $seq, $totalDays, $totalGrossCents, $totalCappedCents, $periodToken, 'DSC');

        return $this->finalize(
            $lines,
            sprintf('DSC_%s_%s.txt', $affiliation, $periodToken),
            [
                'format' => 'ma_bds',
                'variant' => 'DSC_entrants_only',
                'employee_count' => $seq,
                'skipped_employees' => $skipped,
                'affiliation' => $affiliation,
                'period_token' => $periodToken,
                'certified' => false,
                'requires_preetabli' => true,
                'has_preetabli' => false,
                'notice' => 'BDS complémentaire (entrants B04) sans préétabli AFFEBDS. Importez le préétabli DAMANCOM pour une déclaration principale DS_.',
            ],
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $employeesByCnss
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    private function exportPrincipal(
        DeclarationExportDataset $dataset,
        AffeBdsPreetabli $preetabli,
        string $affiliation,
        string $periodToken,
        string $cityCode,
        array $employeesByCnss,
        int $skipped,
    ): array {
        $lines = [];
        $lines[] = $this->recordB00(
            $affiliation,
            $periodToken,
            $cityCode,
            $preetabli->transferId,
            $preetabli->issuedOn,
            $preetabli->dueOn,
        );
        $lines[] = $this->recordB01($affiliation, $dataset, $periodToken, $cityCode);

        $matchedCnss = [];
        $b02Days = 0;
        $b02Gross = 0;
        $b02Capped = 0;
        $soCount = 0;

        foreach ($preetabli->insureds as $insured) {
            $cnss = $insured['cnss'];
            $seq = (int) $insured['sequence'];
            $employee = $employeesByCnss[$cnss] ?? null;
            if ($employee === null) {
                $employee = [
                    'social_security_number' => $cnss,
                    'national_id' => '',
                    'last_name' => 'ASSURE',
                    'first_name' => 'CNSS',
                    'declared_days' => 0,
                    'gross' => 0.0,
                    'capped_gross' => 0.0,
                    'situation_code' => 'SO',
                    'hired_at' => null,
                    'matricule' => '',
                ];
                $soCount++;
            } else {
                $matchedCnss[$cnss] = true;
            }

            $days = (int) $employee['declared_days'];
            $grossCents = $this->toCents((float) $employee['gross']);
            $cappedCents = $this->toCents((float) $employee['capped_gross']);
            $b02Days += $days;
            $b02Gross += $grossCents;
            $b02Capped += $cappedCents;
            $lines[] = $this->recordDetail('B02', $affiliation, $employee, $seq, $periodToken);
        }

        $lines[] = $this->recordRecap(
            'B03',
            $affiliation,
            $periodToken,
            count($preetabli->insureds),
            $b02Days,
            $b02Gross,
            $b02Capped,
        );

        $b04Days = 0;
        $b04Gross = 0;
        $b04Capped = 0;
        $entrantSeq = 0;
        $entrants = [];
        foreach ($employeesByCnss as $cnss => $employee) {
            if (isset($matchedCnss[$cnss])) {
                continue;
            }
            $entrantSeq++;
            $days = (int) $employee['declared_days'];
            $grossCents = $this->toCents((float) $employee['gross']);
            $cappedCents = $this->toCents((float) $employee['capped_gross']);
            $b04Days += $days;
            $b04Gross += $grossCents;
            $b04Capped += $cappedCents;
            $entrants[] = $employee;
            $lines[] = $this->recordDetail('B04', $affiliation, $employee, $entrantSeq, $periodToken);
        }

        $lines[] = $this->recordRecap('B05', $affiliation, $periodToken, $entrantSeq, $b04Days, $b04Gross, $b04Capped);

        $totalCount = count($preetabli->insureds) + $entrantSeq;
        $totalDays = $b02Days + $b04Days;
        $totalGross = $b02Gross + $b04Gross;
        $totalCapped = $b02Capped + $b04Capped;
        $lines[] = $this->recordB06($affiliation, $totalCount, $totalDays, $totalGross, $totalCapped, $periodToken, 'DS ');

        return $this->finalize(
            $lines,
            sprintf('DS_%s_%s.txt', $affiliation, $periodToken),
            [
                'format' => 'ma_bds',
                'variant' => 'DS_principal',
                'employee_count' => $totalCount,
                'preetabli_count' => $preetabli->count(),
                'matched_count' => count($matchedCnss),
                'sortie_count' => $soCount,
                'entrant_count' => $entrantSeq,
                'skipped_employees' => $skipped,
                'affiliation' => $affiliation,
                'period_token' => $periodToken,
                'transfer_id' => $preetabli->transferId,
                'certified' => false,
                'requires_preetabli' => false,
                'has_preetabli' => true,
                'preetabli_warnings' => $preetabli->warnings,
                'notice' => 'BDS principal DS_ généré avec préétabli AFFEBDS (B02 + entrants B04). Layout BravoRH provisoire — valider avant dépôt DAMANCOM.',
            ],
        );
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $meta
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    private function finalize(array $lines, string $filename, array $meta): array
    {
        foreach ($lines as $i => $line) {
            if (strlen($line) !== self::LINE_LENGTH) {
                throw new PayrollException(
                    'Layout BDS invalide à la ligne '.($i + 1).' : '.strlen($line).' caractères (260 attendus).'
                );
            }
        }

        return [
            'filename' => $filename,
            'mime' => 'text/plain; charset=ISO-8859-1',
            'content' => $this->toLatin1(implode("\r\n", $lines)."\r\n"),
            'meta' => array_merge(['line_count' => count($lines)], $meta),
        ];
    }

    private function recordB00(
        string $affiliation,
        string $periodToken,
        string $cityCode,
        ?string $transferId = null,
        ?string $issuedOn = null,
        ?string $dueOn = null,
    ): string {
        return $this->fixed([
            ['B00', 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [$cityCode, 3],
            [$transferId ?: 'BRAVORH', 20],
            [$issuedOn ? Carbon::parse($issuedOn)->format('Ymd') : Carbon::now()->format('Ymd'), 8],
            [$dueOn ? Carbon::parse($dueOn)->format('Ymd') : Carbon::now()->addDays(15)->format('Ymd'), 8],
            ['001', 3],
        ]);
    }

    private function recordB01(
        string $affiliation,
        DeclarationExportDataset $dataset,
        string $periodToken,
        string $cityCode,
    ): string {
        $name = $this->sanitize((string) ($dataset->company['legal_name'] ?: $dataset->company['name'] ?? ''));
        $ice = preg_replace('/\D+/', '', (string) ($dataset->company['tax_id'] ?? '')) ?? '';

        return $this->fixed([
            ['B01', 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [$cityCode, 3],
            [$name, 60],
            [$ice, 15],
            [$this->sanitize((string) ($dataset->company['address'] ?? '')), 80],
            [$this->sanitize((string) ($dataset->company['email'] ?? '')), 40],
        ]);
    }

    /** @param array<string, mixed> $employee */
    private function recordDetail(
        string $type,
        string $affiliation,
        array $employee,
        int $sequence,
        string $periodToken,
    ): string {
        $hire = ! empty($employee['hired_at'])
            ? Carbon::parse((string) $employee['hired_at'])->format('Ymd')
            : '00000000';
        $situation = (string) ($employee['situation_code'] ?? '  ');
        if ($situation === '' || $situation === '  ') {
            $situation = '  ';
        } else {
            $situation = str_pad(substr($situation, 0, 2), 2, ' ');
        }

        return $this->fixed([
            [$type, 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [(string) $sequence, 6, '0', STR_PAD_LEFT],
            [(string) $employee['social_security_number'], 9],
            [$this->sanitize((string) ($employee['national_id'] ?? '')), 12],
            [$this->sanitize((string) ($employee['last_name'] ?? '')), 30],
            [$this->sanitize((string) ($employee['first_name'] ?? '')), 20],
            [(string) ($employee['declared_days'] ?? 0), 2, '0', STR_PAD_LEFT],
            [(string) $this->toCents((float) ($employee['gross'] ?? 0)), 12, '0', STR_PAD_LEFT],
            [(string) $this->toCents((float) ($employee['capped_gross'] ?? 0)), 12, '0', STR_PAD_LEFT],
            [$situation, 2],
            [$hire, 8],
            [$this->sanitize((string) ($employee['matricule'] ?? '')), 20],
        ]);
    }

    private function recordRecap(
        string $type,
        string $affiliation,
        string $periodToken,
        int $count,
        int $totalDays,
        int $totalGrossCents,
        int $totalCappedCents,
    ): string {
        return $this->fixed([
            [$type, 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [(string) $count, 6, '0', STR_PAD_LEFT],
            [(string) $totalDays, 8, '0', STR_PAD_LEFT],
            [(string) $totalGrossCents, 14, '0', STR_PAD_LEFT],
            [(string) $totalCappedCents, 14, '0', STR_PAD_LEFT],
        ]);
    }

    private function recordB06(
        string $affiliation,
        int $count,
        int $totalDays,
        int $totalGrossCents,
        int $totalCappedCents,
        string $periodToken,
        string $kind,
    ): string {
        return $this->fixed([
            ['B06', 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [(string) $count, 6, '0', STR_PAD_LEFT],
            [(string) $totalDays, 8, '0', STR_PAD_LEFT],
            [(string) $totalGrossCents, 14, '0', STR_PAD_LEFT],
            [(string) $totalCappedCents, 14, '0', STR_PAD_LEFT],
            [$kind, 3],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: string, 3?: int}>  $parts
     */
    private function fixed(array $parts): string
    {
        $out = '';
        foreach ($parts as $part) {
            $value = (string) $part[0];
            $length = (int) $part[1];
            $pad = $part[2] ?? ' ';
            $padType = $part[3] ?? STR_PAD_RIGHT;
            $out .= $this->pad($value, $length, $pad, $padType);
        }

        return $this->pad($out, self::LINE_LENGTH, ' ', STR_PAD_RIGHT);
    }

    private function pad(string $value, int $length, string $pad = ' ', int $type = STR_PAD_RIGHT): string
    {
        $value = substr($value, 0, $length);

        return str_pad($value, $length, $pad, $type);
    }

    private function sanitize(string $value): string
    {
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        $value = preg_replace('/[^A-Za-z0-9 @.\-\/]/', ' ', $value) ?? $value;

        return strtoupper(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
    }

    private function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function toLatin1(string $content): string
    {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $content);

        return $converted !== false ? $converted : $content;
    }
}
