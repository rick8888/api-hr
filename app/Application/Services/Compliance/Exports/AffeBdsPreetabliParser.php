<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;

/**
 * Parse un fichier AFFEBDS_*.txt (préétabli CNSS / DAMANCOM).
 *
 * Approche robuste sans cahier officiel :
 * - type d'enregistrement sur 3 premiers caractères (A00/A01/A02…)
 * - extraction des N° CNSS (9 chiffres) et métadonnées utiles
 * - contrôle affiliation / période via nom de fichier et contenu
 */
final class AffeBdsPreetabliParser
{
    public const LINE_LENGTH = 260;

    public function parse(
        string $contents,
        string $filename,
        ?string $expectedAffiliation = null,
        ?string $expectedPeriodToken = null,
    ): AffeBdsPreetabli {
        $normalized = $this->normalize($contents);
        $lines = preg_split("/\r\n|\n|\r/", $normalized) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));

        if ($lines === []) {
            throw new PayrollException('Préétabli AFFEBDS vide.');
        }

        $warnings = [];
        foreach ($lines as $index => $line) {
            if (strlen($line) !== self::LINE_LENGTH) {
                $warnings[] = sprintf(
                    'Ligne %d : %d caractères (260 attendus) — parsing best-effort.',
                    $index + 1,
                    strlen($line)
                );
            }
        }

        [$fileAffiliation, $filePeriod] = $this->parseFilename($filename);
        $affiliation = $fileAffiliation;
        $periodToken = $filePeriod;
        $cityCode = '';
        $transferId = null;
        $issuedOn = null;
        $dueOn = null;
        $insureds = [];
        $seq = 0;

        foreach ($lines as $line) {
            $padded = str_pad(substr($line, 0, self::LINE_LENGTH), self::LINE_LENGTH, ' ');
            $type = strtoupper(substr($padded, 0, 3));

            if (in_array($type, ['A00', 'A01', 'B00', 'B01'], true)) {
                $digits = $this->extractDigitRuns($padded);
                foreach ($digits as $run) {
                    if ($affiliation === null && strlen($run) === 7) {
                        $affiliation = $run;
                    }
                    if ($periodToken === null && strlen($run) === 6 && $this->looksLikePeriodToken($run)) {
                        $periodToken = $run;
                    }
                    if ($transferId === null && strlen($run) >= 8 && strlen($run) <= 20) {
                        $transferId = $run;
                    }
                }
                if ($cityCode === '' && preg_match('/\d{2,3}/', substr($padded, 16, 6), $m)) {
                    $cityCode = str_pad($m[0], 3, '0', STR_PAD_LEFT);
                }
                foreach ($this->extractDates($padded) as $date) {
                    if ($issuedOn === null) {
                        $issuedOn = $date;
                    } elseif ($dueOn === null) {
                        $dueOn = $date;
                    }
                }
                continue;
            }

            if (in_array($type, ['A02', 'B02', 'A04', 'B04'], true) || $this->hasCnssCandidate($padded)) {
                $cnss = $this->extractCnss($padded);
                if ($cnss === null) {
                    continue;
                }
                $seq++;
                $insureds[] = [
                    'sequence' => $seq,
                    'cnss' => $cnss,
                    'raw_line' => $padded,
                    'record_type' => $type !== '' && $type !== '   ' ? $type : 'A02',
                ];
            }
        }

        if ($affiliation === null || strlen($affiliation) !== 7) {
            throw new PayrollException(
                'Préétabli illisible : N° d’affiliation (7 chiffres) introuvable (nom de fichier ou contenu).'
            );
        }
        if ($periodToken === null || ! $this->looksLikePeriodToken($periodToken)) {
            throw new PayrollException(
                'Préétabli illisible : période MMAAAA introuvable (nom de fichier AFFEBDS_aff_MMAAAA.txt attendu).'
            );
        }

        if ($expectedAffiliation !== null && $expectedAffiliation !== '' && $expectedAffiliation !== $affiliation) {
            throw new PayrollException(
                "Préétabli non conforme : affiliation {$affiliation} ≠ affiliation entreprise {$expectedAffiliation}."
            );
        }
        if ($expectedPeriodToken !== null && $expectedPeriodToken !== '' && $expectedPeriodToken !== $periodToken) {
            throw new PayrollException(
                "Préétabli non conforme : période {$periodToken} ≠ période attendue {$expectedPeriodToken}."
            );
        }

        if ($insureds === []) {
            $warnings[] = 'Aucun assuré (N° CNSS 9 chiffres) détecté dans le préétabli.';
        }

        return new AffeBdsPreetabli(
            affiliation: $affiliation,
            periodToken: $periodToken,
            transferId: $transferId,
            issuedOn: $issuedOn,
            dueOn: $dueOn,
            cityCode: $cityCode !== '' ? $cityCode : '000',
            insureds: $insureds,
            warnings: $warnings,
            sourceFilename: basename($filename),
        );
    }

    /**
     * Génère un préétabli synthétique BravoRH (tests / démo).
     *
     * @param  list<array{cnss: string, last_name?: string, first_name?: string, national_id?: string}>  $insureds
     */
    public function synthesize(
        string $affiliation,
        string $periodToken,
        array $insureds,
        string $cityCode = '001',
        ?string $transferId = null,
    ): string {
        $affiliation = preg_replace('/\D+/', '', $affiliation) ?? '';
        $transferId ??= 'TRF'.Carbon::now()->format('YmdHis');
        $lines = [];
        $lines[] = $this->fixed([
            ['A00', 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [$cityCode, 3],
            [$transferId, 20],
            [Carbon::now()->format('Ymd'), 8],
            [Carbon::now()->addDays(15)->format('Ymd'), 8],
        ]);
        $lines[] = $this->fixed([
            ['A01', 3],
            [$affiliation, 7],
            [$periodToken, 6],
            [$cityCode, 3],
            ['PREETABLI BRAVORH', 40],
        ]);

        $seq = 0;
        foreach ($insureds as $insured) {
            $seq++;
            $cnss = preg_replace('/\D+/', '', (string) ($insured['cnss'] ?? '')) ?? '';
            $lines[] = $this->fixed([
                ['A02', 3],
                [$affiliation, 7],
                [$periodToken, 6],
                [(string) $seq, 6, '0', STR_PAD_LEFT],
                [$cnss, 9],
                [strtoupper((string) ($insured['national_id'] ?? '')), 12],
                [strtoupper((string) ($insured['last_name'] ?? 'ASSURE')), 30],
                [strtoupper((string) ($insured['first_name'] ?? 'TEST')), 20],
                ['000000', 6], // AF placeholder
            ]);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    private function normalize(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        $converted = @iconv('ISO-8859-1', 'UTF-8//IGNORE', $contents);
        // Si déjà UTF-8, iconv peut produire du bruit : on garde l'original si conversion douteuse.
        if ($converted !== false && substr_count($converted, '?') < substr_count($contents, '?') + 50) {
            // Prefer original bytes for fixed-width digit extraction.
        }

        return str_replace("\0", '', $contents);
    }

    /** @return array{0: ?string, 1: ?string} */
    private function parseFilename(string $filename): array
    {
        $base = basename($filename);
        if (preg_match('/AFFEBDS[_-]?(\d{7})[_-]?(\d{6})/i', $base, $m)) {
            return [$m[1], $m[2]];
        }

        return [null, null];
    }

    private function looksLikePeriodToken(string $token): bool
    {
        if (! preg_match('/^\d{6}$/', $token)) {
            return false;
        }
        $month = (int) substr($token, 0, 2);
        $year = (int) substr($token, 2, 4);

        return $month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100;
    }

    /** @return list<string> */
    private function extractDigitRuns(string $line): array
    {
        preg_match_all('/\d+/', $line, $matches);

        return $matches[0] ?? [];
    }

    /** @return list<string> Y-m-d */
    private function extractDates(string $line): array
    {
        $dates = [];
        if (preg_match_all('/(20\d{2})(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])/', $line, $matches)) {
            foreach ($matches[0] as $raw) {
                try {
                    $dates[] = Carbon::createFromFormat('Ymd', $raw)->toDateString();
                } catch (\Throwable) {
                    // ignore
                }
            }
        }

        return $dates;
    }

    private function hasCnssCandidate(string $line): bool
    {
        return $this->extractCnss($line) !== null;
    }

    private function extractCnss(string $line): ?string
    {
        // Zones habituelles après type+affiliation+période+seq
        $candidates = [
            substr($line, 22, 9),
            substr($line, 16, 9),
            substr($line, 10, 9),
        ];
        foreach ($candidates as $candidate) {
            $digits = preg_replace('/\D+/', '', $candidate) ?? '';
            if (strlen($digits) === 9) {
                return $digits;
            }
        }
        foreach ($this->extractDigitRuns($line) as $run) {
            if (strlen($run) === 9) {
                return $run;
            }
        }

        return null;
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: string, 3?: int}>  $parts
     */
    private function fixed(array $parts): string
    {
        $out = '';
        foreach ($parts as $part) {
            $value = substr((string) $part[0], 0, $part[1]);
            $pad = $part[2] ?? ' ';
            $type = $part[3] ?? STR_PAD_RIGHT;
            $out .= str_pad($value, $part[1], $pad, $type);
        }

        return str_pad($out, self::LINE_LENGTH, ' ', STR_PAD_RIGHT);
    }
}
