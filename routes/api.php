<?php

use App\Http\Controllers\Api\Internal\AmoAccountApiController;
use App\Http\Controllers\Api\Internal\DashboardApiController;
use App\Http\Controllers\Widget\AmoTaskOverdueDashboardController;
use Illuminate\Support\Facades\Route;

// A public widget export uses its installation key, without third-party session cookies.
Route::post('/widgets/amo/{publicKey}/task-overdue-dashboard-v2/export', [AmoTaskOverdueDashboardController::class, 'exportV2Tab'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.export-tab');

Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::middleware('auth')->prefix('internal')->group(function (): void {
    Route::get('/amo-accounts', [AmoAccountApiController::class, 'index']);
    Route::get('/amo-accounts/{amo_account}/users', [AmoAccountApiController::class, 'users']);
    Route::get('/amo-accounts/{amo_account}/roles', [AmoAccountApiController::class, 'roles']);
    Route::post('/amo-accounts/{amo_account}/sync-users', [AmoAccountApiController::class, 'syncUsers']);
    Route::post('/amo-accounts/{amo_account}/test-connection', [AmoAccountApiController::class, 'testConnection']);
    Route::get('/dashboard/summary', [DashboardApiController::class, 'summary']);
});
