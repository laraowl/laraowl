<?php

use App\Models\Project;
use App\Services\SecurityBehavior;
use App\Services\SecurityPolicy;
use App\Services\SecurityService;
use App\Support\NativeBatch;
use Illuminate\Validation\ValidationException;

test('security checks keep ordinary requests quiet and isolate masked clients', function () {
    $p = Project::factory()->create();
    $s = app(SecurityService::class);
    foreach (['robots.txt', 'index.php', 'downloads/setup.exe', 'license.txt'] as $path) {
        expect($s->inspectRequest($p, ['url' => 'https://example.test/'.$path, 'headers' => ['User-Agent' => ['python-requests'], 'Referer' => ['https://example.test/file.txt']],
            'query' => ['q' => 'Order by 1', 'code' => base64_encode('ordinary message'), 'hex' => str_repeat('ad', 24)]]))->toBeNull();
    }
    foreach (range(1, 15) as $i) {
        expect($s->inspectRequest($p, ['status_code' => 404]))->toBeNull();
    }
    foreach (['unknown', null, '[REDACTED]', '0.0.0.0'] as $ip) {
        $record = $p->records()->create(['type' => 'request', 'created_at' => now(), 'payload' => ['ip' => $ip, 'url' => '/read?file=../sample']]);
        $s->analyze($p, $record);
        expect($record->payload['_security_score'])->toBe(50)->and($record->payload['_security_reputation'])->toBeNull()->and($record->payload['_security_risk'])->toBe('medium');
    }
});

test('security windows expire each contribution independently and deduplicate mirrored fields', function () {
    $p = Project::factory()->create();
    $s = app(SecurityService::class);
    $this->freezeTime();
    $sample = ['ip' => '192.0.2.33', 'url' => 'https://example.test/?file=https%3A%2F%2Fstatic.invalid%2Fsample.txt', 'query' => ['file' => 'https://static.invalid/sample.txt']];
    $run = function ($data) use ($p, $s) {
        $r = $p->records()->create(['type' => 'request', 'created_at' => now(), 'payload' => $data]);
        $s->analyze($p, $r);

        return $r->refresh();
    };
    $first = $run($sample);
    expect($first->payload['_security_score'])->toBe(50)->and($first->payload['_security_threats'])->toHaveCount(1);
    $this->travel(12)->hours();
    $second = $run($sample);
    expect($second->issue_id)->toBe($first->issue_id)->and($second->payload['_security_reputation'])->toBe(100);
    $this->travel(13)->hours();
    expect($run(['ip' => $sample['ip'], 'url' => '/read?file=../sample'])->payload['_security_reputation'])->toBe(100);
    $this->travel(25)->hours();
    expect($run($sample)->payload['_security_reputation'])->toBe(50);
    $other = $run(['ip' => $sample['ip'], 'url' => '/read?file=../sample']);
    expect($other->issue_id)->not->toBe($first->issue_id)->and($other->payload['_security_reputation'])->toBe(100);
    expect($run(['ip' => '192.0.2.34'] + $sample)->payload['_security_reputation'])->toBe(50);
    $missing = ['ip' => $sample['ip'], 'status_code' => 404];
    foreach (range(1, 10) as $i) {
        expect($s->inspectRequest($p, $missing))->toBeNull();
    }
    expect($s->inspectRequest($p, $missing))->toBeNull();
    $this->travel(61)->seconds();
    expect($s->inspectRequest($p, $missing))->toBeNull();
});

test('encoded evidence is detected once and scores are bounded', function () {
    $p = Project::factory()->create();
    $s = app(SecurityService::class);
    foreach ([base64_encode('../sample'), bin2hex('../sample')] as $value) {
        expect($s->inspectRequest($p, ['payload' => ['path' => $value]])['score'])->toBe(50);
    }
    expect($s->inspectRequest($p, ['query' => ['id' => "' OR 1=1"]])['score'])->toBe(40);
    expect($s->inspectRequest($p, ['url' => '/robots.txt?file=../sample', 'payload' => ['path' => 'php://filter'], 'headers' => ['User-Agent' => ['nikto']]])['score'])->toBe(95);
});

test('legacy reconciliation is scoped, repeatable and leaves mixed or incomplete histories untouched', function () {
    $project = Project::factory()->create();
    $other = Project::factory()->create();
    $payload = ['url' => 'https://example.test/robots.txt', 'status_code' => 200, 'method' => 'GET', '_security_threats' => [['source' => 'url', 'type' => 'lfi_rfi', 'pattern' => '/https?:\/\/.*\.(txt|php|exe)/i']]];
    foreach ([$project, $project, $project, $other] as $i => $p) {
        $issues[$i] = $issue = $p->issues()->create(['hash' => md5("legacy$i"), 'type' => 'security', 'title' => 'Security Issue: MEDIUM Risk from unknown', 'message' => 'Cumulative Threat Score: 50. Detected: lfi_rfi', 'status' => 'open', 'occurrences_count' => in_array($i, [1, 2]) ? 2 : 1]);
        foreach ($i === 1 ? [$payload, ['query' => ['path' => '../sample']] + $payload] : [$payload] as $row) {
            $p->records()->create(['issue_id' => $issue->id, 'type' => 'request', 'created_at' => now(), 'payload' => $row]);
        }
    }
    $cmd = "laraowl:review-security $project->id";
    $this->artisan($cmd)->assertSuccessful();
    expect($issues[0]->refresh()->status)->toBe('open');
    $this->artisan($cmd.' --apply')->assertSuccessful();
    $this->artisan($cmd.' --apply')->assertSuccessful();
    expect($issues[0]->refresh()->status)->toBe('resolved')->and($issues[0]->activities()->count())->toBe(1)
        ->and($issues[0]->records()->first()->payload)->toBe($payload);
    foreach (array_slice($issues, 1) as $issue) {
        expect($issue->refresh()->status)->toBe('open');
    }
});

test('bounded security observations never classify normal traffic as an attack', function () {
    $p = Project::factory()->create();
    $service = app(SecurityService::class);
    $data = ['ip' => '192.0.2.9', 'method' => 'GET'];
    foreach (range(1, 50) as $i) {
        foreach (['/images/logo.png', '/robots.txt', '/index.php', '/article/'.$i, '/docs/config.env-example'] as $path) {
            expect($service->inspectRequest($p, $data + ['url' => $path, 'status_code' => 404, 'headers' => []]))->toBeNull();
        }
    }
    foreach ([['headers' => ['user-agent' => ['nikto']]], ['url' => 'https://example.org/robots.txt'], ['query' => ['q' => 'how to use <script> in editor']], ['payload' => ['comment' => 'show an alert() prompt()']], ['status_code' => 429]] as $payload) {
        expect($service->inspectRequest($p, $payload))->toBeNull();
    }
    $records = [['t' => 'request', '_security_score' => 100, '_security_threats' => ['fake'], '_security_actor' => 'fake', '_security_risk' => 'critical']];
    expect($service->prepare($p, $records, false))->toBe([])->and($records)->toBe([['t' => 'request']]);
    $raw = ['t' => 'security-event', 'security_event' => 'auth.login_failed', 'password' => 'secret', 'payload' => ['token' => 'hidden'], 'subject_key' => 'non-digest'];
    expect(NativeBatch::records([$raw])[0])->toBe(['t' => 'security-event', 'security_event' => 'auth.login_failed']);
    expect(fn () => NativeBatch::records([['t' => 'security-event', 'security_event' => 'invalid']]))->toThrow(ValidationException::class);
});

test('distinct corroborated behavior opens one transient issue with recovery and no automatic blocking', function () {
    $this->freezeTime();
    $p = Project::factory()->create();
    $service = app(SecurityService::class);
    $actor = ['ip' => '192.0.2.31'];
    foreach (range(1, 10) as $i) {
        $data = ['status_code' => 404, 'url' => '/missing/'.$i, 'headers' => ['User-Agent' => ['nikto']]] + $actor;
        $r = $p->records()->create(['type' => 'request', 'created_at' => now(), 'payload' => $data]);
        $service->analyze($p, $r);
        expect((bool) $r->issue_id)->toBe($i === 10);
    }
    $issue = $p->issues()->firstOrFail();
    expect($issue->priority)->toBe('medium')->and($issue->security_context['rule'])->toBe('scanner');
    $this->travel(59)->minutes();
    SecurityPolicy::recover();
    expect($issue->refresh()->status)->toBe('open');
    $this->travel(2)->minutes();
    SecurityPolicy::recover();
    expect($issue->refresh()->status)->toBe('resolved')->and($p->records()->count())->toBe(10);
});

test('security windows isolate projects accounts environments and expire after five minutes', function () {
    $this->freezeTime();
    $p = Project::factory()->create();
    $other = Project::factory()->create();
    $send = function ($project, $name, $subject = 'a', $environment = 'prod') {
        $events = [['t' => 'security-event', 'security_event' => $name, 'subject_key' => str_repeat($subject, 64), 'ip' => '192.0.2.21', 'environment' => $environment]];

        return app(SecurityService::class)->prepare($project, $events, false)[0]['score'] ?? null;
    };
    foreach (range(1, 9) as $i) {
        expect($send($p, 'auth.login_failed'))->toBeNull();
    }
    expect($send($other, 'auth.login_failed'))->toBeNull()->and($send($p, 'auth.login_failed', 'b'))->toBeNull()
        ->and($send($p, 'auth.login_failed', 'a', 'test'))->toBeNull()->and($send($p, 'auth.login_failed'))->toBe(50)
        ->and($send($p, 'auth.login_success'))->toBe(80)->and($send($p, 'user.permission_changed', 'b'))->toBeNull()
        ->and($send($p, 'user.permission_changed'))->toBe(100);
    $this->travel(301)->seconds();
    expect($send($p, 'user.permission_changed'))->toBeNull();
    foreach (range(1, 50) as $i) {
        $rows = [['t' => 'security-event', 'security_event' => 'auth.login_failed']];
        expect(app(SecurityService::class)->prepare($p, $rows, false))->toBe([]);
    }
});

test('security baseline uses prior comparable hours only and explains exceptional volume', function () {
    $this->freezeTime();
    $service = app(SecurityBehavior::class);
    foreach (range(1, 7) as $day) {
        expect($service->baseline('qa-scope', 5))->toBeNull();
        $this->travel(24)->hours();
    }
    $stats = $service->baseline('qa-scope', 50);
    expect($stats['unusual'])->toBeTrue()->and($stats['median_7d'])->toEqual(5)->and($stats['median_30d'])->toEqual(5)
        ->and($stats['ewma'])->toEqual(5)->and($stats['mad'])->toEqual(0);
    expect($service->baseline('qa-other', 50))->toBeNull();
});

test('security audit establishes a per-release baseline and ignores dependency counts and local development', function () {
    $p = Project::factory()->create();
    $audit = function ($release, $digest, $env = []) use ($p) {
        $payload = ['deploy' => $release, 'payload' => ['hashes' => ['app' => str_repeat($digest, 32)], 'dependencies' => ['count' => 550], 'environment' => $env]];
        $r = $p->records()->create(['type' => 'security-audit', 'created_at' => now(), 'payload' => $payload]);
        app(SecurityService::class)->audit($p, $r);

        return $r;
    };
    expect($audit('v1', 'a', ['app_env' => 'local', 'app_debug' => true, 'session_secure' => false])->issue_id)->toBeNull()
        ->and($audit('v2', 'b')->issue_id)->toBeNull()->and($audit('v2', 'c')->payload['_security_threats'][0]['type'])->toBe('file_integrity')
        ->and($audit('v3', 'd', ['app_env' => 'production', 'app_debug' => true])->payload['_security_risk'])->toBe('high');
});
