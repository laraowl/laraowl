<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SecurityPolicy
{
    public const RULES = [
        'sqli' => 'SQL injection indicators', 'xss' => 'Active script input', 'path_traversal' => 'Suspicious file path',
        'command_injection' => 'Command input', 'lfi_rfi' => 'File inclusion indicators', 'scanner' => 'Automated probing',
        'login_burst' => 'Repeated sign-in failures', 'multi_account' => 'Sign-in failures across accounts',
        'mfa' => 'Repeated MFA failures', 'sign_in' => 'Suspicious successful sign-in',
        'privilege_change' => 'Permission change after suspicious sign-in', 'access_burst' => 'Repeated restricted access',
        'upload' => 'Suspicious upload reported', 'exposure' => 'Sensitive response reported',
        'environment' => 'Debug enabled in production', 'configuration' => 'Production configuration warning',
        'file_integrity' => 'Files changed within one release', 'suspicious_files' => 'Unexpected public files',
    ];

    public static function settings(Project $project): array
    {
        return ($project->settings['security'] ?? []) + ['sensitivity' => 'balanced', 'notifications' => true,
            'disabled_rules' => [], 'recovery_minutes' => 60, 'rules' => self::RULES];
    }

    public static function notifies(Project $project): bool
    {
        $settings = self::settings($project);

        return $settings['notifications'] && $settings['sensitivity'] !== 'shadow';
    }

    public static function targets(string $hash, array $context): array
    {
        $keys = ['issue' => hash('sha256', 'issue|'.$hash)];
        if (! empty($context['route'])) {
            $keys['route'] = hash('sha256', 'route|'.$context['route'].'|'.$context['rule']);
            if (! empty($context['field'])) {
                $keys['field'] = hash('sha256', $keys['route'].'|'.$context['field']);
            }
        }

        return $keys;
    }

    public static function suppressed(Project $project, string $hash, array $context): bool
    {
        $exclusions = $project->settings['security_exceptions'] ?? [];
        foreach (self::targets($hash, $context) as $key) {
            if (($exclusions[$key] ?? 0) > now()->timestamp) {
                return true;
            }
        }

        return false;
    }

    private static function bucket(Project $project, int $offset = 0): string
    {
        return 'security-observed:'.$project->id.':'.(intdiv(now()->timestamp, 3600) - $offset);
    }

    public static function observe(Project $project): void
    {
        $key = self::bucket($project);
        Cache::add($key, 0, 86400);
        Cache::increment($key);
    }

    public static function summary(Project $project): array
    {
        $q = $project->issues()->where('type', 'security');
        $open = (clone $q)->where('status', 'open');

        return ['open' => (clone $open)->count(), 'critical' => $open->where('priority', 'critical')->count(),
            'resolved' => $q->where('status', 'resolved')->count(),
            'observed' => array_sum(Cache::many(array_map(fn ($i) => self::bucket($project, $i), range(0, 23))))];
    }

    public static function recover(?int $projectId = null): void
    {
        Issue::query()->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
            ->where('type', 'security')->where('status', 'open')->whereNotNull('security_context')
            ->where('last_seen_at', '<=', now()->subMinute())->with('project')->chunkById(100, function ($issues) {
                foreach ($issues as $candidate) {
                    if (! $candidate->project || ! self::eligible($candidate, $candidate->project)) {
                        continue;
                    }
                    DB::transaction(function () use ($candidate) {
                        $issue = Issue::whereKey($candidate->id)->lockForUpdate()->first();
                        if (! $issue || ! self::eligible($issue, $issue->project)) {
                            return;
                        }
                        app(IssueService::class)->updateIssue($issue, ['status' => 'resolved']);
                        $issue->activities()->create(['type' => 'security_recovered', 'content' => 'Automatically resolved after a quiet period.']);
                    });
                }
            });
    }

    private static function eligible(Issue $issue, Project $project): bool
    {
        $settings = self::settings($project);
        $minutes = $settings['recovery_minutes'];

        return $issue->status === 'open' && ! $issue->manual_priority && ! $issue->assigned_to
            && ($issue->security_context['transient'] ?? false) && $settings['sensitivity'] !== 'shadow'
            && $minutes > 0 && $issue->last_seen_at?->lte(now()->subMinutes($minutes));
    }
}
