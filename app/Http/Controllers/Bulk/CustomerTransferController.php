<?php

namespace App\Http\Controllers\Bulk;

use App\Http\Controllers\Controller;
use App\Jobs\ExportCustomers;
use App\Jobs\Imports\StartCustomerImport;
use App\Models\Export;
use App\Models\Import;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class CustomerTransferController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.manage', except: ['download']),
            new Middleware('feature:bulk_import', only: ['import']),
        ];
    }

    /**
     * Accept a CSV file and process it in the background.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:10240']]);

        $tenantId = $request->user()->tenant_id;
        $path = $request->file('file')->storeAs("imports/{$tenantId}", Str::uuid().'.csv');

        $import = Import::create([
            'user_id' => $request->user()->id,
            'type' => 'customers',
            'file_path' => $path,
        ]);

        StartCustomerImport::dispatch($import->id)->afterCommit();

        return response()->json(['data' => $this->importPayload($import->refresh())], Response::HTTP_ACCEPTED);
    }

    public function showImport(Import $import): JsonResponse
    {
        return response()->json(['data' => $this->importPayload($import)]);
    }

    public function export(Request $request): JsonResponse
    {
        $export = Export::create(['user_id' => $request->user()->id, 'type' => 'customers']);

        ExportCustomers::dispatch($export->id, $request->user()->tenant_id)->afterCommit();

        return response()->json(['data' => $this->exportPayload($export->refresh())], Response::HTTP_ACCEPTED);
    }

    public function showExport(Export $export): JsonResponse
    {
        return response()->json(['data' => $this->exportPayload($export)]);
    }

    /**
     * Download through a short-lived signed link, so the file can be fetched without a token.
     */
    public function download(Export $export): BinaryFileResponse
    {
        abort_unless($export->status === 'completed' && $export->file_path, Response::HTTP_NOT_FOUND);

        return response()->download(Storage::path($export->file_path), "customers-{$export->id}.csv");
    }

    /**
     * @return array<string, mixed>
     */
    private function importPayload(Import $import): array
    {
        return [
            'id' => $import->id,
            'status' => $import->status,
            'progress' => $import->progress(),
            'total_rows' => $import->total_rows,
            'processed_rows' => $import->processed_rows,
            'failed_rows' => $import->failed_rows,
            'errors' => $import->errors ?? [],
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function exportPayload(Export $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status,
            'rows' => $export->rows,
            'download_url' => $export->status === 'completed'
                ? URL::temporarySignedRoute('exports.download', now()->addMinutes(15), ['export' => $export->id])
                : null,
            'finished_at' => $export->finished_at?->toIso8601String(),
        ];
    }
}
