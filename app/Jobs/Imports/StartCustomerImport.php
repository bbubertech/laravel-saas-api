<?php

namespace App\Jobs\Imports;

use App\Models\Import;
use Generator;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use SplFileObject;
use Throwable;

/**
 * Reads the uploaded CSV and fans it out into chunk jobs on the bulk queue.
 */
class StartCustomerImport implements ShouldQueue
{
    use Queueable;

    public const CHUNK_SIZE = 500;

    public function __construct(public int $importId)
    {
        $this->onQueue('bulk');
    }

    public function handle(): void
    {
        $import = Import::withoutGlobalScopes()->findOrFail($this->importId);
        $import->update(['status' => 'processing', 'started_at' => now()]);

        $jobs = [];
        $total = 0;

        foreach ($this->chunks(Storage::path($import->file_path)) as $rows) {
            $total += count($rows);
            $jobs[] = new ImportCustomerChunk($import->id, $import->tenant_id, $rows);
        }

        $import->update(['total_rows' => $total]);

        if ($jobs === []) {
            $import->update(['status' => 'completed', 'finished_at' => now()]);

            return;
        }

        $importId = $import->id;

        $batch = Bus::batch($jobs)
            ->name("customer-import-{$importId}")
            ->onQueue('bulk')
            ->allowFailures()
            ->finally(function (Batch $batch) use ($importId) {
                Import::withoutGlobalScopes()->whereKey($importId)->update([
                    'status' => $batch->failedJobs > 0 ? 'failed' : 'completed',
                    'finished_at' => now(),
                ]);
            })
            ->dispatch();

        $import->update(['batch_id' => $batch->id]);
    }

    public function failed(Throwable $e): void
    {
        Import::withoutGlobalScopes()->whereKey($this->importId)->update([
            'status' => 'failed',
            'errors' => [['line' => 0, 'messages' => [$e->getMessage()]]],
            'finished_at' => now(),
        ]);
    }

    /**
     * Yield the CSV in chunks of rows keyed by header, each with its line number.
     *
     * @return Generator<int, array<int, array{line: int, data: array<string, string>}>>
     */
    private function chunks(string $path): Generator
    {
        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl(',', '"', '');

        $header = null;
        $chunk = [];

        foreach ($file as $index => $row) {
            if ($row === [null] || $row === false) {
                continue;
            }

            if ($header === null) {
                $header = array_map(fn ($h) => strtolower(trim((string) $h, " \t\n\r\0\x0B\u{FEFF}")), $row);

                continue;
            }

            $chunk[] = [
                'line' => $index + 1,
                'data' => array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), '')),
            ];

            if (count($chunk) === self::CHUNK_SIZE) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }
}
