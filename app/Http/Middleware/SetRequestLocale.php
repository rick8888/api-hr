<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Langue des documents produits par l'API (PDF, libellés) : celle de l'interface,
 * transmise par l'en-tête X-Locale (ou ?lang= pour un lien direct). Le français
 * reste la langue par défaut. Accept-Language est ignoré volontairement : un
 * navigateur réglé en anglais ne doit pas changer la langue choisie dans l'application.
 */
final class SetRequestLocale
{
    public const SUPPORTED = ['fr', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = self::resolve($request->header('X-Locale') ?: $request->query('lang'));
        app()->setLocale($locale);

        return $next($request);
    }

    public static function resolve(?string $header): string
    {
        foreach (explode(',', strtolower((string) $header)) as $part) {
            $code = substr(trim(explode(';', $part)[0]), 0, 2);
            if (in_array($code, self::SUPPORTED, true)) {
                return $code;
            }
        }

        return 'fr';
    }
}
