<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Company\Models\Company;
use App\Domain\Integration\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API publique (3.3) : « Authorization: Bearer sirh_… » ; le droit requis est passé
 * en paramètre (api.key:employees.read). La société de la clé est placée dans
 * l'attribut de requête « api_company_id ».
 */
final class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== '' && str_starts_with($token, 'sirh_')
            ? ApiKey::query()->where('token_hash', hash('sha256', $token))->first()
            : null;

        if ($key === null || ! $key->isUsable()) {
            return response()->json(['message' => 'Clé d’API absente, invalide, expirée ou révoquée.'], Response::HTTP_UNAUTHORIZED);
        }
        if (! in_array($scope, (array) $key->scopes, true)) {
            return response()->json(['message' => "Cette clé n’a pas le droit « {$scope} »."], Response::HTTP_FORBIDDEN);
        }
        $company = Company::query()->find($key->company_id);
        if ($company === null || $company->is_active === false) {
            return response()->json(['message' => 'Société inactive.'], Response::HTTP_FORBIDDEN);
        }

        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('api_company_id', (int) $key->company_id);
        $request->attributes->set('api_key_id', (int) $key->id);

        return $next($request);
    }
}
