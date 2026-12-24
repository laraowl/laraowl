<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->actingAs($user = User::factory()->create());
    $this->one = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $this->two = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $this->path = '/'.$user->currentTeam->slug.'/'.$this->two->slug;
    $this->createIssue = fn ($project, $hash) => $project->issues()->create([
        'hash' => $hash, 'title' => $hash, 'message' => 'Sample', 'last_seen_at' => now(),
    ]);
});

it('numbers new fingerprints per project without reusing deleted numbers or advancing on rollback', function () {
    $a = ($this->createIssue)($this->one, 'same');
    $b = ($this->createIssue)($this->two, 'same');
    $c = ($this->createIssue)($this->one, 'another');
    expect([$a->issue_number, $b->issue_number, $c->issue_number])->toBe([1, 1, 2]);
    $c->delete();
    DB::beginTransaction();
    ($this->createIssue)($this->one, 'rolled-back');
    DB::rollBack();
    expect($this->one->issues()->firstOrCreate(['hash' => 'same'])->issue_number)->toBe(1)
        ->and(($this->createIssue)($this->one, 'new')->issue_number)->toBe(3);
});

it('uses the project number in lists, detail, search, notices, edits and comments even when IDs collide', function () {
    $first = ($this->createIssue)($this->one, 'First');
    $issue = ($this->createIssue)($this->two, 'Second');
    $other = ($this->createIssue)($this->two, 'Third');
    $this->two->issues()->update(['root_key' => 'shared']);
    $url = $this->path.'/issues/1';

    expect($issue->id)->not->toBe(1)->and($issue->url())->toEndWith($url);
    $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('issue.title', 'Second')
        ->where('issue.issue_number', 1)->missing('issue.id')->where('related.0.issue_number', 2));
    $this->get($this->path.'/issues?search=%231')->assertInertia(fn ($p) => $p->has('issues.data', 1)
        ->where('issues.data.0.title', 'Second')->where('issues.data.0.issue_number', 1)->missing('issues.data.0.id'));
    $this->getJson($this->path.'/search?q=%231')->assertOk()->assertJsonCount(1, 'issues')
        ->assertJsonPath('issues.0.issue_number', 1)->assertJsonPath('issues.0.title', 'Second');
    DB::table('alert_deliveries')->insert(['project_id' => $this->two->id, 'title' => 'Timeout',
        'target_type' => 'issue', 'target_id' => $issue->id, 'created_at' => now()]);
    $this->getJson($this->path.'/inbox?preview=1')->assertJsonPath('items.0.href', $url);
    $this->patch($url, ['priority' => 'critical'])->assertSessionHasNoErrors();
    $this->post($url.'/comments', ['comment' => 'Only here'])->assertSessionHasNoErrors();
    expect($issue->fresh()->priority)->toBe('critical')
        ->and($issue->activities()->where('content', 'Only here')->count())->toBe(1)
        ->and($first->activities()->count())->toBe(0)->and($other->activities()->count())->toBe(0);
    $this->get($this->path.'/issues/2')->assertInertia(fn ($p) => $p->where('issue.title', 'Third'));
    foreach (['3', '0', '01', 'invalid', '99999999999999999999'] as $number) {
        $this->get($this->path.'/issues/'.$number)->assertNotFound();
    }
    $this->patchJson($this->path.'/issues/3', ['status' => 'resolved'])->assertNotFound();
    $this->postJson($this->path.'/issues/3/comments', ['comment' => 'No'])->assertNotFound();
});
