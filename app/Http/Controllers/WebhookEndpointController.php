<?php

namespace App\Http\Controllers;

use App\Http\Requests\Webhooks\WebhookEndpointRequest;
use App\Models\WebhookEndpoint;
use App\Support\Billing\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;

class WebhookEndpointController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:webhooks.manage'),
            new Middleware('feature:webhooks'),
        ];
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => WebhookEndpoint::latest('id')->get()->map(fn (WebhookEndpoint $e) => $this->present($e)),
        ]);
    }

    /**
     * The signing secret is returned once, on create. Store it on the receiving side.
     */
    public function store(WebhookEndpointRequest $request, Features $features): JsonResponse
    {
        $features->ensureWithinLimit($request->user()->tenant, 'webhooks', WebhookEndpoint::count());

        $secret = 'whsec_'.Str::random(40);
        $endpoint = WebhookEndpoint::create($request->validated() + ['secret' => $secret]);

        return response()->json(['data' => $this->present($endpoint) + ['secret' => $secret]], Response::HTTP_CREATED);
    }

    public function show(WebhookEndpoint $webhook): JsonResponse
    {
        return response()->json(['data' => $this->present($webhook)]);
    }

    public function update(WebhookEndpointRequest $request, WebhookEndpoint $webhook): JsonResponse
    {
        $webhook->update($request->validated());

        return response()->json(['data' => $this->present($webhook)]);
    }

    public function destroy(WebhookEndpoint $webhook): Response
    {
        $webhook->delete();

        return response()->noContent();
    }

    public function deliveries(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        $deliveries = $webhook->deliveries()
            ->latest('id')
            ->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json($deliveries->through(fn ($d) => $d->only([
            'id', 'event', 'status', 'attempts', 'response_status', 'last_error', 'idempotency_key', 'delivered_at', 'created_at',
        ])));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WebhookEndpoint $endpoint): array
    {
        return $endpoint->only(['id', 'url', 'events', 'is_active', 'created_at']);
    }
}
