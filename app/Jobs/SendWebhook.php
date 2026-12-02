<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Support\Webhooks\Signature;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class SendWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 30;

    public function __construct(public int $deliveryId) {}

    /**
     * Exponential-ish backoff: 10s, 1m, 5m, 15m, 1h.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900, 3600];
    }

    public function handle(): void
    {
        $delivery = WebhookDelivery::withoutGlobalScopes()->with('endpoint')->findOrFail($this->deliveryId);

        if ($delivery->status === 'delivered') {
            return;
        }

        $body = json_encode([
            'id' => $delivery->idempotency_key,
            'event' => $delivery->event,
            'created_at' => $delivery->created_at?->toIso8601String(),
            'data' => $delivery->payload,
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();

        $delivery->increment('attempts');

        $response = Http::timeout(10)
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => 'SaaS-API-Webhooks/1.0',
                'X-Webhook-Event' => $delivery->event,
                'X-Webhook-Id' => $delivery->idempotency_key,
                'X-Webhook-Timestamp' => (string) $timestamp,
                'X-Webhook-Signature' => Signature::make($delivery->endpoint->secret, $timestamp, $body),
            ])
            ->withBody($body, 'application/json')
            ->post($delivery->endpoint->url);

        $delivery->update(['response_status' => $response->status()]);

        if (! $response->successful()) {
            $delivery->update(['last_error' => "Endpoint answered {$response->status()}"]);

            throw new RuntimeException("Webhook {$delivery->id} got HTTP {$response->status()}");
        }

        $delivery->update(['status' => 'delivered', 'delivered_at' => now(), 'last_error' => null]);
    }

    public function failed(?Throwable $e): void
    {
        WebhookDelivery::withoutGlobalScopes()->whereKey($this->deliveryId)->update([
            'status' => 'failed',
            'last_error' => mb_substr($e?->getMessage() ?? 'Unknown error', 0, 500),
        ]);
    }
}
