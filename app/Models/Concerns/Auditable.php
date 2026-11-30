<?php

namespace App\Models\Concerns;

use App\Jobs\RecordAuditEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Records created, updated and deleted events to the audit log.
 *
 * The write happens on the queue after the surrounding transaction commits,
 * so a rolled back change never shows up in the log.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $model) => static::queueAudit($model, 'created', null, $model->getAttributes()));

        static::updated(function (Model $model) {
            $changes = Arr::except($model->getChanges(), ['updated_at']);

            if ($changes !== []) {
                static::queueAudit($model, 'updated', Arr::only($model->getOriginal(), array_keys($changes)), $changes);
            }
        });

        static::deleted(fn (Model $model) => static::queueAudit($model, 'deleted', $model->getOriginal(), null));
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    protected static function queueAudit(Model $model, string $event, ?array $old, ?array $new): void
    {
        $hidden = array_merge($model->getHidden(), ['created_at', 'updated_at']);

        RecordAuditEntry::dispatch([
            'tenant_id' => $model->getAttribute('tenant_id'),
            'user_id' => auth()->id(),
            'auditable_type' => $model->getMorphClass(),
            'auditable_id' => $model->getKey(),
            'event' => $event,
            'old_values' => $old === null ? null : Arr::except($old, $hidden),
            'new_values' => $new === null ? null : Arr::except($new, $hidden),
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ])->afterCommit();
    }
}
