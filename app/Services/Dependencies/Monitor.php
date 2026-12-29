<?php

namespace App\Services\Dependencies;

use App\Models\Project;
use App\Services\AlertService;
use Illuminate\Support\Facades\DB;

final class Monitor
{
    private Matcher $matcher;

    public function run(int $limit = 200): int
    {
        // A long-running review must not reuse a previous batch's advisory snapshot.
        $this->matcher = new Matcher;
        $scopes = DB::table('dependency_instances')->where('dirty', true)->select('project_id', 'scope')->distinct()->orderBy('project_id')->orderBy('scope')->limit($limit)->get();
        foreach ($scopes as $s) {
            $project = Project::find($s->project_id);
            if ($project) {
                $this->review($project, $s->scope);
            }
        }

        return $scopes->count();
    }

    private function review(Project $project, string $scope): void
    {
        $filter = ['project_id' => $project->id, 'scope' => $scope];
        $instances = DB::table('dependency_instances')->where($filter)->orderBy('id')->get();
        $active = [];
        $coverage = [];
        foreach ($instances as $instance) {
            if ($instance->seen_at < now()->subHours(config('dependencies.ttl'))->toDateTimeString()) {
                continue;
            }
            $data = json_decode($instance->inventory, true);
            $report = $this->matcher->scan($instance->ecosystem, $data['items']);
            // Lock-file versions are hints, never proof of installation or remediation.
            if ($data['source'] === 'lock') {
                $coverage[] = ['known' => [], 'report' => $report, 'id' => $instance->id, 'release' => $instance->release];

                continue;
            }
            $known = [];
            foreach ($report as $pkg) {
                $name = $pkg['name'];
                $known[$name] = ($known[$name] ?? true) && ! $pkg['unknown'];
                foreach ($pkg['findings'] as $ref => $finding) {
                    $key = hash('sha256', json_encode([$scope, $name, $ref]));
                    if (! isset($active[$key])) {
                        $active[$key] = $finding + ['package' => $name, 'versions' => [], 'instances' => [], 'service' => $instance->service, 'environment' => $instance->environment, 'ecosystem' => $instance->ecosystem];
                    }
                    $active[$key]['versions'][$pkg['version']] = true;
                    $active[$key]['instances'][$instance->id] = $instance->release;
                    if ($active[$key]['fixed'] !== $finding['fixed']) {
                        $active[$key]['fixed'] = null;
                    }
                }
            }
            $coverage[] = ['known' => $known, 'report' => $report, 'id' => $instance->id, 'release' => $instance->release];
        }
        DB::transaction(function () use ($project, $filter, $instances, $active, $coverage) {
            $q = DB::table('dependency_instances')->where($filter);
            $current = (clone $q)->orderBy('id')->lockForUpdate()->pluck('observed', 'id')->all();
            if ($current !== $instances->pluck('observed', 'id')->all()) {
                return;
            }
            $q->update(['dirty' => false]);
            foreach ($coverage as $item) {
                DB::table('dependency_instances')->where('id', $item['id'])->update(['checked_at' => now(), 'report' => json_encode($item['report'], JSON_THROW_ON_ERROR)]);
            }
            if (! $coverage) {
                return;
            }
            $old = DB::table('dependency_findings')->where($filter)->lockForUpdate()->get()->keyBy('fingerprint');
            foreach ($active as $key => $entry) {
                $entry['versions'] = array_map('strval', array_keys($entry['versions']));
                $entry['instance_ids'] = array_keys($entry['instances']);
                $entry['instances'] = array_values($entry['instances']);
                $prior = $old->get($key);
                $issue = $prior?->issue_id ? $project->issues()->lockForUpdate()->find($prior->issue_id) : null;
                $severity = $entry['severity'];
                $notify = false;
                $new = ! $prior || $prior->resolved;
                $muted = $prior?->muted_until && $prior->muted_until > now()->toDateTimeString();
                $expired = $prior?->muted_until && ! $muted;
                $priority = Matcher::RANK[$severity];
                if ($priority >= 3 || ($priority === 2 && config('dependencies.medium')) || $issue) {
                    $title = $entry['package'].' · '.($entry['type'] === 'runtime-eol' ? 'Runtime support' : 'Security advisory').' · '.$entry['ref'];
                    if (! $issue) {
                        $issue = $project->issues()->firstOrNew(['hash' => $key]);
                        $issue->fill(['type' => $entry['type'], 'title' => $title, 'status' => 'open', 'priority' => $severity, 'first_seen_at' => now(), 'occurrences_count' => 1]);
                        $issue->episode_count = 1;
                        $notify = true;
                    } elseif ($new && $issue->status !== 'ignored') {
                        $issue->status = 'open';
                        $issue->resolved_at = null;
                        $issue->regressions++;
                        $issue->occurrences_count++;
                        $issue->episode_count = 1;
                        $issue->activities()->create(['type' => 'regression', 'content' => 'An affected version was observed again.']);
                        $notify = true;
                    }
                    if (! $issue->manual_priority && $priority > 0) {
                        $issue->priority = $severity;
                    }
                    $issue->message = $entry['service'].' · '.$entry['environment'].' · '.$entry['summary'];
                    $issue->last_seen_at = now();
                    $issue->save();
                    if (! $muted && $issue->status === 'open' && ($notify || $expired || ($prior && $priority > Matcher::RANK[$prior->severity]))) {
                        $issue->alertEnvironment = $entry['environment'];
                        DB::afterCommit(static function () use ($issue) {
                            $issue->wasRecentlyCreated = true;
                            app(AlertService::class)->notifySecurity($issue);
                        });
                    }
                }
                $values = ['severity' => $severity, 'data' => json_encode($entry, JSON_THROW_ON_ERROR), 'issue_id' => $issue?->id, 'resolved' => null];
                if ($expired) {
                    $values['muted_until'] = null;
                }
                if ($new) {
                    $values['first_seen'] = now();
                }
                DB::table('dependency_findings')->updateOrInsert($filter + ['fingerprint' => $key], $values);
            }
            foreach ($old as $key => $f) {
                if ($f->resolved || isset($active[$key])) {
                    continue;
                }
                $data = json_decode($f->data, true);
                // Missing package information is not evidence of a fix.
                foreach ($coverage as $item) {
                    $pkg = $data['package'];
                    if (! array_key_exists($pkg, $item['known'])) {
                        continue 2;
                    }
                    if ($data['type'] === 'runtime-eol') {
                        $matches = collect($item['report'])->where('name', $pkg);
                        if ($matches->isEmpty() || ! $matches->every(fn ($p) => in_array($p['lifecycle']['status'] ?? null, ['Supported', 'Security only', 'EOL soon'], true))) {
                            continue 2;
                        }
                    } elseif (! $item['known'][$pkg]) {
                        continue 2;
                    }
                }
                DB::table('dependency_findings')->where('id', $f->id)->update(['resolved' => now()]);
                if ($f->issue_id && ($issue = $project->issues()->lockForUpdate()->find($f->issue_id)) && $issue->status === 'open') {
                    $issue->status = 'resolved';
                    $issue->resolved_at = now();
                    $issue->save();
                    $issue->activities()->create(['type' => 'status_change', 'content' => 'No active reporting instance still matches this advisory.']);
                    DB::afterCommit(fn () => app(AlertService::class)->closeIssue($issue));
                }
            }
        }, 3);
    }
}
