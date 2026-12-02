<?php

namespace App\Observers;

use App\Models\Customer;
use App\Support\Webhooks\WebhookDispatcher;

class CustomerWebhookObserver
{
    public function __construct(private WebhookDispatcher $dispatcher) {}

    public function created(Customer $customer): void
    {
        $this->send('customer.created', $customer);
    }

    public function updated(Customer $customer): void
    {
        $this->send('customer.updated', $customer);
    }

    public function deleted(Customer $customer): void
    {
        $this->send('customer.deleted', $customer);
    }

    private function send(string $event, Customer $customer): void
    {
        $this->dispatcher->dispatch(
            $customer->tenant_id,
            $event,
            $customer->only(['id', 'name', 'email', 'phone', 'company']),
        );
    }
}
