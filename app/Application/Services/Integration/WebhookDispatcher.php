<?php

declare(strict_types=1);

namespace App\Application\Services\Integration;

use App\Domain\Integration\Models\WebhookDelivery;
use App\Domain\Integration\Models\WebhookEndpoint;
use App\Jobs\DeliverWebhookJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Publication des événements aux webhooks d'une société (3.3).
 *
 * Chaque envoi est signé : en-tête X-Sirh-Signature = « sha256= » + HMAC-SHA256
 * de « {X-Sirh-Timestamp}.{corps} » avec le secret de l'abonnement. Échec : jusqu'à
 * 5 tentatives (1 min, 5 min, 30 min, 2 h).
 */
final class WebhookDispatcher
{
    /** @param array<string, mixed> $data */
    public function dispatch(int $companyId, string $event, array $data): int
    {
        try {
            $endpoints = WebhookEndpoint::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->get()
                ->filter(fn (WebhookEndpoint $e) => in_array($event, (array) $e->events, true));

            foreach ($endpoints as $endpoint) {
                $delivery = $endpoint->deliveries()->create([
                    'uuid' => (string) Str::uuid(),
                    'event' => $event,
                    'payload' => [
                        'id' => null,
                        'event' => $event,
                        'created_at' => now()->toIso8601String(),
                        'company_id' => $companyId,
                        'data' => $data,
                    ],
                    'status' => WebhookDelivery::STATUS_PENDING,
                ]);
                $payload = $delivery->payload;
                $payload['id'] = $delivery->uuid;
                $delivery->update(['payload' => $payload]);
                DeliverWebhookJob::dispatch($delivery->id)->afterCommit();
            }

            return $endpoints->count();
        } catch (\Throwable $e) {
            // Un webhook ne doit jamais bloquer l'opération métier.
            Log::warning('Webhook non publié', ['event' => $event, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** Envoie une livraison ; vrai si l'adresse a répondu 2xx. */
    public function send(WebhookDelivery $delivery): bool
    {
        $endpoint = $delivery->endpoint;
        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $endpoint->secret);

        $delivery->increment('attempts');
        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'SIRH-Webhooks/1.0',
                    'X-Sirh-Event' => $delivery->event,
                    'X-Sirh-Delivery' => $delivery->uuid,
                    'X-Sirh-Timestamp' => $timestamp,
                    'X-Sirh-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);
            $ok = $response->successful();
            $delivery->update([
                'status' => $ok ? WebhookDelivery::STATUS_DELIVERED : WebhookDelivery::STATUS_FAILED,
                'response_code' => $response->status(),
                'error' => $ok ? null : mb_substr((string) $response->body(), 0, 500),
                'delivered_at' => $ok ? now() : null,
            ]);

            return $ok;
        } catch (\Throwable $e) {
            $delivery->update(['status' => WebhookDelivery::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return false;
        }
    }
}
