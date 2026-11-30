<?php

namespace App\Jobs;

use App\Models\AuditLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordAuditEntry implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @param  array<string, mixed>  $entry
     */
    public function __construct(public array $entry) {}

    public function handle(): void
    {
        if ($this->entry['tenant_id'] === null) {
            return;
        }

        AuditLog::withoutGlobalScopes()->create($this->entry);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [5, 30, 120];
    }
}
