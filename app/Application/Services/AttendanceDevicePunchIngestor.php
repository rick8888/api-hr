<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceDevicePunch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Réception des pointages de pointeuse (2.5) : envoi direct ADMS (« push »)
 * ou fichier importé (attlog.dat exporté sur clé USB, CSV ZKTime / ZKBio).
 *
 * Les heures sont converties du fuseau de la pointeuse vers celui de
 * l'application ; un même pointage (société, badge, heure) n'est enregistré
 * qu'une fois, puis le rapprochement est lancé.
 */
final class AttendanceDevicePunchIngestor
{
    /** Au-delà, un fichier est refusé (une ligne par pointage). */
    public const MAX_LINES = 50000;

    private const MAX_ERRORS_REPORTED = 20;

    /** Pointages dans le futur tolérés (horloge de pointeuse en avance). */
    private const FUTURE_TOLERANCE_MINUTES = 10;

    public function __construct(private readonly AttendanceDevicePunchProcessor $processor) {}

    /**
     * Corps d'un envoi ADMS (table ATTLOG) : une ligne par pointage,
     * « badge TAB date heure TAB état TAB mode de vérification TAB code travail … ».
     *
     * @return array<string, mixed>
     */
    public function ingestPush(AttendanceDevice $device, string $body): array
    {
        $rows = [];
        $errors = [];
        foreach ($this->lines($body) as $number => $line) {
            $cols = array_map('trim', explode("\t", $line));
            if (count($cols) < 2) {
                $errors[] = ['line' => $number, 'message' => 'Ligne incomplète.'];

                continue;
            }
            $rows[] = [
                'line' => $number,
                'pin' => $cols[0],
                'time' => $cols[1],
                'state' => $cols[2] ?? null,
                'verify' => $cols[3] ?? null,
                'work_code' => $cols[4] ?? null,
            ];
        }

        return $this->store((int) $device->company_id, $device, AttendanceDevicePunch::SOURCE_PUSH, $rows, $errors, $device->effectiveTimezone());
    }

    /**
     * Fichier importé : attlog.dat (tabulations) ou CSV avec en-têtes.
     *
     * @return array<string, mixed>
     */
    public function ingestFile(int $companyId, ?AttendanceDevice $device, string $content, ?string $timezone = null): array
    {
        $content = $this->toUtf8($content);
        $lines = $this->lines($content);
        if (count($lines) > self::MAX_LINES) {
            return $this->summary(0, 0, 0, [['line' => 0, 'message' => sprintf('Fichier trop volumineux (plus de %d lignes).', self::MAX_LINES)]], null, []);
        }

        [$rows, $errors] = $this->parseFile($lines);

        $tz = $timezone ?: ($device?->effectiveTimezone() ?? (string) config('app.timezone'));

        return $this->store($companyId, $device, AttendanceDevicePunch::SOURCE_FILE, $rows, $errors, $tz);
    }

    /**
     * @param  array<int, string>  $lines
     * @return array{0: list<array<string, mixed>>, 1: list<array{line: int, message: string}>}
     */
    public function parseFile(array $lines): array
    {
        $first = (string) reset($lines);
        $delimiter = $this->detectDelimiter($first);
        $header = $this->headerMap(str_getcsv($first, $delimiter));

        $rows = [];
        $errors = [];

        // attlog.dat : « badge TAB date heure TAB n° pointeuse TAB état TAB vérification TAB code travail ».
        if ($header === null) {
            foreach ($lines as $number => $line) {
                $cols = array_map('trim', explode("\t", $line));
                if (count($cols) < 2) {
                    $cols = preg_split('/\s{2,}|,|;/', trim($line)) ?: [];
                }
                if (count($cols) < 2) {
                    $errors[] = ['line' => $number, 'message' => 'Format non reconnu (badge et date attendus).'];

                    continue;
                }
                $rows[] = [
                    'line' => $number,
                    'pin' => $cols[0],
                    'time' => $cols[1],
                    'state' => $cols[3] ?? null,
                    'verify' => $cols[4] ?? null,
                    'work_code' => $cols[5] ?? null,
                ];
            }

            return [$rows, $errors];
        }

        foreach ($lines as $number => $line) {
            if ($number === array_key_first($lines)) {
                continue;
            }
            $cols = array_map('trim', str_getcsv($line, $delimiter));
            $get = fn (string $key) => isset($header[$key]) ? ($cols[$header[$key]] ?? null) : null;

            $time = $get('datetime');
            if ($time === null && $get('date') !== null) {
                $time = trim($get('date').' '.($get('time') ?? ''));
            }

            $rows[] = [
                'line' => $number,
                'pin' => (string) $get('pin'),
                'time' => (string) $time,
                'state' => $get('state'),
                'verify' => $get('verify'),
                'work_code' => $get('work_code'),
            ];
        }

        return [$rows, $errors];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{line: int, message: string}>  $errors
     * @return array<string, mixed>
     */
    private function store(int $companyId, ?AttendanceDevice $device, string $source, array $rows, array $errors, string $timezone): array
    {
        $batch = (string) Str::uuid();
        $now = Carbon::now();
        $limit = $now->copy()->addMinutes(self::FUTURE_TOLERANCE_MINUTES);
        $insert = [];
        $seen = [];

        foreach ($rows as $row) {
            $pin = trim((string) $row['pin']);
            if ($pin === '' || mb_strlen($pin) > 20) {
                $errors[] = ['line' => $row['line'], 'message' => 'Badge manquant ou trop long.'];

                continue;
            }

            $at = $this->parseTime((string) $row['time'], $timezone);
            if ($at === null) {
                $errors[] = ['line' => $row['line'], 'message' => sprintf('Date illisible : « %s ».', Str::limit((string) $row['time'], 30))];

                continue;
            }
            if ($at->greaterThan($limit)) {
                $errors[] = ['line' => $row['line'], 'message' => 'Pointage dans le futur : vérifiez l’heure de la pointeuse.'];

                continue;
            }

            $key = $pin.'|'.$at->format('Y-m-d H:i:s');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $insert[] = [
                'company_id' => $companyId,
                'attendance_device_id' => $device?->id,
                'source' => $source,
                'device_pin' => $pin,
                'punched_at' => $at->format('Y-m-d H:i:s'),
                'punch_state' => $this->parseState($row['state'] ?? null),
                'verify_mode' => is_numeric($row['verify'] ?? null) ? (int) $row['verify'] : null,
                'work_code' => filled($row['work_code'] ?? null) && (string) $row['work_code'] !== '0'
                    ? Str::limit((string) $row['work_code'], 20, '')
                    : null,
                'status' => AttendanceDevicePunch::STATUS_PENDING,
                'import_batch' => $batch,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $created = 0;
        foreach (array_chunk($insert, 500) as $chunk) {
            $created += DB::table('attendance_device_punches')->insertOrIgnore($chunk);
        }

        $processed = $created > 0 ? $this->processor->processPending($companyId) : null;

        $statuses = AttendanceDevicePunch::query()
            ->withoutGlobalScopes()
            ->where('import_batch', $batch)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($v) => (int) $v)
            ->all();

        return $this->summary(count($rows) + $this->countLineErrors($errors, $rows), $created, count($insert) - $created, $errors, $batch, $statuses, $processed);
    }

    /**
     * @param  list<array{line: int, message: string}>  $errors
     * @param  array<string, int>  $statuses
     * @param  array<string, int>|null  $processed
     * @return array<string, mixed>
     */
    private function summary(int $lines, int $created, int $duplicates, array $errors, ?string $batch, array $statuses, ?array $processed = null): array
    {
        return [
            'batch' => $batch,
            'lines' => $lines,
            'created' => $created,
            'duplicates' => max(0, $duplicates),
            'invalid' => count($errors),
            'applied' => $statuses[AttendanceDevicePunch::STATUS_APPLIED] ?? 0,
            'ignored' => $statuses[AttendanceDevicePunch::STATUS_IGNORED] ?? 0,
            'unmatched' => $statuses[AttendanceDevicePunch::STATUS_UNMATCHED] ?? 0,
            'rejected' => $statuses[AttendanceDevicePunch::STATUS_REJECTED] ?? 0,
            'days' => $processed['days'] ?? 0,
            'errors' => array_slice($errors, 0, self::MAX_ERRORS_REPORTED),
        ];
    }

    /**
     * Les erreurs de format détectées avant la lecture des colonnes ne
     * figurent pas dans $rows : on les ajoute au nombre de lignes lues.
     *
     * @param  list<array{line: int, message: string}>  $errors
     * @param  list<array<string, mixed>>  $rows
     */
    private function countLineErrors(array $errors, array $rows): int
    {
        $rowLines = array_flip(array_map(fn ($r) => $r['line'], $rows));

        return count(array_filter($errors, fn ($e) => ! isset($rowLines[$e['line']])));
    }

    /**
     * État ZKTeco : numérique (0 entrée, 1 sortie, 2 sortie pause, 3 retour
     * pause, 4 entrée heures sup, 5 sortie heures sup) ou libellé d'export.
     */
    public function parseState(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $raw = trim((string) $value);
        if (ctype_digit($raw)) {
            $state = (int) $raw;

            return $state <= 5 ? $state : null;
        }

        $label = Str::of($raw)->ascii()->lower()->replaceMatches('/[^a-z]/', '')->toString();

        return match (true) {
            in_array($label, ['breakout', 'sortiepause', 'debutpause'], true) => AttendanceDevicePunch::STATE_BREAK_OUT,
            in_array($label, ['breakin', 'retourpause', 'finpause'], true) => AttendanceDevicePunch::STATE_BREAK_IN,
            in_array($label, ['overtimein', 'otin', 'entreeheuressup'], true) => AttendanceDevicePunch::STATE_OVERTIME_IN,
            in_array($label, ['overtimeout', 'otout', 'sortieheuressup'], true) => AttendanceDevicePunch::STATE_OVERTIME_OUT,
            in_array($label, ['cin', 'checkin', 'in', 'i', 'entree', 'arrivee'], true) => AttendanceDevicePunch::STATE_CHECK_IN,
            in_array($label, ['cout', 'checkout', 'out', 'o', 'sortie', 'depart'], true) => AttendanceDevicePunch::STATE_CHECK_OUT,
            default => null,
        };
    }

    /** Heure locale de la pointeuse → fuseau de l'application. */
    public function parseTime(string $value, string $timezone): ?Carbon
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if ($value === '') {
            return null;
        }

        $formats = [
            'Y-m-d H:i:s', 'Y-m-d H:i', 'Y/m/d H:i:s', 'Y/m/d H:i',
            'd/m/Y H:i:s', 'd/m/Y H:i', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd.m.Y H:i:s', 'd.m.Y H:i',
            'Y-m-d\TH:i:s', 'Y-m-d\TH:i',
        ];
        foreach ($formats as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value, $timezone);
            } catch (\Throwable) {
                continue;
            }
            $errors = Carbon::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->setTimezone((string) config('app.timezone'));
            }
        }

        return null;
    }

    /**
     * Colonnes reconnues d'un CSV exporté (ZKTime, ZKBio Time, Excel).
     *
     * @param  array<int, string|null>  $cells
     * @return array<string, int>|null null si la ligne n'est pas un en-tête
     */
    private function headerMap(array $cells): ?array
    {
        $aliases = [
            'pin' => ['acno', 'no', 'pin', 'id', 'userid', 'empno', 'employeeno', 'personnelid', 'employeeid', 'empid', 'matricule', 'badge', 'enrollnumber', 'enrollno', 'cardno', 'numero', 'code'],
            'datetime' => ['time', 'datetime', 'punchtime', 'checktime', 'timestamp', 'horodatage', 'dateheure', 'logtime', 'attendancetime'],
            'date' => ['date', 'punchdate', 'jour'],
            'time' => ['heure', 'hour', 'clock'],
            'state' => ['state', 'status', 'punchstate', 'checktype', 'etat', 'type', 'inout', 'attendancestate'],
            'verify' => ['verify', 'verifycode', 'verifytype', 'verification', 'verifymode'],
            'work_code' => ['workcode', 'codetravail'],
        ];

        $map = [];
        foreach ($cells as $index => $cell) {
            $key = Str::of((string) $cell)->ascii()->lower()->replaceMatches('/[^a-z]/', '')->toString();
            foreach ($aliases as $field => $names) {
                if (! isset($map[$field]) && in_array($key, $names, true)) {
                    $map[$field] = $index;

                    break;
                }
            }
        }

        // « Date » seule + « Time » : time désigne alors l'heure.
        if (isset($map['date'], $map['datetime']) && ! isset($map['time'])) {
            $map['time'] = $map['datetime'];
            unset($map['datetime']);
        }

        $hasTime = isset($map['datetime']) || isset($map['date']);

        return isset($map['pin']) && $hasTime ? $map : null;
    }

    private function detectDelimiter(string $line): string
    {
        $counts = [
            "\t" => substr_count($line, "\t"),
            ';' => substr_count($line, ';'),
            ',' => substr_count($line, ','),
        ];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return array<int, string> lignes non vides, numérotées à partir de 1 */
    private function lines(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $i => $line) {
            if (trim($line) !== '') {
                $lines[$i + 1] = $line;
            }
        }

        return $lines;
    }

    private function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            return mb_convert_encoding($content, 'UTF-8', 'UTF-16');
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
}
