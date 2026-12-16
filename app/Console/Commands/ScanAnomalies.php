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

    protected $description = 'Log and notify on latency and worker memory anomalies for recently active projects';

    public function handle(MonitoringInsights $insights, AlertService $alerts): int
    {
        $projects = Project::query()->whereHas('records', fn ($q) => $q
            ->where('type', 'request')->where('created_at', '>=', now()->subMinutes(5)));

        foreach ($projects->lazyById(50) as $project) {
            $sections = $insights->report($project, includeTrace: false)['sections'];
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
