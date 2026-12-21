<?php

use Illuminate\Support\Facades\Route;
use Modules\User\Controllers\UserController;
use App\Events\ConnectionTestEvent;
use App\Http\Controllers\TwilioVoiceController;

Route::get('/', function () {
    return view('welcome');
});

// Health check endpoint
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now(),
        'service' => 'constrix-api'
    ]);
})->withoutMiddleware([
    // Health checks run every few seconds; with the database session driver each
    // one inserted a row into `sessions` (up to 1.5s on production).
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
]);

// Production timings (perf:top as JSON), guarded by the X-Perf-Token header.
Route::get('/perf/report', \App\Http\Controllers\PerformanceReportController::class)
    ->middleware('throttle:30,1')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ]);

// WebSocket connection test — no auth, no tenancy required
Route::get('/test-broadcast', function () {
    event(new ConnectionTestEvent('Hello from Reverb! Connection is working.'));
    return response()->json(['status' => 'event fired', 'timestamp' => now()]);
});

// Get user companies by email - No tenant initialization required

// Twilio voice webhook (public, no auth — Twilio calls this)
Route::post('/twilio/voice', [TwilioVoiceController::class, 'handleIncoming']);

// Outbound voice call (add your auth middleware if needed)
Route::post('/api/twilio/voice/call', [TwilioVoiceController::class, 'call']);
