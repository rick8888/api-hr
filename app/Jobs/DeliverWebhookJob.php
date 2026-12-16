<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Services\Integration\WebhookDispatcher;
use App\Domain\Integration\Models\WebhookDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** Envoi d'un webhook, retenté en cas d'échec (3.3). */
class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public readonly int $deliveryId) {}

    public function handle(WebhookDispatcher $dispatcher): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
        if ($delivery === null || $delivery->endpoint === null || $delivery->status === WebhookDelivery::STATUS_DELIVERED) {
            return;
        }
        if (! $dispatcher->send($delivery) && $this->attempts() < $this->tries && config('queue.default') !== 'sync') {
            throw new RuntimeException("Webhook {$delivery->uuid} non délivré (tentative {$this->attempts()}).");
        }
    }
}
