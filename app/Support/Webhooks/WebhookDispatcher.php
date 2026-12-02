<?php

namespace App\Support\Webhooks;

use App\Jobs\SendWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Str;

class WebhookDispatcher
{
    /**
     * Queue one delivery per endpoint of the company that listens to the event.
     *
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(int $tenantId, string $event, array $payload): void
    {
        $endpoints = WebhookEndpoint::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->listensTo($event));

        foreach ($endpoints as $endpoint) {
            $delivery = WebhookDelivery::create([
                'tenant_id' => $tenantId,
                'webhook_endpoint_id' => $endpoint->id,
                'event' => $event,
                'payload' => $payload,
                'idempotency_key' => (string) Str::uuid(),
            ]);

            SendWebhook::dispatch($delivery->id)->afterCommit();
        }
    }
}
