<?php

use Illuminate\Support\Facades\Route;
use Modules\Assistant\Controllers\ActionController;
use Modules\Assistant\Controllers\ConversationController;
use Modules\Assistant\Controllers\TurnController;
use Modules\Assistant\Middleware\AuthenticateService;
use Modules\Assistant\Middleware\AuthenticateTurn;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;

// The dashboard, with the user's normal session.
Route::middleware(['auth:api', InitializeTenancyByRequestData::class])->group(function () {
    Route::get('/status', [ConversationController::class, 'status']);
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::get('/conversations/{id}', [ConversationController::class, 'show']);
    Route::delete('/conversations/{id}', [ConversationController::class, 'destroy']);
    Route::post('/messages', [ConversationController::class, 'send'])->middleware('throttle:20,1');

    // Only the user's own login reaches these. The turn token below does not.
    Route::post('/actions/{id}/confirm', [ActionController::class, 'confirm'])->middleware('throttle:20,1');
    Route::post('/actions/{id}/cancel', [ActionController::class, 'cancel'])->middleware('throttle:20,1');
});

// The assistant service, outside any turn: fixed text only.
Route::get('/prompt', [TurnController::class, 'prompt'])->middleware(AuthenticateService::class);

// The assistant service, inside one turn. The turn token opens these routes and nothing else.
Route::middleware([AuthenticateService::class, AuthenticateTurn::class])->prefix('turn')->group(function () {
    Route::get('/', [TurnController::class, 'context']);
    Route::get('/files/{file}', [TurnController::class, 'file']);
    Route::post('/files/read', [TurnController::class, 'read']);
    Route::post('/files/fill', [TurnController::class, 'fill']);
    Route::post('/understood', [TurnController::class, 'understood']);
    Route::post('/tools/{tool}', [TurnController::class, 'tool']);
    Route::post('/finish', [TurnController::class, 'finish']);
});
