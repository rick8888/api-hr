<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Services\AttendanceDevicePunchIngestor;
use App\Domain\Attendance\Models\AttendanceDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * 2.5 — Réception directe des pointeuses ZKTeco (protocole ADMS, « push SDK »).
 *
 * La pointeuse est configurée avec l'adresse et le port du serveur ; elle
 * appelle elle-même :
 *  - GET  /iclock/cdata?SN=…&options=all   poignée de main (réglages renvoyés) ;
 *  - POST /iclock/cdata?SN=…&table=ATTLOG  envoi des pointages ;
 *  - GET  /iclock/getrequest?SN=…          attente de commandes (aucune en v1) ;
 *  - POST /iclock/devicecmd?SN=…           compte rendu de commande.
 *
 * Le protocole ne prévoit pas d'authentification : seule une pointeuse dont
 * le numéro de série est déclaré et actif est acceptée, et la liste d'adresses
 * IP autorisées de la fiche pointeuse peut restreindre davantage.
 * Les réponses sont en texte brut, comme l'attend le micrologiciel.
 */
class IclockController extends Controller
{
    public function __construct(private readonly AttendanceDevicePunchIngestor $ingestor) {}

    public function handshake(Request $request): Response
    {
        $device = $this->device($request);
        if ($device === null) {
            return $this->text('Unknown device', 403);
        }

        $serial = $device->serial_number;
        $stamp = $device->last_attlog_stamp ?: '0';

        return $this->text(implode("\n", [
            'GET OPTION FROM: '.$serial,
            'ATTLOGStamp='.$stamp,
            'OPERLOGStamp=9999',
            'ATTPHOTOStamp=None',
            'ErrorDelay=60',
            'Delay=30',
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=TransData AttLog',
            'Realtime=1',
            'Encrypt=None',
        ]));
    }

    public function receive(Request $request): Response
    {
        $device = $this->device($request);
        if ($device === null) {
            return $this->text('Unknown device', 403);
        }

        $table = strtoupper((string) $request->query('table', ''));
        if ($table !== 'ATTLOG') {
            // Journaux d'opérations, photos, empreintes : non exploités.
            return $this->text('OK');
        }

        $result = $this->ingestor->ingestPush($device, (string) $request->getContent());

        $stamp = (string) $request->query('Stamp', '');
        if ($stamp !== '' && ctype_digit($stamp)) {
            $device->forceFill(['last_attlog_stamp' => $stamp])->save();
        }

        if ($result['invalid'] > 0) {
            Log::warning('Pointeuse : lignes ATTLOG illisibles', [
                'serial_number' => $device->serial_number,
                'errors' => $result['errors'],
            ]);
        }

        return $this->text('OK: '.($result['created'] + $result['duplicates']));
    }

    public function poll(Request $request): Response
    {
        return $this->device($request) === null
            ? $this->text('Unknown device', 403)
            : $this->text('OK');
    }

    public function commandResult(Request $request): Response
    {
        return $this->device($request) === null
            ? $this->text('Unknown device', 403)
            : $this->text('OK');
    }

    /** Pointeuse déclarée, active et autorisée pour cette adresse IP ; marque son passage. */
    private function device(Request $request): ?AttendanceDevice
    {
        $serial = strtoupper(trim((string) $request->query('SN', '')));
        if ($serial === '') {
            return null;
        }

        $device = AttendanceDevice::query()
            ->withoutGlobalScopes()
            ->where('serial_number', $serial)
            ->where('is_active', true)
            ->first();

        if ($device === null || ! $device->acceptsIp($request->ip())) {
            Log::notice('Pointeuse refusée', ['serial_number' => $serial, 'ip' => $request->ip()]);

            return null;
        }

        $updates = ['last_seen_at' => now(), 'last_ip' => $request->ip()];
        $firmware = $request->query('pushver') ?? $request->query('pushcommkey');
        if (is_string($firmware) && $firmware !== '' && $request->query('options') !== null) {
            $updates['firmware'] = mb_substr($firmware, 0, 80);
        }
        $device->forceFill($updates)->save();

        return $device;
    }

    private function text(string $body, int $status = 200): Response
    {
        return response($body, $status)->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
