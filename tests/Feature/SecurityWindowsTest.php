<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\SecurityBehavior;
use App\Services\SecurityService;
use App\Services\SecurityWindows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('HTTP and SDK observations are counted once in either delivery order', function (string $order) {
    $p = Project::factory()->create();
    $service = app(SecurityService::class);
    $hits = [];
    foreach ([403, 403, 403, 403, 403, 429, 429, 429] as $i => $code) {
        $base = ['ip' => '192.0.2.70', 'trace_id' => bin2hex(random_bytes(16))];
        $req = $base + ['t' => 'request', 'url' => '/action/'.$i, 'status_code' => $code];
        $evt = $base + ['t' => 'security-event', 'security_event' => $code === 403 ? 'authorization.denied' : 'api.rate_limited'];
        $batches = match ($order) {
            'combined' => [[$evt, $req]],
            'http' => [[$req], [$evt]],
            'sdk' => [[$evt], [$req]],
        };
        foreach ($batches as $batch) {
            foreach ($service->prepare($p, $batch, false) as $hit) {
                $hits[] = [$i, $hit['threats'][0]['type']];
            }
        }
    }
    expect($hits)->toBe([[7, 'access_burst']]);
})->with(['combined', 'http', 'sdk']);

test('late and invalid outcomes do not create a current burst', function () {
    $p = Project::factory()->create();
    $events = [];
    foreach ([5400, 4800, 4200, 3600, 3000, 2400, 1800, 1200, 600, 0, -3600] as $age) {
        $events[] = ['t' => 'security-event', 'security_event' => 'auth.login_failed', 'subject_key' => str_repeat('a', 64), 'timestamp' => now()->timestamp - $age];
    }
    expect(app(SecurityService::class)->prepare($p, $events, false))->toBe([]);
    $this->travel(6)->minutes();
    SecurityWindows::prune();
    expect(DB::table('security_windows')->where('expires_at', '<=', now()->timestamp)->count())->toBe(0);
});

test('rolled back retries and committed replays count only once independently of cache', function () {
    $p = Project::factory()->create();
    $service = app(IngestService::class);
    $batch = (string) Str::uuid();
    $rows = [];
    foreach (range(1, 6) as $i) {
        $rows[] = ['t' => 'security-event', 'security_event' => 'auth.login_failed', 'subject_key' => str_repeat('a', 64), 'event_id' => (string) Str::uuid()];
    }
    DB::beginTransaction();
    try {
        $service->ingest($p, $rows, $batch);
    } finally {
        DB::rollBack();
    }
    $service->ingest($p, $rows, $batch);
    $service->ingest($p, $rows, $batch);
    expect($p->records()->count())->toBe(6)->and($p->issues()->count())->toBe(0);
});

test('a competing cache lock cannot silently discard a login result', function () {
    $actor = str_repeat('e', 64);
    $behavior = app(SecurityBehavior::class);
    $lock = cache()->lock('sec3:'.hash('sha256', 'test:account:'.$actor).':lock', 5);
    $lock->get();
    try {
        foreach (range(1, 10) as $i) {
            $result = $behavior->evaluate('test', null, $actor, 'auth.login_failed', null, false, 'balanced');
        }
        expect($result[0])->toBe('login_burst');
    } finally {
        $lock->release();
    }
});
