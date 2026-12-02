<?php

use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AirFaseController;
use App\Http\Controllers\MeteoController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\Internal\ParserJobController;
use App\Http\Controllers\Internal\PartialSyncResultController;
use App\Http\Controllers\Internal\SyncResultController;
use App\Http\Controllers\Internal\SyncRunController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::post('/auth/login', [AccountController::class, 'login'])->middleware('throttle:10,1');
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/meteo', [MeteoController::class, 'show']);
    Route::post('/meteo', [MeteoController::class, 'store'])->middleware('throttle:10,1,meteo:');
    Route::post('/meteo/refresh', [MeteoController::class, 'refresh'])->middleware('throttle:10,1,meteo:');
    Route::get('/meteo/lists', [MeteoController::class, 'lists']);
    Route::post('/meteo/templates', [MeteoController::class, 'storeTemplate']);
    Route::put('/meteo/templates/{id}', [MeteoController::class, 'updateTemplate'])->whereNumber('id');
    Route::delete('/meteo/templates/{id}', [MeteoController::class, 'destroyTemplate'])->whereNumber('id');
    Route::get('/pilot-checks', [\App\Http\Controllers\PilotCheckController::class, 'index']);
    Route::post('/pilot-checks/refresh', [\App\Http\Controllers\PilotCheckController::class, 'refresh'])->middleware('throttle:10,1');
    Route::post('/pilot-checks/confirm-certificate', [\App\Http\Controllers\PilotCheckController::class, 'confirmCertificate'])->middleware('throttle:10,1');
    Route::patch('/pilot-checks/settings', [\App\Http\Controllers\PilotCheckController::class, 'settings']);
    Route::post('/pilot-checks', [\App\Http\Controllers\PilotCheckController::class, 'store']);
    Route::patch('/pilot-checks/{id}', [\App\Http\Controllers\PilotCheckController::class, 'update'])->whereNumber('id');
    Route::delete('/pilot-checks/{id}', [\App\Http\Controllers\PilotCheckController::class, 'destroy'])->whereNumber('id');
    Route::get('/flight-time/metadata', [\App\Http\Controllers\FlightTimeController::class, 'metadata']);
    Route::get('/flight-time', [\App\Http\Controllers\FlightTimeController::class, 'index']);
    Route::patch('/flight-time/opening-balance', [\App\Http\Controllers\FlightTimeController::class, 'saveOpeningBalance'])->middleware('throttle:20,1');
    Route::get('/statistics', [\App\Http\Controllers\FlightStatisticsController::class, 'index']);
    Route::get('/statistics/reports/{flightReport}/file', [\App\Http\Controllers\FlightStatisticsController::class, 'download']);
    Route::get('/statistics/reports/{flightReport}', [\App\Http\Controllers\FlightStatisticsController::class, 'show']);
    Route::get('/account', [AccountController::class, 'me']);
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'show']);
    Route::patch('/notifications', [\App\Http\Controllers\NotificationController::class, 'update']);
    Route::post('/notifications/devices', [\App\Http\Controllers\NotificationController::class, 'subscribe'])->middleware('throttle:10,1');
    Route::delete('/notifications/devices/{device}', [\App\Http\Controllers\NotificationController::class, 'destroy'])->whereNumber('device');
    Route::post('/notifications/devices/{device}/test', [\App\Http\Controllers\NotificationController::class, 'test'])->whereNumber('device')->middleware('throttle:3,1');
    Route::get('/subscription', [\App\Http\Controllers\SubscriptionController::class, 'show']);
    Route::get('/subscription/prices', [\App\Http\Controllers\SubscriptionController::class, 'prices']);
    Route::get('/subscription/upgrade-quote', [\App\Http\Controllers\SubscriptionController::class, 'upgradeQuote']);
    Route::post('/subscription/orders', [\App\Http\Controllers\CheckoutController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/subscription/orders', [\App\Http\Controllers\CheckoutController::class, 'pending']);
    Route::get('/subscription/orders/{order}', [\App\Http\Controllers\CheckoutController::class, 'show'])->whereUuid('order')->middleware('throttle:20,1');
    Route::patch('/admin/subscription/prices/{price}', [\App\Http\Controllers\SubscriptionController::class, 'updatePrice']);
    Route::get('/admin/subscription/payments', [\App\Http\Controllers\SubscriptionController::class, 'history']);
    Route::get('/admin/users/{user}/subscription', [\App\Http\Controllers\SubscriptionController::class, 'adminShow']);
    Route::patch('/admin/users/{user}/subscription/tier', [\App\Http\Controllers\SubscriptionController::class, 'changeTier']);
    Route::post('/admin/users/{user}/subscription/payments', [\App\Http\Controllers\SubscriptionController::class, 'store']);
    Route::post('/admin/users/{user}/subscription/payments/{payment}/cancel', [\App\Http\Controllers\SubscriptionController::class, 'cancel'])->whereNumber('payment');
    Route::get('/account/photo', [AccountController::class, 'photo']);
    Route::patch('/account', [AccountController::class, 'updateProfile']);
    Route::patch('/account/portal-credentials', [AccountController::class, 'updatePortalCredentials'])->middleware('throttle:6,1');
    Route::post('/auth/logout', [AccountController::class, 'logout']);
    Route::get('/dashboard', [AccountController::class, 'dashboard']);
    Route::get('/workplan', [AccountController::class, 'workplan']);
    Route::post('/workplan/personal-events', [\App\Http\Controllers\PersonalEventController::class, 'store']);
    Route::patch('/workplan/personal-events/{id}', [\App\Http\Controllers\PersonalEventController::class, 'update'])->whereNumber('id');
    Route::delete('/workplan/personal-events/{id}', [\App\Http\Controllers\PersonalEventController::class, 'destroy'])->whereNumber('id');
    Route::get('/change-history', [AccountController::class, 'changeHistory']);
    Route::get('/change-history/pending-count', [AccountController::class, 'pendingChanges']);
    Route::post('/change-history/{event}/acknowledge', [AccountController::class, 'acknowledgeChange'])->whereNumber('event');
    foreach (['airfase', 'green-zone', 'rrj-express'] as $report) {
        Route::get('/'.$report, [AirFaseController::class, 'index'])->defaults('report', $report);
        Route::get('/'.$report.'/metadata', [AirFaseController::class, 'metadata'])->defaults('report', $report);
        Route::post('/'.$report.'/import', [AirFaseController::class, 'import'])->defaults('report', $report)->middleware('throttle:10,1');
    }
    Route::get('/workplan/flights/{flightSegment}/documents/{type}', [AccountController::class, 'flightDocument'])->whereIn('type', ['epz', 'ofp']);
    Route::get('/workplan/flights/{flightSegment}', [AccountController::class, 'flight']);
    Route::get('/admin/users', [AdminUserController::class, 'index']);
    Route::get('/admin/users/filters', [AdminUserController::class, 'filters']);
    Route::get('/admin/pilot-roles', [AdminUserController::class, 'pilotRoles']);
    Route::get('/admin/flight-units', [AdminUserController::class, 'flightUnits']);
    Route::patch('/admin/users/{user}', [AdminUserController::class, 'update']);
    Route::get('/admin/permissions', [RoleController::class, 'permissions']);
    Route::get('/admin/roles', [RoleController::class, 'index']);
    Route::post('/admin/roles', [RoleController::class, 'store']);
    Route::patch('/admin/roles/{role}', [RoleController::class, 'update']);
    Route::delete('/admin/roles/{role}', [RoleController::class, 'destroy']);
});

Route::prefix('internal')
    ->middleware('internal.api')
    ->group(function () {
        Route::get('/monitor/health', \App\Http\Controllers\Internal\MonitorHealthController::class)
            ->withoutMiddleware('throttle:api')->middleware('throttle:monitor');
        Route::post('/parser-nodes/heartbeat', \App\Http\Controllers\Internal\ParserNodeController::class)
            ->withoutMiddleware('throttle:api')->middleware('throttle:monitor');
        Route::post('/sync-runs/{syncRun}/flight-time', [\App\Http\Controllers\Internal\FlightTimeSyncController::class, 'store']);
        Route::post('/sync-runs/{syncRun}/flight-report', [\App\Http\Controllers\Internal\FlightReportController::class, 'store']);
        Route::post('/sync-runs/{syncRun}/checks', [\App\Http\Controllers\Internal\PilotCheckSyncController::class, 'store']);
        Route::post('/sync-runs/{syncRun}/documents', [\App\Http\Controllers\Internal\FlightDocumentController::class, 'store']);
        Route::post('/sync-runs/start', [SyncRunController::class, 'start']);
        Route::post('/sync-runs/{syncRun}/finish', [SyncRunController::class, 'finish']);
        Route::post('/sync-runs/{syncRun}/log', [SyncRunController::class, 'log']);
        Route::post('/sync-runs/{syncRun}/partial-result', [PartialSyncResultController::class, 'store']);
        Route::post('/parser-jobs/claim', [ParserJobController::class, 'claim']);
        Route::post('/parser-jobs/{syncRun}/heartbeat', [ParserJobController::class, 'heartbeat']);
        Route::post('/sync-result', [SyncResultController::class, 'store']);
    });

Route::match(['GET', 'POST'], '/telegram/webhook', TelegramWebhookController::class)
    ->middleware(\App\Http\Middleware\BotHubWebhook::class.':services.telegram_bot.token');
Route::post('/payments/yookassa/{mode}', [\App\Http\Controllers\CheckoutController::class, 'webhook'])->whereIn('mode', ['live']);
Route::match(['GET', 'POST'], '/telegram/monitor/webhook', \App\Http\Controllers\MonitorWebhookController::class)
    ->withoutMiddleware('throttle:api')->middleware(['throttle:monitor', \App\Http\Middleware\BotHubWebhook::class.':monitor.token']);
Route::get('/calendar/{token}.ics', [CalendarFeedController::class, 'show']);

Route::middleware(\App\Http\Middleware\AuthenticateNpdApi::class)->prefix('npd')->group(function () {
    Route::get('/payments', [\App\Http\Controllers\NpdController::class, 'index']);
    Route::post('/receipts', [\App\Http\Controllers\NpdController::class, 'store']);
});
