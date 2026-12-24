<?php

use App\Http\Controllers\Api\FlowEventController;
use App\Http\Controllers\Api\IngestController;
use App\Http\Controllers\Projects\AlertPreferencesController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\OneClickUnsubscribe;
use Illuminate\Support\Facades\Route;

Route::middleware(['signed:relative', 'throttle:60,1,mail-one-click', OneClickUnsubscribe::class])->group(function () {
    Route::post('mail/preferences/{membership}/{project}', [AlertPreferencesController::class, 'unsubscribe'])
        ->name('alerts.unsubscribe.one-click');
    Route::post('mail/unsubscribe/{destination}', UnsubscribeController::class)
        ->name('mail.unsubscribe.one-click');
});

Route::post('/ingest', IngestController::class)
    ->middleware('laraowl.token');

Route::post('/records', IngestController::class)
    ->middleware('laraowl.token');

Route::post('/flows/events', FlowEventController::class)->middleware('laraowl.token');
Route::post('/flows/health', FlowEventController::class)->middleware('laraowl.token');
