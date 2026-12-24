<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\AlertService;
use App\Services\MonitoringInsights;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class ScanAnomalies extends Command
{
    protected $signature = 'laraowl:scan-anomalies';

    protected $description = 'Log and notify on HTTP error rate, latency and worker memory anomalies for recently active projects';

    public function handle(MonitoringInsights $insights, AlertService $alerts): int
    {
        $projects = Project::query()->whereHas('records', fn ($q) => $q
            ->where('type', 'request')->where('created_at', '>=', now()->startOfMinute()->subMinutes(5)));

        foreach ($projects->lazyById(50) as $project) {
            $sections = $insights->report($project, includeTrace: false)['sections'];
            if (($rate = $insights->errorRate($project)) &&
                Cache::add('laraowl:error-rate:'.$project->id, true, now()->addMinutes(15))) {
                $alerts->notifyAnomaly($project, 'error_rate', 'HTTP 5xx responses above the previous hour', $rate);
            } elseif (! $rate && ($trend = $insights->seasonalErrorRate($project)) &&
                Cache::add('laraowl:seasonal:'.$project->id, true, now()->addMinutes(15))) {
                $alerts->notifyAnomaly($project, 'error_rate', '5xx responses above the same time on previous days', $trend);
            }
            foreach (['anomalies' => 'endpoint', 'memory' => 'worker'] as $kind => $key) {
                foreach ($sections[$kind] as $finding) {
                    $token = 'laraowl:anomaly:'.$project->id.':'.$kind.':'.sha1($finding[$key]);
                    if (Cache::add($token, true, now()->addMinutes(15))) {
                        Log::warning('LaraOwl performance anomaly', [
                            'project_id' => $project->id,
                            'kind' => $kind,
                            'finding' => $finding,
                        ]);
                        $alerts->notifyAnomaly($project, $kind, $finding[$key], $finding);
                    }
                }
            }
        }

        return self::SUCCESS;
    }
}
