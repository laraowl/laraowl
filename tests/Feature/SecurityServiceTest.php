<?php

use App\Models\Issue;
use App\Models\Project;
use App\Models\Record;
use App\Services\SecurityService;

/**
 * Builds a request record the way the client sends it (headers as a JSON string of lists) and analyses it.
 *
 * @param  array<string, list<string>>  $headers
 */
function analyseRequest(Project $project, string $url, array $headers = [], int $status = 200, string $ip = '203.0.113.7'): Record
{
    $record = Record::factory()->for($project)->create([
        'type' => 'request',
        'payload' => [
            't' => 'request',
            'method' => 'GET',
            'url' => $url,
            'ip' => $ip,
            'status_code' => $status,
            'headers' => json_encode($headers + ['user-agent' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']], JSON_UNESCAPED_SLASHES),
            'payload' => null,
        ],
    ]);

    app(SecurityService::class)->analyze($project, $record);

    return $record->fresh();
}

function securityIssues(Project $project)
{
    return Issue::query()->where('project_id', $project->id)->where('type', 'security')->get();
}

test('normal site addresses and crawler headers raise no security issue', function (string $url, array $headers) {
    $project = Project::factory()->create();

    analyseRequest($project, $url, $headers);

    expect(securityIssues($project))->toBeEmpty();
})->with([
    'index.php address' => ['https://shop.example/index.php/en/product/01k9w5qyxgyqere7hs91mhn321', []],
    'robots.txt' => ['https://shop.example/robots.txt', []],
    'referer with index.php' => ['https://shop.example/en/products?page=5', ['referer' => ['https://shop.example/index.php/bn/products?page=5&per_page=20']]],
    'crawler contact header' => ['https://shop.example/en', ['from' => ['oai-searchbot(at)openai.com']]],
    'long product id' => ['https://shop.example/en/product/01k9w5qyxgyqere7hs91mhn321', ['cf-ray' => ['a64935ff4b1af999-ATL']]],
]);

test('a remote file address inside the query is still reported', function () {
    $project = Project::factory()->create();

    $record = analyseRequest($project, 'https://shop.example/page?file=http://evil.example/shell.txt');

    expect(securityIssues($project))->toHaveCount(1)
        ->and(collect($record->payload['_security_threats'])->pluck('type')->all())->toContain('lfi_rfi');
});

test('a known attack tool user agent is reported', function () {
    $project = Project::factory()->create();

    analyseRequest($project, 'https://shop.example/', ['user-agent' => ['sqlmap/1.7']]);

    expect(securityIssues($project))->toHaveCount(1)
        ->and(securityIssues($project)->first()->message)->toContain('anomaly');
});

test('one IP keeps one issue while its risk rises, and an ignored issue stays ignored', function () {
    $project = Project::factory()->create();

    analyseRequest($project, 'https://shop.example/page?file=http://evil.example/a.txt');
    $issue = securityIssues($project)->sole();
    expect($issue->priority)->toBe('medium');

    $issue->update(['status' => 'ignored']);

    analyseRequest($project, 'https://shop.example/page?file=http://evil.example/b.txt');
    analyseRequest($project, 'https://shop.example/page?file=http://evil.example/c.txt');

    $issue = securityIssues($project)->sole();
    expect($issue->priority)->toBe('critical')
        ->and($issue->title)->toContain('CRITICAL')
        ->and($issue->status)->toBe('ignored')
        ->and($issue->occurrences_count)->toBe(3);
});

test('rapid 404s from one IP are reported as directory scanning', function () {
    $project = Project::factory()->create();

    foreach (range(1, 12) as $i) {
        analyseRequest($project, "https://shop.example/wp-content/plugins/x{$i}/", status: 404, ip: '198.51.100.9');
    }

    expect(securityIssues($project))->toHaveCount(1)
        ->and(securityIssues($project)->first()->message)->toContain('anomaly');
});
