<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Attendance\Models\AttendanceDevicePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\Shift;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rapprochement des pointages de pointeuse avec les présences (2.5).
 *
 * Pour chaque employé et chaque journée de travail touchée :
 *  - le badge est relié à l'employé par employees.device_pin, à défaut par le
 *    matricule ; badge inconnu → « non rattaché » (repris quand on l'associe) ;
 *  - la journée est celle du début de service : pour un shift de nuit
 *    (ex. 22:00 → 06:00), un pointage avant fin de shift + 6 h compte pour la veille ;
 *  - un même badge passé plusieurs fois en moins de 2 minutes ne compte qu'une fois ;
 *  - arrivée = premier pointage, départ = dernier ; si la pointeuse distingue
 *    les sorties (états 1 / 5), le départ est le dernier pointage de sortie ;
 *  - les pauses (états 2 / 3) : AttendanceDeviceBreakBuilder ;
 *  - la présence existante (pointage mobile, saisie RH) est complétée :
 *    arrivée la plus tôt, départ le plus tard ;
 *  - retard, départ anticipé, heures sup : AttendanceMetricsCalculator ;
 *  - période de paie clôturée ou employé inactif → pointage refusé.
 *
 * Le traitement est rejouable : chaque journée est recalculée à partir de
 * l'ensemble de ses pointages.
 */
final class AttendanceDevicePunchProcessor
{
    /** Deux passages du même badge plus rapprochés que ce délai = doublon. */
    public const DUPLICATE_WINDOW_SECONDS = 120;

    /** Shift de nuit : un pointage avant (fin du shift + ce délai) appartient à la veille. */
    private const OVERNIGHT_GRACE_MINUTES = 360;

    private const OUT_STATES = [
        AttendanceDevicePunch::STATE_CHECK_OUT,
        AttendanceDevicePunch::STATE_OVERTIME_OUT,
    ];

    /** @var array<int, ?Shift> */
    private array $shiftCache = [];

    public function __construct(
        private readonly AttendanceMetricsCalculator $metrics,
        private readonly AttendanceDeviceBreakBuilder $breaks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Traite les pointages en attente et non rattachés de la société.
     *
     * @return array{applied: int, ignored: int, unmatched: int, rejected: int, days: int}
     */
    public function processPending(int $companyId): array
    {
        $this->shiftCache = [];

        $punches = AttendanceDevicePunch::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', [AttendanceDevicePunch::STATUS_PENDING, AttendanceDevicePunch::STATUS_UNMATCHED])
            ->orderBy('punched_at')
            ->get();

        if ($punches->isEmpty()) {
            return ['applied' => 0, 'ignored' => 0, 'unmatched' => 0, 'rejected' => 0, 'days' => 0];
        }

        $employees = $this->resolveEmployees($companyId, $punches->pluck('device_pin')->unique()->values());

        /** @var array<string, array{employee: Employee, date: string}> $days */
        $days = [];
        foreach ($punches as $punch) {
            $employee = $employees[$this->normalizePin($punch->device_pin)] ?? null;
            if ($employee === null) {
                $this->mark($punch, AttendanceDevicePunch::STATUS_UNMATCHED, 'Badge non associé à un employé.', null);

                continue;
            }

            $punch->employee_id = $employee->id;
            $date = $this->attendanceDate($employee, $punch->punched_at);

            $refusal = $this->refusal($employee, $date);
            if ($refusal !== null) {
                $this->mark($punch, AttendanceDevicePunch::STATUS_REJECTED, $refusal, null);

                continue;
            }

            if ($punch->status !== AttendanceDevicePunch::STATUS_PENDING || $punch->isDirty()) {
                $this->mark($punch, AttendanceDevicePunch::STATUS_PENDING, null, null);
            }
            $days[$employee->id.'|'.$date] = ['employee' => $employee, 'date' => $date];
        }

        foreach ($days as $day) {
            DB::transaction(fn () => $this->rebuildDay($companyId, $day['employee'], $day['date']));
        }

        $counts = AttendanceDevicePunch::query()
            ->withoutGlobalScopes()
            ->whereIn('id', $punches->pluck('id'))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'applied' => (int) ($counts[AttendanceDevicePunch::STATUS_APPLIED] ?? 0),
            'ignored' => (int) ($counts[AttendanceDevicePunch::STATUS_IGNORED] ?? 0),
            'unmatched' => (int) ($counts[AttendanceDevicePunch::STATUS_UNMATCHED] ?? 0),
            'rejected' => (int) ($counts[AttendanceDevicePunch::STATUS_REJECTED] ?? 0),
            'days' => count($days),
        ];
    }

    /**
     * Journée de travail d'un pointage (Y-m-d).
     */
    public function attendanceDate(Employee $employee, CarbonInterface $punchedAt): string
    {
        $shift = $this->shiftFor($employee);
        $day = Carbon::instance($punchedAt)->startOfDay();

        if ($shift !== null) {
            $start = $this->minutes($shift->start_time);
            $end = $this->minutes($shift->end_time);
            $at = (int) $punchedAt->format('G') * 60 + (int) $punchedAt->format('i');
            if ($start !== null && $end !== null && $end < $start && $at <= $end + self::OVERNIGHT_GRACE_MINUTES) {
                $day->subDay();
            }
        }

        return $day->toDateString();
    }

    /**
     * Recalcule la présence d'une journée à partir de tous ses pointages.
     */
    private function rebuildDay(int $companyId, Employee $employee, string $date): void
    {
        $dayStart = Carbon::parse($date)->startOfDay();

        // Fenêtre large (veille → lendemain) puis filtre sur la journée de travail.
        $punches = AttendanceDevicePunch::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereIn('status', [
                AttendanceDevicePunch::STATUS_PENDING,
                AttendanceDevicePunch::STATUS_APPLIED,
                AttendanceDevicePunch::STATUS_IGNORED,
            ])
            ->whereBetween('punched_at', [$dayStart->copy()->subDay(), $dayStart->copy()->addDays(2)])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (AttendanceDevicePunch $p) => $this->attendanceDate($employee, $p->punched_at) === $date)
            ->values();

        if ($punches->isEmpty()) {
            return;
        }

        [$breakPunches, $presencePunches] = $punches->partition(fn (AttendanceDevicePunch $p) => $p->isBreakState());
        [$kept, $roles, $useOutStates] = $this->filterPunches($presencePunches);

        $record = AttendanceRecord::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $date)
            ->lockForUpdate()
            ->first();

        // Présence existante (pointage mobile, saisie RH), replacée sur la journée.
        $existingIn = $record?->check_in ? $this->onDay($dayStart, (string) $record->check_in) : null;
        $existingOut = null;
        if ($record?->check_out) {
            $existingOut = $this->onDay($dayStart, (string) $record->check_out);
            if ($existingIn !== null && $existingOut->lessThan($existingIn)) {
                $existingOut->addDay();
            }
        }

        if ($kept === []) {
            // Que des pauses : reportées si l'arrivée est déjà connue (pointage mobile, saisie RH).
            $reasons = $record !== null && $existingIn !== null
                ? $this->breaks->rebuild($record, $breakPunches->values(), $existingIn, $existingOut, $existingOut)
                : $breakPunches->mapWithKeys(fn (AttendanceDevicePunch $p) => [$p->id => 'Pause sans arrivée pointée.'])->all();
            $this->markBreaks($breakPunches, $reasons, $record);

            return;
        }

        // Arrivée : le plus tôt entre la présence existante et le premier pointage d'entrée.
        $inPunch = $useOutStates
            ? (collect($kept)->first(fn (AttendanceDevicePunch $p) => ! $this->isOutState($p)) ?? $kept[0])
            : $kept[0];
        $finalIn = $this->minute($inPunch);
        if ($existingIn !== null && $existingIn->lessThan($finalIn)) {
            $finalIn = $existingIn;
            $inPunch = null;
        }

        // Départ : le plus tard parmi les pointages postérieurs à l'arrivée
        // (seulement les sorties si la pointeuse les distingue) et la présence existante.
        $outPunch = collect($kept)
            ->filter(fn (AttendanceDevicePunch $p) => $p !== $inPunch
                && (! $useOutStates || $this->isOutState($p))
                && $this->minute($p)->greaterThan($finalIn))
            ->last();
        $finalOut = $outPunch !== null ? $this->minute($outPunch) : null;
        if ($existingOut !== null && $existingOut->greaterThan($finalIn)
            && ($finalOut === null || $existingOut->greaterThan($finalOut))) {
            $finalOut = $existingOut;
            $outPunch = null;
        }

        if ($inPunch !== null) {
            $roles[$inPunch->id] = 'in';
        }
        if ($outPunch !== null) {
            $roles[$outPunch->id] = 'out';
        }

        $shiftId = $record?->shift_id ?? $this->shiftFor($employee)?->id;
        $siteId = $record?->site_id ?? $punches
            ->map(fn (AttendanceDevicePunch $p) => $p->device?->site_id)
            ->filter()
            ->first();

        $status = $record?->status;
        if ($status === null || in_array($status, ['absent', 'leave', 'late', 'on_time'], true)) {
            $status = 'on_time';
        }

        $payload = $this->metrics->calculate([
            'company_id' => $companyId,
            'employee_id' => (int) $employee->id,
            'attendance_date' => $date,
            'shift_id' => $shiftId,
            'site_id' => $siteId,
            'check_in' => $finalIn->format('H:i'),
            'check_out' => $finalOut?->format('H:i'),
            'status' => $status,
        ], $shiftId !== null ? $this->shiftById((int) $shiftId) : null);

        if ($record === null) {
            $record = AttendanceRecord::query()->create($payload);
            $event = 'attendance_record.device_created';
        } else {
            $record->fill($payload)->save();
            $event = 'attendance_record.device_updated';
        }

        $this->markBreaks(
            $breakPunches,
            $this->breaks->rebuild($record, $breakPunches->values(), $finalIn, $finalOut, $existingOut),
            $record,
        );

        foreach ($presencePunches as $punch) {
            $role = $roles[$punch->id] ?? null;
            if ($role === 'in' || $role === 'out') {
                $this->mark($punch, AttendanceDevicePunch::STATUS_APPLIED, null, (int) $record->id);
            } else {
                $this->mark($punch, AttendanceDevicePunch::STATUS_IGNORED, $role ?? 'Pointage intermédiaire.', (int) $record->id);
            }
        }

        $this->audit->log($event, $record, [
            'employee_id' => (int) $employee->id,
            'attendance_date' => $date,
            'check_in' => $payload['check_in'],
            'check_out' => $payload['check_out'],
            'punches' => $punches->count(),
        ], 'attendance_device');
    }

    /**
     * Écarte les doublons rapprochés.
     *
     * @param  Collection<int, AttendanceDevicePunch>  $punches  triés par heure
     * @return array{0: list<AttendanceDevicePunch>, 1: array<int, string>, 2: bool}
     *                                                                   [retenus, motifs d'exclusion, sorties distinguées ?]
     */
    private function filterPunches(Collection $punches): array
    {
        $roles = [];
        $kept = [];
        $last = null;
        foreach ($punches as $punch) {
            if ($last !== null
                && $punch->punched_at->getTimestamp() - $last->punched_at->getTimestamp() < self::DUPLICATE_WINDOW_SECONDS) {
                $roles[$punch->id] = 'Doublon : badge passé plusieurs fois de suite.';

                continue;
            }
            $kept[] = $punch;
            $last = $punch;
        }

        $useOutStates = collect($kept)->contains(fn (AttendanceDevicePunch $p) => $this->isOutState($p));

        return [$kept, $roles, $useOutStates];
    }

    /**
     * @param  Collection<int, AttendanceDevicePunch>  $punches
     * @param  array<int, string|null>  $reasons  null = pause prise en compte
     */
    private function markBreaks(Collection $punches, array $reasons, ?AttendanceRecord $record): void
    {
        foreach ($punches as $punch) {
            $reason = $reasons[$punch->id] ?? null;
            $this->mark(
                $punch,
                $reason === null ? AttendanceDevicePunch::STATUS_APPLIED : AttendanceDevicePunch::STATUS_IGNORED,
                $reason,
                $record !== null ? (int) $record->id : null,
            );
        }
    }

    private function isOutState(AttendanceDevicePunch $punch): bool
    {
        return in_array($punch->punch_state, self::OUT_STATES, true);
    }

    private function minute(AttendanceDevicePunch $punch): Carbon
    {
        return Carbon::instance($punch->punched_at)->startOfMinute();
    }

    /**
     * Employés de la société par badge (device_pin, à défaut matricule).
     *
     * @param  Collection<int, string>  $pins
     * @return array<string, Employee>
     */
    private function resolveEmployees(int $companyId, Collection $pins): array
    {
        $normalized = $pins->map(fn ($pin) => $this->normalizePin((string) $pin))->unique()->values()->all();
        $map = [];

        $byDevicePin = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereNotNull('device_pin')
            ->get();
        foreach ($byDevicePin as $employee) {
            $key = $this->normalizePin((string) $employee->device_pin);
            if (in_array($key, $normalized, true)) {
                $map[$key] = $employee;
            }
        }

        $missing = array_values(array_diff($normalized, array_keys($map)));
        if ($missing !== []) {
            $byMatricule = Employee::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->whereNull('device_pin')
                ->get();
            foreach ($byMatricule as $employee) {
                $key = $this->normalizePin((string) $employee->matricule);
                if ($key !== '' && in_array($key, $missing, true) && ! isset($map[$key])) {
                    $map[$key] = $employee;
                }
            }
        }

        return $map;
    }

    /** Badge comparé sans espaces, sans casse et sans zéros de tête (« 0042 » = « 42 »). */
    public function normalizePin(string $pin): string
    {
        $pin = strtoupper(trim($pin));
        $stripped = ltrim($pin, '0');

        return ctype_digit($pin) ? ($stripped === '' ? '0' : $stripped) : $pin;
    }

    private function refusal(Employee $employee, string $date): ?string
    {
        if ($employee->terminated_at !== null && $employee->terminated_at->toDateString() < $date) {
            return 'Pointage postérieur à la sortie de l’employé.';
        }
        if (! $employee->is_active || $employee->isSuspended() || $employee->isRetired()) {
            return 'Employé inactif.';
        }
        if (PayrollPeriodClosure::isClosed((int) $employee->company_id, substr($date, 0, 7))) {
            return 'Période de paie clôturée : faites une demande de régularisation.';
        }

        return null;
    }

    private function mark(AttendanceDevicePunch $punch, string $status, ?string $reason, ?int $recordId): void
    {
        $punch->forceFill([
            'status' => $status,
            'status_reason' => $reason,
            'attendance_record_id' => $recordId,
        ]);
        if ($punch->isDirty()) {
            $punch->save();
        }
    }

    private function shiftFor(Employee $employee): ?Shift
    {
        $metadata = is_array($employee->metadata) ? $employee->metadata : [];
        $shiftId = $metadata['shift_id'] ?? null;
        if ($shiftId === null || $shiftId === '') {
            return null;
        }

        $shift = $this->shiftById((int) $shiftId);

        return $shift !== null && (int) $shift->company_id === (int) $employee->company_id ? $shift : null;
    }

    private function shiftById(int $id): ?Shift
    {
        if (! array_key_exists($id, $this->shiftCache)) {
            $this->shiftCache[$id] = Shift::query()->find($id);
        }

        return $this->shiftCache[$id];
    }

    private function onDay(Carbon $dayStart, string $time): Carbon
    {
        $minutes = $this->minutes($time) ?? 0;

        return $dayStart->copy()->addMinutes($minutes);
    }

    private function minutes(mixed $time): ?int
    {
        if ($time === null || $time === '') {
            return null;
        }
        [$hours, $minutes] = array_map('intval', explode(':', substr((string) $time, 0, 5)));

        return $hours * 60 + $minutes;
    }
}
