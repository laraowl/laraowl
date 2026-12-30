<?php

use App\Models\Project;
use App\Services\Dependencies\Feed;
use App\Services\Dependencies\Inventory;
use App\Services\Dependencies\Monitor;
use App\Services\Dependencies\Overview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('a GHSA arriving via Packagist, OSV and a later CVE keeps one issue through a rolling upgrade', function () {
    Http::preventStrayRequests();
    $project = Project::factory()->create();
    $pkg = 'example/public';
    $id = 'GHSA-aaaa-bbbb-cccc';
    $rule = ['advisoryId' => 'PKSA-aaaa-bbbb-cccc', 'remoteId' => $id, 'affectedVersions' => '<2.0.0', 'severity' => 'critical', 'title' => 'Test'];
    Http::fake(['packagist.org/*' => Http::response(['advisories' => [$pkg => [$rule]]])]);
    $clock = time() - 30;
    $send = function ($node, $version) use (&$clock, $pkg, $project) {
        $items = [[$pkg, $version, 'direct']];
        $inventory = ['instance' => hash('sha256', $node), 'digest' => hash('sha256', json_encode($items)), 'source' => 'installed', 'ecosystem' => 'Packagist', 'items' => $items];
        Inventory::receive($project, ['payload' => ['inventory_v1' => $inventory], 'environment' => 'testing', 'timestamp' => ++$clock]);
    };
    $send('one', '1.1.0');
    Feed::packagist();
    $monitor = app(Monitor::class);
    $monitor->run();
    $issue = $project->issues()->sole();
    $osv = ['id' => $id, 'modified' => now()->toAtomString(), 'database_specific' => ['severity' => 'high'], 'affected' => [['package' => ['ecosystem' => 'Packagist', 'name' => $pkg], 'ranges' => [['type' => 'ECOSYSTEM', 'events' => [['introduced' => '0'], ['fixed' => '2.0.0']]]]]]];
    foreach ([[], ['CVE-2026-0000'], []] as $aliases) {
        Feed::import('Packagist', [['aliases' => $aliases] + $osv], true);
        $monitor->run();
        expect($project->issues()->sole()->id)->toBe($issue->id)->and($issue->refresh()->status)->toBe('open');
    }
    $detail = Overview::detail($project, $issue);
    expect($detail['ids'])->toContain($id, 'CVE-2026-0000', $rule['advisoryId'])
        ->and($detail['affected'])->toContain('<2.0.0')->and($detail['fixed'])->toBe('2.0.0')
        ->and(Overview::page($project, request())['items'][0]['findings'][0]['issue'])->toBe($issue->issue_number);
    $send('two', '2.0.0');
    $monitor->run();
    expect($issue->refresh()->status)->toBe('open');
    DB::table('dependency_feeds')->where('ecosystem', 'Packagist')->update(['failed' => true]);
    $send('one', '2.0.0');
    $monitor->run();
    expect($issue->refresh()->status)->toBe('open');
    DB::table('dependency_feeds')->where('ecosystem', 'Composer')->update(['failed' => true]);
    Feed::import('Packagist', [$osv], true);
    $monitor->run();
    expect($issue->refresh()->status)->toBe('open');
    Feed::packagist();
    $monitor->run();
    expect($issue->refresh()->status)->toBe('resolved');
    $send('two', '1.1.0');
    $monitor->run();
    expect($project->issues()->sole()->regressions)->toBe(1);
});
