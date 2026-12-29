<?php

use App\Models\Project;
use App\Services\Dependencies\Inventory;
use App\Services\Dependencies\Lifecycle;
use App\Services\Dependencies\Matcher;
use App\Services\Dependencies\Monitor;
use App\Services\Dependencies\ReleaseSources;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

function releaseIndex(string $product, string $line, ?string $end, string $latest): array
{
    return ['generated_at' => now()->toAtomString(), 'result' => ['name' => $product, 'releases' => [[
        'name' => $line, 'releaseDate' => now()->subYears(3)->toDateString(),
        'isEol' => $end !== null && $end < today()->toDateString(), 'eolFrom' => $end, 'isMaintained' => $end === null,
        'latest' => ['name' => $latest],
    ]]]];
}

function productMetadata(string $product, string $end = 'false'): string
{
    $start = now()->subYears(2)->toDateString();

    return <<<YAML
    ---
    permalink: /$product
    releases:
      - releaseCycle: "42.6"
        releaseDate: $start
        eol: $end
        latest: "42.6.5"
    ---
    YAML;
}

test('an unreachable API falls back for the entire run and resets on the next run', function () {
    Http::preventStrayRequests();
    $api = Http::sequence()->pushFailedConnection('SSL connection timeout')
        ->push(releaseIndex('php', '42.6', now()->addYear()->toDateString(), '42.6.6'));
    $date = ['Date' => now()->toRfc7231String()];
    $urls = ['https://endoflife.date/*' => $api];
    foreach (array_keys(ReleaseSources::OFFICIAL) as $product) {
        $urls["https://raw.githubusercontent.com/endoflife-date/endoflife.date/master/products/$product.md"] =
            Http::response(productMetadata($product, now()->addYear()->toDateString()), 200, $date);
    }
    Http::fake($urls);
    $sources = new ReleaseSources;
    foreach (array_keys(ReleaseSources::OFFICIAL) as $product) {
        Lifecycle::sync($product, 'endoflife.date', true, $sources);
        expect($sources->usingRepository())->toBeTrue();
    }
    $lookup = fn () => (new Lifecycle)->lookup('Packagist', 'php', '42.6.1');
    expect($lookup())->toMatchArray(['latest' => '42.6.5', 'status' => 'Supported']);
    $this->travel(25)->hours();
    Lifecycle::sync('php', 'endoflife.date', true);
    expect($lookup()['latest'])->toBe('42.6.6');
});

test('an invalid repository response never replaces a known good snapshot', function () {
    Http::preventStrayRequests();
    $headers = ['Date' => now()->toRfc7231String()];
    Http::fake([
        'https://endoflife.date/*' => Http::response([], 429),
        'https://raw.githubusercontent.com/*' => Http::sequence()
            ->push(productMetadata('go'), 200, $headers)
            ->push(productMetadata('php'), 200, $headers)
            ->push(productMetadata('go', '2035-02-31'), 200, $headers)
            ->push(productMetadata('go'), 200, ['Date' => now()->subDays(8)->toRfc7231String()]),
    ]);
    $sync = fn () => Lifecycle::sync('go', 'endoflife.date', false);
    $lookup = fn () => (new Lifecycle)->lookup('Go', 'stdlib', '42.6.1');
    $sync();
    expect($lookup())->toMatchArray(['status' => 'Supported', 'until' => null]);
    for ($i = 0; $i < 3; $i++) {
        expect($sync)->toThrow(UnexpectedValueException::class);
        expect($lookup())->toMatchArray(['status' => 'Stale', 'latest' => '42.6.5']);
    }
});

test('an outage of both endpoints preserves the prior data until the API recovers', function () {
    Http::preventStrayRequests();
    $sequence = Http::sequence()
        ->push(releaseIndex('php', '42.6', now()->addYear()->toDateString(), '42.6.5'))
        ->pushFailedConnection()
        ->push(releaseIndex('php', '42.6', now()->addYear()->toDateString(), '42.6.6'));
    Http::fake([
        'https://endoflife.date/api/v1/products/php' => $sequence,
        'https://raw.githubusercontent.com/*' => Http::sequence()->pushFailedConnection()->pushFailedConnection(),
    ]);
    $sync = fn () => Lifecycle::sync('php', 'endoflife.date', true);
    $lookup = fn () => (new Lifecycle)->lookup('Packagist', 'php', '42.6.1');
    $sync();
    expect($lookup())->toMatchArray(['fresh' => true, 'latest' => '42.6.5']);
    $this->travel(25)->hours();
    expect($sync)->toThrow(ConnectionException::class);
    expect($lookup())->toMatchArray(['status' => 'Stale', 'latest' => '42.6.5']);
    $this->travel(1)->hour();
    $sync();
    expect($lookup())->toMatchArray(['fresh' => true, 'latest' => '42.6.6']);
});

test('new series are discovered with no network during evaluation, and dates remain inclusive in UTC', function () {
    $this->travelTo(now('UTC')->startOfDay()->addHours(2));
    $pkg = [['php', '42.6.1', 'runtime']];
    $scan = fn () => (new Matcher)->scan('Packagist', $pkg)[0];
    Http::preventStrayRequests();
    expect($scan()['lifecycle']['status'])->toBe('Unknown')->and($scan()['findings'])->toBe([]);
    $end = now()->addDays(3)->toDateString();
    Http::fake(['https://endoflife.date/*' => Http::response(releaseIndex('php', '42.6', $end, '42.6.5'))]);
    Lifecycle::sync('php', 'endoflife.date', true);
    Lifecycle::sync('php', 'endoflife.date', true);
    $this->travel(3)->days();
    expect($scan()['lifecycle']['status'])->toBe('Stale')->and($scan()['findings'])->toBe([]);
    Lifecycle::sync('php', 'endoflife.date', true);
    expect($scan()['lifecycle'])->toMatchArray(['status' => 'EOL soon', 'days' => 0, 'latest' => '42.6.5']);
    $this->travel(1)->day();
    expect($scan()['lifecycle']['status'])->toBe('Unsupported');
    Http::assertSentCount(2);
});

test('incomplete and failed updates preserve the last good snapshot and cannot open or close incidents', function () {
    $end = now()->subDay()->toDateString();
    $url = 'https://endoflife.date/api/v1/products/php';
    Http::fake(['https://raw.githubusercontent.com/*' => Http::response([], 503), $url => Http::sequence()->push(releaseIndex('php', '80.2', $end, '80.2.4'))->pushStatus(503)
        ->push(releaseIndex('php', '80.2', '2024-02-31', '80.2.4'))->push(releaseIndex('go', '80.2', $end, '80.2.5'))
        ->push(releaseIndex('php', '80.2', now()->addYear()->toDateString(), '80.2.6'))]);
    $project = Project::factory()->create();
    $send = function ($node) use ($project) {
        Inventory::receive($project, ['timestamp' => microtime(true), 'payload' => ['inventory_v1' => [
            'instance' => hash('sha256', $node), 'digest' => hash('sha256', 'fixture'), 'source' => 'installed',
            'ecosystem' => 'Packagist', 'items' => [['php', '80.2.1', 'runtime']],
        ]]]);
    };
    $sync = fn () => Lifecycle::sync('php', 'endoflife.date', true);
    $sync();
    $send('node');
    app(Monitor::class)->run();
    $issue = $project->issues()->sole();
    expect($issue->type)->toBe('runtime-eol');
    $this->travel(25)->hours();
    foreach ([RequestException::class, UnexpectedValueException::class, UnexpectedValueException::class] as $error) {
        expect($sync)->toThrow($error);
        $row = (new Matcher)->scan('Packagist', [['php', '80.2.1', 'runtime']])[0];
        expect($row['lifecycle'])->toMatchArray(['status' => 'Stale', 'until' => $end])->and($row['findings'])->toBe([]);
        app(Monitor::class)->run();
        expect($issue->refresh()->status)->toBe('open');
    }
    $sync();
    app(Monitor::class)->run();
    expect($issue->refresh()->status)->toBe('resolved');
});

test('official support dates win and quarter-only announcements are never converted to a day', function () {
    $date = now()->addYears(2);
    $html = '<table><tr><th>Security Fixes Until</th></tr><tr><td>57</td><td>PHP</td><td>release</td><td>Q3 '.$date->year.'</td><td>'.$date->format('F jS, Y').'</td></tr></table>';
    Http::fake([ReleaseSources::OFFICIAL['laravel'] => Http::response($html),
        'https://endoflife.date/*' => Http::response(releaseIndex('laravel', '57', now()->subDay()->toDateString(), '57.2.1'))]);
    Lifecycle::sync('laravel', 'endoflife.date', true);
    Lifecycle::sync('laravel', 'official', true);
    $result = (new Lifecycle)->lookup('Packagist', 'laravel/framework', '57.1.0');
    expect($result)->toMatchArray(['until' => $date->toDateString(), 'active' => null, 'latest' => '57.2.1', 'provider' => 'official']);
});

test('native runtimes without a retirement date have no invented deadlines', function () {
    Http::fake([ReleaseSources::OFFICIAL['go'] => Http::response([['stable' => true, 'version' => 'go7.3.2'], ['stable' => true, 'version' => 'go7.2.6']]),
        ReleaseSources::OFFICIAL['rust'] => Http::response("[pkg.rust]\nversion = \"4.19.1 (stable)\"\n")]);
    foreach (['go', 'rust'] as $product) {
        Lifecycle::sync($product, 'official', true);
    }
    foreach ([['Go', 'stdlib', '7.3.2'], ['crates.io', 'rustc', '4.19.1']] as [$eco,$name,$version]) {
        $row = (new Matcher)->scan($eco, [[$name, $version, 'runtime']])[0];
        expect($row['lifecycle'])->toMatchArray(['status' => 'Supported', 'until' => null, 'days' => null, 'latest' => $version])->and($row['findings'])->toBe([]);
    }
    expect((new Lifecycle)->lookup('crates.io', 'stdlib', '7.3.2'))->toBeNull();
});
