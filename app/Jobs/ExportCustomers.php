<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\Export;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Streams all customers of a company into a CSV file without loading them at once.
 */
class ExportCustomers implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $exportId, public int $tenantId)
    {
        $this->onQueue('bulk');
    }

    public function handle(TenantContext $context): void
    {
        $context->run($this->tenantId, function () {
            $export = Export::findOrFail($this->exportId);
            $export->update(['status' => 'processing']);

            $path = "exports/{$this->tenantId}/customers-{$export->id}.csv";
            Storage::makeDirectory(dirname($path));
            $handle = fopen(Storage::path($path), 'w');
            fputcsv($handle, ['id', 'name', 'email', 'phone', 'company', 'created_at'], escape: '');

            $rows = 0;
            Customer::query()->lazyById(1000)->each(function (Customer $customer) use ($handle, &$rows) {
                fputcsv($handle, [
                    $customer->id,
                    $customer->name,
                    $customer->email,
                    $customer->phone,
                    $customer->company,
                    $customer->created_at?->toIso8601String(),
                ], escape: '');
                $rows++;
            });

            fclose($handle);

            $export->update([
                'status' => 'completed',
                'file_path' => $path,
                'rows' => $rows,
                'finished_at' => now(),
            ]);
        });
    }
}
