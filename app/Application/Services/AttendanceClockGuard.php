<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Attendance\Models\AttendanceClockEvent;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Contrôles d'un pointage (2.6, étapes C et D) :
 *  - heure : celle du téléphone si le pointage a été fait hors connexion,
 *    corrigée du décalage d'horloge mesuré à l'envoi ;
 *  - délai d'envoi maximum (72 h par défaut), période de paie non clôturée ;
 *  - GPS : position, précision, distance au site autorisé le plus proche ;
 *  - rejeu : un même identifiant d'événement n'est jamais appliqué deux fois.
 *
 * Les anomalies ne bloquent pas le pointage : elles le marquent « à vérifier ».
 *
 * Réglages société (settings.attendance) :
 *  offline_max_delay_hours (72), gps_max_accuracy_m (150),
 *  clock_skew_tolerance_minutes (10).
 */
final class AttendanceClockGuard
{
    private const DEFAULT_MAX_DELAY_HOURS = 72;

    private const DEFAULT_MAX_ACCURACY_M = 150;

    private const DEFAULT_SKEW_TOLERANCE_MINUTES = 10;

    /** Au-delà, un envoi est considéré comme différé (hors-ligne). */
    private const OFFLINE_THRESHOLD_MINUTES = 5;

    /** Tolérance pour une heure déclarée dans le futur. */
    private const FUTURE_TOLERANCE_SECONDS = 300;

    /**
     * Événement déjà traité pour cet identifiant (rejeu de la file hors-ligne).
     * Un rejet précédent est renvoyé à l'identique.
     */
    public function replayed(User $actor, array $context): ?AttendanceClockEvent
    {
        $clientEventId = $context['client_event_id'] ?? null;
        if (blank($clientEventId)) {
            return null;
        }

        $event = AttendanceClockEvent::query()
            ->withoutGlobalScopes()
            ->where('company_id', (int) $actor->company_id)
            ->where('client_event_id', (string) $clientEventId)
            ->first();

        if ($event !== null && (int) $event->user_id !== (int) $actor->id) {
            throw ValidationException::withMessages([
                'client_event_id' => 'Identifiant de pointage déjà utilisé.',
            ]);
        }

        if ($event !== null && $event->status === AttendanceClockEvent::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'captured_at' => $event->rejection_reason ?: 'Pointage refusé.',
            ]);
        }

        return $event;
    }

    /**
     * Calcule l'heure retenue et les anomalies, ou refuse le pointage.
     *
     * @param  array<string, mixed>  $context
     * @return array{occurred_at: Carbon, attributes: array<string, mixed>}
     */
    public function evaluate(User $actor, Employee $employee, string $type, array $context): array
    {
        $receivedAt = Carbon::now();
        $settings = $this->settings((int) $actor->company_id);
        $flags = [];

        $deviceCapturedAt = $this->parseTime($context['captured_at'] ?? null);
        $deviceNow = $this->parseTime($context['device_now'] ?? null);

        $skewSeconds = null;
        if ($deviceNow !== null) {
            $skewSeconds = (int) round(($deviceNow->getTimestamp() - $receivedAt->getTimestamp()));
            if (abs($skewSeconds) > $settings['clock_skew_tolerance_minutes'] * 60) {
                $flags[] = AttendanceClockEvent::FLAG_CLOCK_SKEW;
            }
        }

        $occurredAt = $receivedAt->copy();
        if ($deviceCapturedAt !== null) {
            $occurredAt = $deviceCapturedAt->copy();
            // L'horloge du téléphone peut être fausse : on la recale sur celle
            // du serveur grâce à l'écart mesuré au moment de l'envoi.
            if ($skewSeconds !== null) {
                $occurredAt->subSeconds($skewSeconds);
            }
        }
        $occurredAt->setTimezone(config('app.timezone'))->startOfMinute();

        $delayMinutes = max(0, (int) floor(($receivedAt->getTimestamp() - $occurredAt->getTimestamp()) / 60));
        $offline = filter_var($context['offline'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || $delayMinutes > self::OFFLINE_THRESHOLD_MINUTES;
        if ($offline) {
            $flags[] = AttendanceClockEvent::FLAG_OFFLINE;
        }

        [$latitude, $longitude, $accuracy] = $this->position($context);
        $gpsError = $latitude === null
            ? substr((string) ($context['gps_error'] ?? 'unavailable'), 0, 30)
            : null;

        $base = [
            'company_id' => (int) $actor->company_id,
            'employee_id' => (int) $employee->id,
            'user_id' => (int) $actor->id,
            'type' => $type,
            'client_event_id' => filled($context['client_event_id'] ?? null) ? (string) $context['client_event_id'] : null,
            'occurred_at' => $occurredAt,
            'device_captured_at' => $deviceCapturedAt,
            'received_at' => $receivedAt,
            'offline' => $offline,
            'sync_delay_minutes' => $delayMinutes,
            'clock_skew_seconds' => $skewSeconds,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy_m' => $accuracy,
            'gps_error' => $gpsError,
        ];

        $rejection = $this->rejectionReason($occurredAt, $receivedAt, $delayMinutes, $settings, (int) $actor->company_id);
        if ($rejection !== null) {
            $this->storeRejected($base + ['flags' => array_values(array_unique($flags))], $rejection);
            throw ValidationException::withMessages(['captured_at' => $rejection]);
        }

        $siteId = null;
        $distance = null;
        if ($latitude === null) {
            $flags[] = AttendanceClockEvent::FLAG_NO_GPS;
        } elseif ($this->isGeofenced($employee)) {
            [$siteId, $distance, $inside] = $this->nearestSite((int) $actor->company_id, $latitude, $longitude, $accuracy);
            if ($accuracy !== null && $accuracy > $settings['gps_max_accuracy_m']) {
                $flags[] = AttendanceClockEvent::FLAG_LOW_ACCURACY;
            }
            if ($inside === false) {
                $flags[] = AttendanceClockEvent::FLAG_OUTSIDE_SITE;
            }
        }

        return [
            'occurred_at' => $occurredAt,
            'attributes' => $base + [
                'site_id' => $siteId,
                'distance_m' => $distance,
                'flags' => array_values(array_unique($flags)),
            ],
        ];
    }

    /**
     * Enregistre l'événement accepté et marque la présence « à vérifier »
     * si une anomalie a été relevée.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes, AttendanceRecord $record): AttendanceClockEvent
    {
        $event = AttendanceClockEvent::query()->create($attributes + [
            'attendance_record_id' => $record->id,
            'status' => AttendanceClockEvent::STATUS_ACCEPTED,
        ]);

        $flags = $attributes['flags'] ?? [];
        $updates = [];
        if ($flags !== []) {
            $existing = is_array($record->review_flags) ? $record->review_flags : [];
            $updates['review_flags'] = array_values(array_unique(array_merge($existing, $flags)));
            $updates['needs_review'] = true;
            $updates['reviewed_at'] = null;
            $updates['reviewed_by'] = null;
        }
        if (($attributes['site_id'] ?? null) !== null && $record->site_id === null) {
            $updates['site_id'] = $attributes['site_id'];
        }
        if ($updates !== []) {
            $record->forceFill($updates)->save();
        }

        return $event;
    }

    /** @return array{offline_max_delay_hours: int, gps_max_accuracy_m: int, clock_skew_tolerance_minutes: int} */
    public function settings(int $companyId): array
    {
        $company = Company::query()->find($companyId);
        $raw = is_array($company?->settings) ? ($company->settings['attendance'] ?? []) : [];
        $raw = is_array($raw) ? $raw : [];

        return [
            'offline_max_delay_hours' => max(1, (int) ($raw['offline_max_delay_hours'] ?? self::DEFAULT_MAX_DELAY_HOURS)),
            'gps_max_accuracy_m' => max(10, (int) ($raw['gps_max_accuracy_m'] ?? self::DEFAULT_MAX_ACCURACY_M)),
            'clock_skew_tolerance_minutes' => max(1, (int) ($raw['clock_skew_tolerance_minutes'] ?? self::DEFAULT_SKEW_TOLERANCE_MINUTES)),
        ];
    }

    /** @param  array<string, int>  $settings */
    private function rejectionReason(Carbon $occurredAt, Carbon $receivedAt, int $delayMinutes, array $settings, int $companyId): ?string
    {
        if ($occurredAt->getTimestamp() - $receivedAt->getTimestamp() > self::FUTURE_TOLERANCE_SECONDS) {
            return 'Heure de pointage invalide (dans le futur) : vérifiez l’heure de votre téléphone.';
        }

        if ($delayMinutes > $settings['offline_max_delay_hours'] * 60) {
            return sprintf(
                'Pointage hors connexion envoyé plus de %d h après avoir été fait : faites une demande de régularisation.',
                $settings['offline_max_delay_hours'],
            );
        }

        if (PayrollPeriodClosure::isClosed($companyId, $occurredAt->format('Y-m'))) {
            return 'La période de paie de ce pointage est clôturée : faites une demande de régularisation.';
        }

        return null;
    }

    /** @param  array<string, mixed>  $attributes */
    private function storeRejected(array $attributes, string $reason): void
    {
        try {
            AttendanceClockEvent::query()->create($attributes + [
                'status' => AttendanceClockEvent::STATUS_REJECTED,
                'rejection_reason' => $reason,
            ]);
        } catch (QueryException) {
            // Rejeu concurrent du même identifiant : la trace existe déjà.
        }
    }

    private function parseTime(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['captured_at' => 'Heure de pointage illisible.']);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: ?float, 1: ?float, 2: ?int}
     */
    private function position(array $context): array
    {
        $lat = $context['latitude'] ?? null;
        $lng = $context['longitude'] ?? null;
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return [null, null, null];
        }

        $accuracy = $context['accuracy'] ?? null;

        return [
            round((float) $lat, 7),
            round((float) $lng, 7),
            is_numeric($accuracy) ? (int) round((float) $accuracy) : null,
        ];
    }

    /** Zone contrôlée sauf pour le mode de pointage « open » (ou non renseigné). */
    private function isGeofenced(Employee $employee): bool
    {
        $metadata = is_array($employee->metadata) ? $employee->metadata : [];
        $type = strtolower(trim((string) ($metadata['attendance_type'] ?? '')));

        return $type !== '' && $type !== 'open';
    }

    /**
     * Site délimité le plus proche.
     *
     * @return array{0: ?int, 1: ?int, 2: ?bool} [site_id si dans la zone, distance m, dans la zone ?]
     *                                        (null pour « dans la zone » si aucun site n'est délimité)
     */
    private function nearestSite(int $companyId, float $lat, float $lng, ?int $accuracy): array
    {
        $sites = Site::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereNotNull('geofence_radius_m')
            ->get(['id', 'latitude', 'longitude', 'geofence_radius_m']);

        if ($sites->isEmpty()) {
            return [null, null, null];
        }

        $best = null;
        foreach ($sites as $site) {
            $distance = self::distanceMeters($lat, $lng, (float) $site->latitude, (float) $site->longitude);
            $inside = ($distance - min((int) ($accuracy ?? 0), (int) $site->geofence_radius_m)) <= (int) $site->geofence_radius_m;
            if ($best === null || ($inside && ! $best[2]) || ($inside === $best[2] && $distance < $best[1])) {
                $best = [(int) $site->id, (int) round($distance), $inside];
            }
        }

        return [$best[2] ? $best[0] : null, $best[1], $best[2]];
    }

    /** Distance orthodromique (haversine), en mètres. */
    public static function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
