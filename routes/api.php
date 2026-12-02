<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Billing\PlanController;
use App\Http\Controllers\Bulk\CustomerTransferController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebhookEndpointController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => response()->json(['pong' => true]));

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:api')->group(function () {
        Route::post('refresh', [AuthController::class, 'refresh']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

Route::middleware(['auth:api', 'tenant'])->group(function () {
    Route::post('customers/import', [CustomerTransferController::class, 'import']);
    Route::post('customers/export', [CustomerTransferController::class, 'export']);
    Route::get('imports/{import}', [CustomerTransferController::class, 'showImport']);
    Route::get('exports/{export}', [CustomerTransferController::class, 'showExport']);

    Route::apiResource('customers', CustomerController::class);
    Route::apiResource('users', UserController::class);
    Route::get('roles', [RoleController::class, 'index']);
    Route::get('audit-logs', [AuditLogController::class, 'index']);

    Route::apiResource('webhooks', WebhookEndpointController::class);
    Route::get('webhooks/{webhook}/deliveries', [WebhookEndpointController::class, 'deliveries']);

    Route::get('billing/plan', [PlanController::class, 'show']);
    Route::put('billing/plan', [PlanController::class, 'update']);
});

Route::get('exports/{export}/download', [CustomerTransferController::class, 'download'])
    ->middleware('signed')
    ->name('exports.download');
