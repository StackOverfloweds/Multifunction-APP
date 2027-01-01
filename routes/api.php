<?php

use App\Http\Controllers\AIEngineerController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\ServerMetricsController;
use App\Http\Controllers\ServiceStatusController;
use App\Http\Controllers\StorageController;
use App\Http\Controllers\TradingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes (non-GraphQL)
|--------------------------------------------------------------------------
|
| The /graphql endpoint is automatically registered by the Lighthouse
| package (see config/lighthouse.php), so it does not need to be
| registered manually here.
|
| This file ONLY contains endpoints that are technically not suitable
| for representation as standard GraphQL responses:
|   - file downloads -> StreamedResponse (binary)
|   - AI message streaming -> Server-Sent Events (token-by-token streaming)
|
| All endpoints defined here, except /portfolio, use the auth:api (JWT) middleware,
| NOT the auth (session) middleware used in the previous version.
|
*/

// Halaman depan, satu-satunya jalur di sini yang terbuka tanpa login.
Route::get('/portfolio', PortfolioController::class)->middleware('throttle:60,1');

Route::middleware('auth:api')->group(function () {
    Route::get('/storage/{id}/download', [StorageController::class, 'download'])
        ->name('storage.download');

    Route::post('/ai-engineer/conversations/{conversation}/send', [AIEngineerController::class, 'send'])
        ->name('ai-engineer.send');

    Route::get('/server-metrics', ServerMetricsController::class)->middleware('throttle:60,1');
    Route::get('/services', ServiceStatusController::class)->middleware('throttle:60,1');

    // Bot trading (repo safe-mode). Jalurnya sama dengan API bot, jadi dashboard bot bisa memakainya langsung.
    Route::match(['get', 'post'], '/trading/api/v1/{path}', TradingController::class)
        ->where('path', '[a-z]+(/[a-z]+)?')
        ->middleware('can:trade');
});
