<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id', 'user_id', 'type', 'status', 'file_path', 'total_rows',
    'processed_rows', 'failed_rows', 'errors', 'batch_id', 'started_at', 'finished_at',
])]
class Import extends Model
{
    use BelongsToTenant;

    public const MAX_STORED_ERRORS = 200;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'errors' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function progress(): int
    {
        if ($this->total_rows === 0) {
            return $this->status === 'completed' ? 100 : 0;
        }

        return (int) floor(($this->processed_rows / $this->total_rows) * 100);
    }

    /**
     * Append row errors, keeping only the first few hundred.
     *
     * @param  array<int, array{line: int, messages: array<int, string>}>  $errors
     */
    public function addErrors(array $errors): void
    {
        if ($errors === []) {
            return;
        }

        $this->refresh();
        $this->errors = array_slice(array_merge($this->errors ?? [], $errors), 0, self::MAX_STORED_ERRORS);
        $this->save();
    }
}
