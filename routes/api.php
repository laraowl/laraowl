<?php

use App\Http\Controllers\Api\FlowEventController;
use App\Http\Controllers\Api\IngestController;
use Illuminate\Support\Facades\Route;

Route::post('/ingest', IngestController::class)
    ->middleware('laraowl.token');

Route::post('/records', IngestController::class)
    ->middleware('laraowl.token');

Route::post('/flows/events', FlowEventController::class)->middleware('laraowl.token');
Route::post('/flows/health', FlowEventController::class)->middleware('laraowl.token');
