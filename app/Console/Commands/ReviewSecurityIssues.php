<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Models\Project;
use App\Models\Record;
use App\Services\SecurityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReviewSecurityIssues extends Command
{
    protected $signature = 'laraowl:review-security {project : Project ID or staging-all} {--apply}';

    protected $description = 'Preview confirmed legacy URL false positives. Resolve only complete groups with --apply.';

    public function handle(SecurityService $security): int
    {
        $project = $this->argument('project');
        $query = Issue::where('type', 'security')->where('status', 'open')->where('title', 'like', 'Security Issue:%');
        if (ctype_digit($project)) {
            $query->where('project_id', Project::findOrFail($project)->id);
        } elseif ($project !== 'staging-all' || ! app()->environment('staging')) {
            $this->error('Specify a project ID. Multi-project review is staging only.');

            return self::FAILURE;
        }
        $reviewed = $matched = $resolved = 0;
        foreach ($query->lazyById(100) as $issue) {
            $reviewed++;
            $prefix = "project=$issue->project_id issue=$issue->issue_number";
            if (! str_starts_with($issue->message, 'Cumulative Threat Score:') ||
                ! str_ends_with($issue->message, 'Detected: lfi_rfi') ||
                ! $this->confirmed($issue, $security)) {
                $this->line("$prefix skipped");

                continue;
            }
            $matched++;
            if (! $this->option('apply')) {
                $this->line("$prefix would resolve");

                continue;
            }
            $changed = DB::transaction(function () use ($issue) {
                $count = Issue::whereKey($issue->id)->where('project_id', $issue->project_id)
                    ->where('status', 'open')->where('hash', $issue->hash)
                    ->where('occurrences_count', $issue->occurrences_count)
                    ->where('updated_at', $issue->updated_at)
                    ->update(['status' => 'resolved', 'resolved_at' => now()]);
                if ($count) {
                    $issue->activities()->create(['type' => 'status_change', 'content' => 'Resolved after checking every request for the legacy URL-only false positive.',
                        'metadata' => ['from' => 'open', 'to' => 'resolved', 'reason' => 'legacy_url_match', 'checked' => $issue->occurrences_count]]);
                }

                return $count;
            });
            $resolved += $changed;
            $this->line($prefix.($changed ? ' resolved' : ' changed during review, skipped'));
        }
        $this->info("Reviewed=$reviewed confirmed=$matched resolved=$resolved");

        return self::SUCCESS;
    }

    private function confirmed(Issue $issue, SecurityService $security): bool
    {
        $count = $last = 0;
        $project = $issue->project;
        foreach ($this->records($project, $issue) as $record) {
            $p = $record->payload;
            $t = $p['_security_threats'] ?? [];
            if ((int) $record->id <= $last || (int) $record->project_id !== (int) $project->id ||
                (int) $record->issue_id !== (int) $issue->id || $record->type !== 'request' ||
                ! is_array($t) || count($t) !== 1 || ($t[0]['type'] ?? null) !== 'lfi_rfi' ||
                ($t[0]['source'] ?? null) !== 'url' || ($t[0]['pattern'] ?? null) !== '/https?:\/\/.*\.(txt|php|exe)/i' ||
                ! in_array($p['method'] ?? null, ['GET', 'HEAD'], true) || ($p['status_code'] ?? null) !== 200 ||
                ! is_string($p['url'] ?? null) || ! preg_match('~^https?://[a-z0-9.-]+(?::\d+)?/(?:[\w-]+/)*[\w.-]+\.(?:txt|php|exe)$~iD', $p['url']) ||
                ! empty($p['query']) || ! empty($p['payload']) || ! empty($p['request_size']) ||
                $security->inspectRequest($project, $p) !== null) {
                return false;
            }
            $last = (int) $record->id;
            $count++;
        }

        return $count > 0 && $count === (int) $issue->occurrences_count;
    }

    protected function records(Project $project, Issue $issue): iterable
    {
        yield from Record::where('project_id', $project->id)->where('issue_id', $issue->id)->lazyById(100);
    }
}
