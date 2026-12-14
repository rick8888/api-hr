<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-doublon des actions rejouées depuis la file hors-ligne (2.6) :
 * une requête portant un en-tête Idempotency-Key déjà traité pour le même
 * utilisateur reçoit la réponse d'origine au lieu d'être exécutée à nouveau.
 * Sans en-tête, la requête passe normalement.
 */
class IdempotentRequest
{
    private const TTL_SECONDS = 7 * 24 * 3600;

    private const LOCK_SECONDS = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        $user = $request->user();
        if ($key === '' || $user === null || ! preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $key)) {
            return $next($request);
        }

        $cacheKey = sprintf('idem:%d:%s:%s', $user->id, sha1($request->method().' '.$request->path()), $key);

        $stored = Cache::get($cacheKey);
        if (is_array($stored)) {
            return response($stored['body'], $stored['status'], $stored['headers'] + ['Idempotent-Replayed' => 'true']);
        }

        $lock = Cache::lock($cacheKey.':lock', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['message' => 'Requête déjà en cours de traitement.'], 409);
        }

        try {
            $response = $next($request);

            // Seuls les succès sont mémorisés : un refus peut être corrigé et renvoyé.
            if ($response->getStatusCode() < 300) {
                Cache::put($cacheKey, [
                    'status' => $response->getStatusCode(),
                    'body' => $response->getContent(),
                    'headers' => ['Content-Type' => $response->headers->get('Content-Type', 'application/json')],
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
