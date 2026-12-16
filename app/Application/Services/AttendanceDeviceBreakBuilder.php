<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Attendance\Models\AttendanceBreak;
use App\Domain\Attendance\Models\AttendanceDevicePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pauses pointées sur la pointeuse (états 2 = début, 3 = fin) (2.5).
 *
 * Comme la présence, les pauses « device » d'une journée sont recalculées à
 * partir de tous ses pointages ; les pauses pointées sur mobile sont conservées :
 *  - une pause commencée sur mobile peut être terminée sur la pointeuse, et inversement ;
 *  - une pause de pointeuse qui chevauche une pause mobile n'est pas comptée deux fois ;
 *  - une pause non terminée est fermée au départ, comme sur mobile ; sans départ,
 *    elle reste « en cours » seulement si elle est récente.
 */
final class AttendanceDeviceBreakBuilder
{
    /** Sans départ ni fin de pause au-delà de ce délai, la pause est ignorée. */
    private const OPEN_BREAK_MAX_HOURS = 12;

    /**
     * @param  Collection<int, AttendanceDevicePunch>  $punches  pointages de pause, triés par heure
     * @param  ?Carbon  $previousOut  départ enregistré avant ce recalcul
     * @return array<int, string|null> par pointage : null = pris en compte, sinon motif d'exclusion
     */
    public function rebuild(AttendanceRecord $record, Collection $punches, Carbon $in, ?Carbon $out, ?Carbon $previousOut): array
    {
        $breaks = $record->breaks()->orderBy('started_at')->lockForUpdate()->get();
        [$device, $mobile] = $breaks->partition(fn (AttendanceBreak $b) => $b->source === AttendanceBreak::SOURCE_DEVICE);

        // Fins de pause saisies sur mobile pour une pause commencée sur la pointeuse
        // (une fin égale à l'ancien départ n'est qu'une fermeture automatique).
        $mobileEnds = $device
            ->filter(fn (AttendanceBreak $b) => $b->ended_at !== null
                && ! ($previousOut !== null && $b->ended_at->copy()->startOfMinute()->equalTo($previousOut)))
            ->mapWithKeys(fn (AttendanceBreak $b) => [$b->started_at->getTimestamp() => $b->ended_at]);
        $record->breaks()->where('source', AttendanceBreak::SOURCE_DEVICE)->delete();

        $results = [];
        $open = null;
        $last = null;
        foreach ($punches as $punch) {
            $at = Carbon::instance($punch->punched_at);

            if ($last !== null && $last->punch_state === $punch->punch_state
                && $at->getTimestamp() - $last->punched_at->getTimestamp() < AttendanceDevicePunchProcessor::DUPLICATE_WINDOW_SECONDS) {
                $results[$punch->id] = 'Doublon : badge passé plusieurs fois de suite.';

                continue;
            }
            $last = $punch;

            if ($punch->punch_state === AttendanceDevicePunch::STATE_BREAK_OUT) {
                if ($open !== null) {
                    $results[$punch->id] = 'Pause déjà commencée.';
                } elseif ($at->copy()->startOfMinute()->lessThan($in) || ($out !== null && $at->greaterThanOrEqualTo($out))) {
                    $results[$punch->id] = 'Pause en dehors de la présence.';
                } else {
                    $open = $punch;
                }

                continue;
            }

            if ($open !== null) {
                $reason = $this->store($record, $mobile, Carbon::instance($open->punched_at), $at, $out);
                $results[$open->id] = $reason;
                $results[$punch->id] = $reason;
                $open = null;

                continue;
            }

            $results[$punch->id] = $this->finishMobileBreak($mobile, $at) ? null : 'Fin de pause sans début.';
        }

        if ($open !== null) {
            $start = Carbon::instance($open->punched_at);
            $end = $mobileEnds->get($start->getTimestamp()) ?? $out;
            $results[$open->id] = $end === null && $start->lessThan(now()->subHours(self::OPEN_BREAK_MAX_HOURS))
                ? 'Pause non terminée.'
                : $this->store($record, $mobile, $start, $end, $out);
        }

        return $results;
    }

    /** @param Collection<int, AttendanceBreak> $mobile */
    private function store(AttendanceRecord $record, Collection $mobile, Carbon $start, ?Carbon $end, ?Carbon $out): ?string
    {
        if ($end !== null && $out !== null && $end->greaterThan($out)) {
            $end = $out;
        }

        $overlaps = $mobile->contains(fn (AttendanceBreak $b) => ($end === null || $b->started_at->lessThan($end))
            && ($b->ended_at === null || $b->ended_at->greaterThan($start)));
        if ($overlaps) {
            return 'Pause déjà pointée sur mobile.';
        }

        $break = new AttendanceBreak(['source' => AttendanceBreak::SOURCE_DEVICE, 'started_at' => $start]);
        $record->breaks()->save($break);
        if ($end !== null) {
            $break->finish($end->copy());
        }

        return null;
    }

    /**
     * Termine la pause mobile en cours ; vrai aussi si ce pointage l'a déjà terminée.
     *
     * @param  Collection<int, AttendanceBreak>  $mobile
     */
    private function finishMobileBreak(Collection $mobile, Carbon $at): bool
    {
        $break = $mobile->last(fn (AttendanceBreak $b) => $b->started_at->lessThanOrEqualTo($at)
            && ($b->ended_at === null || $b->ended_at->equalTo($at)));
        if ($break === null) {
            return false;
        }
        if ($break->ended_at === null) {
            $break->finish($at->copy());
        }

        return true;
    }
}
