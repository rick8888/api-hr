<?php

declare(strict_types=1);

namespace App\Application\Services\Integration;

use App\Application\Services\AuditLogger;
use App\Application\Services\TenantCompanyScope;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\WebhookDelivery;
use App\Domain\Integration\Models\WebhookEndpoint;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Illuminate\Support\Str;

/** Gestion des clés d'API et des webhooks d'une société (3.3). */
final class IntegrationService
{
    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly AuditLogger $audit,
        private readonly WebhookDispatcher $dispatcher,
    ) {}

    /** @return array<string, mixed> */
    public function overview(User $actor): array
    {
        $companyId = $this->companyId($actor);

        return [
            'scopes' => ApiKey::SCOPES,
            'events' => WebhookEndpoint::EVENTS,
            'keys' => ApiKey::query()->where('company_id', $companyId)->latest()->get()
                ->map(fn (ApiKey $k) => $this->keyPayload($k))->all(),
            'webhooks' => WebhookEndpoint::query()->where('company_id', $companyId)->latest()->get()
                ->map(fn (WebhookEndpoint $w) => $this->webhookPayload($w))->all(),
        ];
    }

    /**
     * Crée une clé ; le jeton en clair n'est renvoyé qu'une fois.
     *
     * @param  list<string>  $scopes
     * @return array{key: array<string, mixed>, token: string}
     */
    public function createKey(User $actor, string $name, array $scopes, ?string $expiresAt): array
    {
        $companyId = $this->companyId($actor);
        $unknown = array_diff($scopes, array_keys(ApiKey::SCOPES));
        if ($scopes === [] || $unknown !== []) {
            throw new PayrollException('Choisissez au moins un droit valide.');
        }
        $token = 'sirh_'.Str::random(40);
        $key = ApiKey::query()->create([
            'company_id' => $companyId,
            'name' => trim($name),
            'prefix' => substr($token, 0, 12),
            'token_hash' => hash('sha256', $token),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt,
            'created_by' => $actor->id,
        ]);
        $this->audit->log('api_key.created', $key, ['name' => $key->name, 'scopes' => $key->scopes], 'integration', $actor->id);

        return ['key' => $this->keyPayload($key), 'token' => $token];
    }

    public function revokeKey(User $actor, ApiKey $key): void
    {
        $this->owns($actor, $key->company_id);
        $key->update(['revoked_at' => now()]);
        $this->audit->log('api_key.revoked', $key, ['name' => $key->name], 'integration', $actor->id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{webhook: array<string, mixed>, secret: string}
     */
    public function createWebhook(User $actor, array $data): array
    {
        $companyId = $this->companyId($actor);
        $url = $this->safeUrl((string) $data['url']);
        $events = $this->events((array) $data['events']);
        $secret = 'whsec_'.Str::random(32);
        $endpoint = WebhookEndpoint::query()->create([
            'company_id' => $companyId,
            'url' => $url,
            'secret' => $secret,
            'events' => $events,
            'description' => $data['description'] ?? null,
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
        $this->audit->log('webhook.created', $endpoint, ['url' => $url, 'events' => $events], 'integration', $actor->id);

        return ['webhook' => $this->webhookPayload($endpoint), 'secret' => $secret];
    }

    /** @param array<string, mixed> $data */
    public function updateWebhook(User $actor, WebhookEndpoint $endpoint, array $data): array
    {
        $this->owns($actor, $endpoint->company_id);
        $changes = [];
        if (array_key_exists('url', $data)) {
            $changes['url'] = $this->safeUrl((string) $data['url']);
        }
        if (array_key_exists('events', $data)) {
            $changes['events'] = $this->events((array) $data['events']);
        }
        if (array_key_exists('is_active', $data)) {
            $changes['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = $data['description'];
        }
        $endpoint->update($changes);
        $this->audit->log('webhook.updated', $endpoint, array_keys($changes), 'integration', $actor->id);

        return $this->webhookPayload($endpoint->fresh());
    }

    public function deleteWebhook(User $actor, WebhookEndpoint $endpoint): void
    {
        $this->owns($actor, $endpoint->company_id);
        $this->audit->log('webhook.deleted', $endpoint, ['url' => $endpoint->url], 'integration', $actor->id);
        $endpoint->delete();
    }

    /** Envoie un événement « ping » pour tester l'adresse. */
    public function ping(User $actor, WebhookEndpoint $endpoint): array
    {
        $this->owns($actor, $endpoint->company_id);
        $delivery = $endpoint->deliveries()->create([
            'uuid' => (string) Str::uuid(),
            'event' => 'ping',
            'payload' => ['event' => 'ping', 'created_at' => now()->toIso8601String(), 'company_id' => $endpoint->company_id, 'data' => ['message' => 'Test de webhook']],
            'status' => WebhookDelivery::STATUS_PENDING,
        ]);
        $payload = $delivery->payload;
        $delivery->update(['payload' => ['id' => $delivery->uuid] + $payload]);
        $this->dispatcher->send($delivery->fresh('endpoint'));

        return $this->deliveryPayload($delivery->fresh());
    }

    /** @return list<array<string, mixed>> */
    public function deliveries(User $actor, WebhookEndpoint $endpoint): array
    {
        $this->owns($actor, $endpoint->company_id);

        return $endpoint->deliveries()->latest('id')->limit(50)->get()
            ->map(fn (WebhookDelivery $d) => $this->deliveryPayload($d))->all();
    }

    /** Refuse les adresses internes (SSRF) ; HTTPS obligatoire hors environnement local. */
    private function safeUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $httpAllowed = app()->environment(['local', 'testing']);
        if ($host === '' || ! ($scheme === 'https' || ($httpAllowed && $scheme === 'http'))) {
            throw new PayrollException('Adresse du webhook invalide : HTTPS obligatoire.');
        }
        if ($httpAllowed) {
            return trim($url);
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (gethostbyname($host) !== $host ? gethostbyname($host) : null);
        $private = in_array($host, ['localhost'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')
            || ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
        if ($private) {
            throw new PayrollException('Adresse du webhook refusée : réseau interne.');
        }

        return trim($url);
    }

    /**
     * @param  list<mixed>  $events
     * @return list<string>
     */
    private function events(array $events): array
    {
        $events = array_values(array_unique(array_map('strval', $events)));
        if ($events === [] || array_diff($events, array_keys(WebhookEndpoint::EVENTS)) !== []) {
            throw new PayrollException('Choisissez au moins un événement valide.');
        }

        return $events;
    }

    /** @return array<string, mixed> */
    private function keyPayload(ApiKey $k): array
    {
        return [
            'id' => $k->id,
            'name' => $k->name,
            'prefix' => $k->prefix,
            'scopes' => $k->scopes,
            'last_used_at' => $k->last_used_at?->toIso8601String(),
            'expires_at' => $k->expires_at?->toIso8601String(),
            'revoked_at' => $k->revoked_at?->toIso8601String(),
            'is_active' => $k->isUsable(),
            'created_at' => $k->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function webhookPayload(WebhookEndpoint $w): array
    {
        $last = $w->deliveries()->latest('id')->first();

        return [
            'id' => $w->id,
            'url' => $w->url,
            'events' => $w->events,
            'is_active' => $w->is_active,
            'description' => $w->description,
            'last_delivery' => $last ? $this->deliveryPayload($last) : null,
            'created_at' => $w->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function deliveryPayload(WebhookDelivery $d): array
    {
        return [
            'id' => $d->id,
            'uuid' => $d->uuid,
            'event' => $d->event,
            'status' => $d->status,
            'attempts' => $d->attempts,
            'response_code' => $d->response_code,
            'error' => $d->error,
            'delivered_at' => $d->delivered_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }

    private function companyId(User $actor): int
    {
        $id = $this->scope->companyIdFor($actor);
        if ($id === null) {
            throw new PayrollException('Réservé aux utilisateurs d’une société.');
        }

        return $id;
    }

    private function owns(User $actor, int $companyId): void
    {
        if ($this->companyId($actor) !== $companyId) {
            abort(404);
        }
    }
}
