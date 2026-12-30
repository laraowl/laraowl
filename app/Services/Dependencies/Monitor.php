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
        if (! Policy::enabled($project)) {
            DB::table('dependency_instances')->where(['project_id' => $project->id, 'scope' => $scope])->update(['dirty' => false]);

            return;
        }
        $filter = ['project_id' => $project->id, 'scope' => $scope];
        $instances = DB::table('dependency_instances')->where($filter)->orderBy('id')->get();
        // Keep the original fingerprint when a provider adds an alias (e.g.
        // a CVE assigned later). Scope and package must both match.
        $history = [];
        foreach (DB::table('dependency_findings')->where($filter)->orderByRaw('CASE WHEN resolved IS NULL THEN 0 ELSE 1 END')->orderBy('id')->get(['data', 'fingerprint']) as $row) {
            $stored = json_decode($row->data, true);
            if ($stored['type'] !== 'dependency-vulnerability') {
                continue;
            }
            foreach ($stored['ids'] ?? [$stored['ref']] as $alias) {
                $history[$stored['package']][$alias] ??= $row->fingerprint;
            }
        }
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
            foreach ($report as $index => $pkg) {
                $name = $pkg['name'];
                $known[$name] = ($known[$name] ?? true) && ! $pkg['unknown'];
                foreach ($pkg['findings'] as $ref => $finding) {
                    $key = hash('sha256', json_encode([$scope, $name, $ref]));
                    foreach ($finding['ids'] ?? [] as $alias) {
                        if (isset($history[$name][$alias])) {
                            $key = $history[$name][$alias];
                            break;
                        }
                    }
                    $report[$index]['findings'][$ref]['fingerprint'] = $key;
                    if (! isset($active[$key])) {
                        $active[$key] = $finding + ['package' => $name, 'versions' => [], 'instances' => [], 'service' => $instance->service, 'environment' => $instance->environment, 'ecosystem' => $instance->ecosystem];
                    }
                    if (isset($finding['ids'])) {
                        $active[$key]['ids'] = array_values(array_unique(array_merge($active[$key]['ids'], $finding['ids'])));
                        $active[$key]['affected'] = array_values(array_unique(array_merge($active[$key]['affected'], $finding['affected'])));
                        if (Matcher::RANK[$finding['severity']] > Matcher::RANK[$active[$key]['severity']]) {
                            foreach (['ref', 'summary', 'severity'] as $field) {
                                $active[$key][$field] = $finding[$field];
                            }
                        }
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
            $project = Project::lockForUpdate()->find($project->id);
            if (! $project || ! Policy::enabled($project)) {
                return;
            }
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
                if ($prior && isset($entry['ids'])) {
                    $entry['ids'] = array_values(array_unique(array_merge($entry['ids'], json_decode($prior->data, true)['ids'] ?? [])));
                }
                $issue = $prior?->issue_id ? $project->issues()->lockForUpdate()->find($prior->issue_id) : null;
                $severity = $entry['severity'];
                $notify = false;
                $new = ! $prior || $prior->resolved;
                $muted = $prior?->muted_until && $prior->muted_until > now()->toDateTimeString();
                $expired = $prior?->muted_until && ! $muted;
                $priority = Matcher::RANK[$severity];
                $vulnerability = $entry['type'] === 'dependency-vulnerability';
                $create = $vulnerability ? Policy::allows(Policy::issues($project), $severity) : ($priority >= 3 || ($priority === 2 && config('dependencies.medium')));
                if ($create || $issue) {
                    $title = $entry['package'].' · '.($entry['type'] === 'runtime-eol' ? 'Runtime support' : 'Security advisory').' · '.$entry['ref'];
                    if (! $issue) {
                        $issue = $project->issues()->firstOrNew(['hash' => $key]);
                        $issue->fill(['type' => $entry['type'], 'title' => $title, 'status' => 'open', 'priority' => $severity, 'first_seen_at' => now(), 'occurrences_count' => 1]);
                        $issue->episode_count = 1;
                        $notify = true;
                    } elseif ($create && $new && $issue->status !== 'ignored') {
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
                    if (! $vulnerability && ! $muted && $issue->status === 'open' && ($notify || $expired || ($prior && $priority > Matcher::RANK[$prior->severity]))) {
                        $issue->alertEnvironment = $entry['environment'];
                        DB::afterCommit(static function () use ($issue) {
                            $issue->wasRecentlyCreated = true;
                            app(AlertService::class)->notifySecurity($issue);
                        });
                    }
                }
                if ($vulnerability) {
                    $entry['notified_rules'] = $new ? [] : (json_decode($prior->data, true)['notified_rules'] ?? []);
                    if (! $muted && (! $issue || $issue->status === 'open' || ($new && $issue->status === 'resolved')) &&
                        ($new || $expired || $priority > Matcher::RANK[$prior->severity])) {
                        $linked = $issue?->status === 'open' ? $issue : null;
                        DB::afterCommit(fn () => app(Notifications::class)->send($project, $key, $entry, $linked));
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
                $issue = $f->issue_id ? $project->issues()->lockForUpdate()->find($f->issue_id) : null;
                if ($data['type'] === 'dependency-vulnerability') {
                    if (($f->muted_until && $f->muted_until > now()->toDateTimeString()) || ($issue && $issue->status !== 'open')) {
                        $data['notified_rules'] = [];
                    }
                    DB::afterCommit(fn () => app(Notifications::class)->send($project, $key, $data, $issue, true));
                }
                if ($issue && $issue->status === 'open') {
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
