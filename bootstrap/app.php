<?php

use App\Http\Controllers\Api\TraceExportController;
use App\Http\Middleware\CheckOnboarding;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitIngestPayload;
use App\Http\Middleware\SetTeamUrlDefaults;
use App\Http\Middleware\VerifyLaraowlToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// PHP 8.6 emits a create_sid compatibility notice while loading these handlers.
// Load them before Laravel converts the notice to a request exception.
if (PHP_VERSION_ID >= 80600 && PHP_VERSION_ID < 90000) {
    foreach (['File', 'Database', 'CacheBased', 'Cookie', 'Array', 'Null'] as $handler) {
        class_exists('Illuminate\\Session\\'.$handler.'SessionHandler');
    }
    unset($handler);
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::post('/v1/traces', TraceExportController::class)->name('otlp.traces');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        if ($proxy = env('LARAOWL_TRUSTED_PROXY')) {
            $middleware->trustProxies(at: $proxy, headers: Request::HEADER_X_FORWARDED_PROTO);
        }

        $middleware->prepend(LimitIngestPayload::class);
        // Keep the source indentation supplied by the SDK.
        $middleware->trimStrings(except: [
            'records.*.trace.*.code.*', 'records.*.stack.*.code.*',
            '*.trace.*.code.*', '*.stack.*.code.*', 'trace.*.code.*', 'stack.*.code.*',
        ]);
        $middleware->alias([
            'laraowl.token' => VerifyLaraowlToken::class,
        ]);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
            CheckOnboarding::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_token', 'data']);
    })->create();
