<?php

use App\Models\Project;
use App\Services\Dependencies\Feed;
use App\Services\Dependencies\Inventory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now('UTC')->setDate(2026, 12, 29)->setTime(10, 23));
    $this->url = 'https://packagist.org/api/security-advisories/?updatedSince=';
    $this->advisory = ['advisoryId' => 'PKSA-one', 'affectedVersions' => '<1.1', 'severity' => 'high'];
    $this->state = fn () => DB::table('dependency_feeds')->where('ecosystem', 'Composer')->sole();
    $this->rows = fn () => DB::table('dependency_advisories')->where('ecosystem', 'Composer');
});

test('hourly updates request only a timestamp and merge by PKSA without replacing siblings or OSV', function () {
    $first = now()->timestamp;
    $second = ['advisoryId' => 'PKSA-two'] + $this->advisory;
    $changed = ['affectedVersions' => '<1.2'] + $this->advisory;
    $delta = ['advisories' => ['qa/test' => [$changed, ['advisoryId' => 'PKSA-three'] + $changed]]];
    Http::fakeSequence()
        ->push(['advisories' => ['qa/test' => [$this->advisory, $second]]])
        ->push($delta)->push($delta);
    DB::table('dependency_advisories')->insert(['ecosystem' => 'Packagist', 'package' => 'qa/test', 'advisory' => 'GHSA-test', 'data' => '{}']);
    Feed::packagist();
    $untouched = ($this->rows)()->where('advisory', 'PKSA-two')->value('id');
    $this->travel(1)->hour();
    Feed::packagist();
    $updated = ($this->rows)()->where('advisory', 'PKSA-one')->value('id');
    $this->travel(1)->hour();
    Feed::packagist();
    expect(($this->rows)()->where('advisory', 'PKSA-one')->value('id'))->toBe($updated);
    $requests = Http::recorded()->map(fn ($pair) => [$pair[0]->method(), $pair[0]->url(), $pair[0]->body()])->all();
    expect($requests)->toBe([
        ['GET', $this->url.'1', ''],
        ['GET', $this->url.($first - 300), ''],
        ['GET', $this->url.($first + 3600 - 300), ''],
    ])->and(($this->rows)()->count())->toBe(3)
        ->and(($this->rows)()->where('advisory', 'PKSA-two')->value('id'))->toBe($untouched)
        ->and(json_decode(($this->rows)()->where('advisory', 'PKSA-one')->value('data'))->constraint)->toBe('<1.2')
        ->and(DB::table('dependency_advisories')->where('ecosystem', 'Packagist')->count())->toBe(1);
});

test('an empty delta advances the checkpoint without rechecking inventories unless recovering', function () {
    Http::fakeSequence()->push(['advisories' => ['qa/test' => [$this->advisory]]])
        ->push(['advisories' => []])->pushStatus(503)->push(['advisories' => []]);
    $items = [['qa/test', '1.0.0', 'direct']];
    $data = ['ecosystem' => 'Packagist', 'instance' => hash('sha256', 'test'), 'digest' => hash('sha256', json_encode($items)), 'items' => $items, 'source' => 'installed'];
    Inventory::receive(Project::factory()->create(), ['timestamp' => time(), 'payload' => ['inventory_v1' => $data]]);
    Feed::packagist();
    DB::table('dependency_instances')->update(['dirty' => false]);
    $this->travel(1)->hour();
    Feed::packagist();
    $cursor = now()->timestamp;
    expect((int) ($this->state)()->cursor)->toBe($cursor)
        ->and((bool) DB::table('dependency_instances')->sole()->dirty)->toBeFalse();
    $this->travel(1)->hour();
    expect(fn () => Feed::packagist())->toThrow(RequestException::class);
    expect((int) ($this->state)()->cursor)->toBe($cursor)->and((bool) ($this->state)()->failed)->toBeTrue();
    $this->travel(1)->hour();
    Feed::packagist();
    expect(Http::recorded()->last()[0]->url())->toBe($this->url.($cursor - 300))
        ->and((bool) DB::table('dependency_instances')->sole()->dirty)->toBeTrue()
        ->and((bool) ($this->state)()->failed)->toBeFalse()->and(($this->rows)()->count())->toBe(1);
});

test('a malformed update rolls back every batch and a partial or empty full response preserves the index', function () {
    $batch = array_map(fn ($i) => ['advisoryId' => 'PKSA-'.$i] + $this->advisory, range(1, 100));
    $batch[] = ['advisoryId' => 'invalid'];
    Http::fakeSequence()->push(['advisories' => ['qa/test' => [$this->advisory]]])
        ->push(['advisories' => ['qa/test' => $batch]])->push(['advisories' => []])
        ->push(['advisories' => ['qa/test' => [$this->advisory]]], 206);
    Feed::packagist();
    $cursor = ($this->state)()->cursor;
    $this->travel(1)->hour();
    foreach ([false, true, true] as $full) {
        expect(fn () => Feed::packagist($full))->toThrow(RuntimeException::class);
        expect(($this->state)()->cursor)->toBe($cursor)->and(($this->rows)()->sole()->advisory)->toBe('PKSA-one');
    }
});

test('weekly and forced reconciliation remove withdrawn advisories even after missing Sunday', function () {
    $new = ['advisories' => ['qa/test' => [['advisoryId' => 'PKSA-two'] + $this->advisory]]];
    Http::fakeSequence()->push(['advisories' => ['qa/test' => [$this->advisory]]])->push($new)->push($new);
    Feed::packagist();
    $this->travel(6)->days();
    Feed::packagist();
    expect(($this->rows)()->sole()->advisory)->toBe('PKSA-two');
    $this->artisan('dependencies:packagist --full')->assertSuccessful();
    Http::assertSentCount(3);
    Http::assertNotSent(fn ($request) => $request->url() !== $this->url.'1');
});

test('manual refresh refuses to overlap a worker without invalidating a good snapshot', function () {
    Http::fakeSequence()->push(['advisories' => ['qa/test' => [$this->advisory]]]);
    Feed::packagist();
    Cache::lock('dependencies:packagist:refresh', 600)->get(function () {
        expect(fn () => Feed::packagist(true))->toThrow(RuntimeException::class, 'already in progress');
    });
    Http::assertSentCount(1);
    expect((bool) ($this->state)()->failed)->toBeFalse();
});
