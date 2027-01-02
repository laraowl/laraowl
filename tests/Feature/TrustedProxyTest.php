<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/request', fn () => [
        'scheme' => request()->getScheme(),
        'host' => request()->getHost(),
        'ip' => request()->ip(),
    ]);
});

test('only the forwarded scheme is trusted from the configured proxy', function () {
    config(['laraowl.trusted_proxy' => '*']);
    app()->getProvider(AppServiceProvider::class)->boot();

    $this->get('http://localhost/_test/request', [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'other.example.com',
        'X-Forwarded-For' => '203.0.113.10',
    ])->assertExactJson(['scheme' => 'https', 'host' => 'localhost', 'ip' => '127.0.0.1']);
});

test('forwarded headers are ignored without a configured proxy', function () {
    $this->get('http://localhost/_test/request', ['X-Forwarded-Proto' => 'https'])
        ->assertJsonPath('scheme', 'http');
});
