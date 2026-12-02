<?php

namespace Tests\Feature\Webhooks;

use App\Jobs\SendWebhook;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\Signature;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);
        $tenant = Tenant::factory()->create(['plan_id' => Plan::where('slug', 'growth')->value('id')]);
        $this->owner = $this->signIn('owner', $tenant);
    }

    public function test_endpoint_is_created_and_its_secret_is_shown_once(): void
    {
        $response = $this->postJson('/api/v1/webhooks', [
            'url' => 'https://hooks.example.test/crm',
            'events' => ['customer.created'],
        ])->assertCreated();

        $this->assertStringStartsWith('whsec_', $response->json('data.secret'));

        $this->getJson('/api/v1/webhooks/'.$response->json('data.id'))
            ->assertOk()
            ->assertJsonMissingPath('data.secret');
    }

    public function test_private_and_local_addresses_are_rejected(): void
    {
        foreach (['http://localhost/hook', 'http://127.0.0.1/hook', 'http://10.0.0.5/hook', 'http://[::1]/hook'] as $url) {
            $this->postJson('/api/v1/webhooks', ['url' => $url, 'events' => ['*']])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('url');
        }
    }

    public function test_customer_events_are_delivered_with_a_valid_signature(): void
    {
        Http::fake(['hooks.example.test/*' => Http::response(['ok' => true])]);
        $secret = $this->postJson('/api/v1/webhooks', [
            'url' => 'https://hooks.example.test/crm',
            'events' => ['customer.created'],
        ])->json('data.secret');

        $this->postJson('/api/v1/customers', ['name' => 'Ada Lovelace'])->assertCreated();

        Http::assertSent(function (Request $request) use ($secret) {
            return $request->url() === 'https://hooks.example.test/crm'
                && $request->header('X-Webhook-Event')[0] === 'customer.created'
                && Signature::verify(
                    $secret,
                    (int) $request->header('X-Webhook-Timestamp')[0],
                    $request->body(),
                    $request->header('X-Webhook-Signature')[0],
                )
                && $request['data']['name'] === 'Ada Lovelace';
        });

        $delivery = WebhookDelivery::firstOrFail();
        $this->assertSame('delivered', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
    }

    public function test_events_the_endpoint_did_not_subscribe_to_are_skipped(): void
    {
        Http::fake();
        $this->postJson('/api/v1/webhooks', [
            'url' => 'https://hooks.example.test/crm',
            'events' => ['customer.deleted'],
        ]);

        $this->postJson('/api/v1/customers', ['name' => 'Ada'])->assertCreated();

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_failed_deliveries_are_retried_and_finally_marked_failed(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('down', 503)]);
        $this->postJson('/api/v1/webhooks', ['url' => 'https://hooks.example.test/crm', 'events' => ['*']]);
        $this->postJson('/api/v1/customers', ['name' => 'Ada'])->assertCreated();

        $delivery = WebhookDelivery::firstOrFail();
        $job = new SendWebhook($delivery->id);

        try {
            $job->handle();
            $this->fail('A non-2xx answer should throw so the queue retries the job.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(1, $delivery->refresh()->attempts);
        $this->assertSame(503, $delivery->response_status);
        $this->assertSame([10, 60, 300, 900, 3600], $job->backoff());

        $job->failed(new RuntimeException('gave up'));
        $this->assertSame('failed', $delivery->refresh()->status);
    }

    public function test_a_delivered_webhook_is_not_sent_twice(): void
    {
        Queue::fake();
        Http::fake();
        $endpoint = WebhookEndpoint::create([
            'tenant_id' => $this->owner->tenant_id,
            'url' => 'https://hooks.example.test/crm',
            'secret' => 'whsec_test',
            'events' => ['*'],
        ]);
        $delivery = WebhookDelivery::create([
            'tenant_id' => $this->owner->tenant_id,
            'webhook_endpoint_id' => $endpoint->id,
            'event' => 'customer.created',
            'payload' => ['id' => 1],
            'idempotency_key' => 'b0c2a3a8-2c7e-4f43-9a0e-0e8b3e1f9d11',
            'status' => 'delivered',
        ]);

        (new SendWebhook($delivery->id))->handle();

        Http::assertNothingSent();
    }

    public function test_webhooks_need_a_plan_that_includes_them(): void
    {
        $this->owner->tenant->update(['plan_id' => Plan::where('slug', 'starter')->value('id')]);

        $this->getJson('/api/v1/webhooks')->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    }
}
