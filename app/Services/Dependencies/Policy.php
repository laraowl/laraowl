<?php

namespace App\Services\Dependencies;

use App\Models\Project;
use App\Models\Team;

final class Policy
{
    public const EVENT = 'vulnerable_dependency';

    public const LEVELS = ['low', 'medium', 'high', 'critical', 'none'];

    public static function enabled(Project $project): bool
    {
        return config('dependencies.enabled') && ($project->settings['dependencies']['enabled'] ?? true);
    }

    public static function server(): string
    {
        $level = config('dependencies.alert_level');

        return in_array($level, self::LEVELS, true) ? $level : 'high';
    }

    public static function inherited(?Team $team): string
    {
        return $team->dependency_alert_level ?? self::server();
    }

    public static function settings(Project $project): array
    {
        return [
            'available' => (bool) config('dependencies.enabled'),
            'enabled' => $project->settings['dependencies']['enabled'] ?? true,
            'alerts' => $project->settings['dependencies']['alerts'] ?? null,
            'issues' => self::issues($project),
            'inherited' => self::inherited($project->team),
        ];
    }

    public static function issues(Project $project): string
    {
        return $project->settings['dependencies']['issues'] ?? (config('dependencies.medium') ? 'medium' : 'high');
    }

    public static function alerts(Project $project): string
    {
        return self::enabled($project) ? ($project->settings['dependencies']['alerts'] ?? self::inherited($project->team)) : 'none';
    }

    public static function allows(string $level, string $severity): bool
    {
        return (Matcher::RANK[$severity] ?? 0) >= (Matcher::RANK[$level] ?? PHP_INT_MAX);
    }
}
