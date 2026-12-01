<?php

namespace App\Jobs\Imports;

use App\Exceptions\PlanLimitReached;
use App\Models\Customer;
use App\Models\Import;
use App\Models\Tenant;
use App\Support\Billing\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Validator;

class ImportCustomerChunk implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    /**
     * @param  array<int, array{line: int, data: array<string, string>}>  $rows
     */
    public function __construct(public int $importId, public int $tenantId, public array $rows) {}

    public function handle(TenantContext $context, Features $features): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $context->run($this->tenantId, function () use ($features) {
            $tenant = Tenant::findOrFail($this->tenantId);
            $errors = [];
            $failed = 0;

            foreach ($this->rows as $row) {
                $messages = $this->importRow($tenant, $features, $row['data']);

                if ($messages !== []) {
                    $failed++;
                    $errors[] = ['line' => $row['line'], 'messages' => $messages];
                }
            }

            $import = Import::findOrFail($this->importId);
            $import->increment('processed_rows', count($this->rows));
            $import->increment('failed_rows', $failed);
            $import->addErrors($errors);
        });
    }

    /**
     * Create or update one customer, matched by email inside the company.
     *
     * @param  array<string, string>  $data
     * @return array<int, string> validation messages, empty on success
     */
    private function importRow(Tenant $tenant, Features $features, array $data): array
    {
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:32'],
            'company' => ['nullable', 'string', 'max:160'],
        ]);

        if ($validator->fails()) {
            return $validator->errors()->all();
        }

        $values = array_filter($validator->validated(), fn ($v) => $v !== null && $v !== '');
        $existing = isset($values['email']) ? Customer::where('email', $values['email'])->first() : null;

        if ($existing) {
            $existing->update($values);

            return [];
        }

        try {
            $features->ensureWithinLimit($tenant, 'customers', Customer::count());
        } catch (PlanLimitReached $e) {
            return [$e->getMessage()];
        }

        Customer::create($values);

        return [];
    }
}
