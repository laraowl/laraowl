<?php

use App\Models\Project;
use App\Models\User;
use App\Services\Releases;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

test('insights keeps legacy links scoped and opens the selected version without loading diagnostics', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $args = ['current_team' => $user->currentTeam, 'project' => $project];
    foreach (['php', 'go'] as $service) {
        foreach (['1.0.0', '1.1.0'] as $version) {
            Releases::ingest($project, [['t' => 'request', 'deploy' => $version, 'service_name' => $service, 'duration' => 1000]]);
        }
    }
    $scope = Releases::report($project, null)['scopes']->last()->scope;
    [$target, $base] = Releases::report($project, $scope)['items'];
    $filters = ['scope' => $scope, 'release' => $target['identity']];
    $this->actingAs($user)->get(route('releases', $args + $filters))
        ->assertRedirect(route('insights', $args + ['tab' => 'releases'] + $filters));
    foreach (['releases', 'comparisons', 'regressions'] as $tab) {
        $this->get(route('insights', $args + $filters + ['tab' => $tab, 'base' => $base['identity']]))->assertOk()
            ->assertInertia(fn ($p) => $p->component('dashboard/insights')->where('tab', $tab)
                ->where('versions.scope', $scope)->where('release', $target['identity'])
                ->where('versions.items.0.comparison.base_id', $base['identity'])->has('versions.items', 2)->missing('report'));
    }
    $this->get(route('insights', $args + ['tab' => 'releases', 'scope' => str_repeat('f', 64)]))
        ->assertInertia(fn ($p) => $p->has('versions.items', 0));
    $this->getJson(route('insights', $args + ['tab' => 'other']))->assertUnprocessable();
});

test('comparisons use complete nonoverlapping UTC days by default and exclude other projects', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $other = Project::factory()->create();
    $record = ['type' => 'request', 'count' => 1, 'sum_duration' => 50000, 'count_duration' => 1, 'server_error_count' => 0];
    foreach ([
        [$project, '2026-02-01 23:59:00', 1, 0],
        [$project, '2026-02-02 00:00:00', 2, 1],
        [$other, '2026-02-02 00:00:00', 1, 0],
        [$project, '2026-02-03 01:00:00', 1, 0],
    ] as [$owner, $time, $count, $errors]) {
        DB::table('record_rollups')->insert(['project_id' => $owner->id, 'bucket' => $time, 'count' => $count, 'server_error_count' => $errors] + $record);
    }
    $this->travelTo(Carbon::parse('2026-02-03 01:00:00', 'UTC'));
    $args = [$user->currentTeam, $project, 'tab' => 'comparisons', 'mode' => 'periods'];
    $this->actingAs($user)->get(route('insights', $args))->assertOk()
        ->assertInertia(fn ($p) => $p->where('periods.before.requests', 1)->where('periods.after.requests', 2)
            ->where('periods.after.errors', 1)->where('periods.before.start', '2026-02-01')->missing('versions'));
    $this->get(route('insights', $args + ['days' => 7, 'baseline_end' => '2026-01-20', 'target_end' => '2026-02-02']))
        ->assertInertia(fn ($p) => $p->where('periods.before.requests', 0)->where('periods.after.requests', 3));
    $this->getJson(route('insights', $args + ['target_end' => '2026-02-03']))->assertUnprocessable();
});
