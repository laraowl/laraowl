<?php

use App\Services\TelemetryPolicy;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use App\Models\AlertDelivery;
use App\Models\AlertGate;
use App\Models\AlertIncident;
use App\Models\Project;
use App\Services\AlertService;
use App\Services\DeliveryInbox;
use App\Services\DeliveryOutbox;
use App\Services\FlowLedger;
use App\Services\MemberMail;
use App\Services\RecordService;
use App\Services\RequestReports;
use App\Services\SecurityPolicy;
use App\Services\SecurityWindows;
use App\Services\TelemetryStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => SecurityPolicy::recover())
    ->name('security-recovery')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('projects:check-health')
    ->everyThirtySeconds()
    ->withoutOverlapping(5)
    ->runInBackground();
Schedule::call(fn () => app(AlertService::class)->escalate())
    ->name('escalate-active-issues')->everyMinute()->withoutOverlapping(5);
Schedule::command('model:prune')->daily();
Schedule::call(fn () => app(MemberMail::class)->daily())
    ->name('daily-alert-digest')->dailyAt('08:00')->timezone('UTC')->withoutOverlapping(60);
Schedule::call(function () {
    AlertDelivery::query()->whereNull('available_at')->where('created_at', '<', now()->subDays(30))->delete();
    AlertIncident::query()->where('resolved_at', '<', now()->subDays(30))->delete();
})->name('prune-alert-history')->daily();

if (! config('laraowl.managed_mail')) {
    Schedule::command('laraowl:deliver-alerts')->everyFiveSeconds()->withoutOverlapping(5)->runInBackground();
    Schedule::call(fn () => AlertDelivery::query()->email()->whereNull('available_at')
        ->where('created_at', '<', now()->subDays(14))->delete())->daily();
}
Schedule::call(fn () => app(TelemetryPolicy::class)->prune())->name('prune-ingest-receipts')->hourly()->withoutOverlapping();
Schedule::command('laraowl:update --check')->daily();

$connection = config('queue.default');
$limit = config('laraowl.queue_warning_size');
if ($limit > 0 && in_array(config("queue.connections.$connection.driver"), ['redis', 'database'], true)) {
    $queue = config("queue.connections.$connection.queue", 'default');
    Schedule::command('queue:monitor', ["$connection:$queue", "--max=$limit"])->everyMinute();
}

if (config('laraowl.scan_anomalies')) {
    Schedule::command('laraowl:scan-anomalies')->everyMinute()->withoutOverlapping(10);
}

Schedule::call(fn () => app(DeliveryInbox::class)->recover())->name('recover-telemetry')->everyMinute()->withoutOverlapping(5);
Schedule::call([DeliveryOutbox::class, 'recover'])->name('recover-notifications')->everyMinute()->withoutOverlapping(10);
Schedule::call(fn () => AlertGate::query()->where('until_at', '<', now())->delete())->daily();

Artisan::command('laraowl:retry-delivery {direction : inbox, outbox or alert} {id}', function () {
    $name = $this->argument('direction');
    if (! in_array($name, ['inbox', 'outbox', 'alert'], true)) {
        return 1;
    }
    $alert = $name === 'alert';
    $query = $alert ? AlertDelivery::query()->integrations()->where('status', 'failed')->whereNotNull('payload')
        : DB::table('delivery_'.$name);
    $count = $query->where('id', $this->argument('id'))->whereNull('available_at')
        ->update(['available_at' => now(), 'attempts' => 0] + ($alert ? ['status' => 'queued'] : []));
    $this->info("Requeued $count delivery.");

    return $count ? 0 : 1;
});

Artisan::command('laraowl:backfill-traces {project} {--after=0} {--limit=500}', function () {
    $this->line((string) app(TelemetryStore::class)->backfill((int) $this->argument('project'), (int) $this->option('after'), (int) $this->option('limit')));
});

Schedule::call(fn () => app(FlowLedger::class)->scan())->name('flow-deadlines')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => DB::table('failure_links')->where('created_at', '<', now()->subDay())->delete())
    ->name('prune-failure-links')->hourly()->withoutOverlapping(10);

Schedule::call([SecurityWindows::class, 'prune'])->name('prune-security-windows')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('laraowl:warm-reports', fn () => RequestReports::warm());
Schedule::command('laraowl:warm-reports')->everyMinute()->withoutOverlapping(5)->runInBackground();

Artisan::command('laraowl:request-days {project?}', function () {
    DB::table('request_slices')->where('bucket', '<', today()->subDays(30))->delete();
    DB::table('request_days')->where('day', '<', today()->subDays(30))->delete();
    $id = $this->argument('project');
    $projects = Project::query();
    if ($id !== null) {
        $projects->whereKey($id);
    } else {
        $projects->whereIn('id', DB::table('request_reports')->select('project_id')
            ->whereIn('period', ['7d', '14d', '30d'])->where('requested_at', '>=', now()->subMinutes(10)));
    }
    foreach ($projects->lazyById(25) as $project) {
        try {
            app(RecordService::class)->refreshRequestDays($project);
        } catch (Throwable $e) {
            if ($id !== null) {
                throw $e;
            }
            report($e);
        }
    }
});
Schedule::command('laraowl:request-days')->everyMinute()->withoutOverlapping(30)->runInBackground();

Artisan::command('laraowl:expected-failure {project} {type} {name} {--remove}', function () {
    $type = $this->argument('type');
    $name = $this->argument('name');
    $id = $this->argument('project');
    if (! ctype_digit($id) || ! in_array($type, ['request', 'exception', 'job-attempt', 'scheduled-task', 'command'], true)
        || ! preg_match('~^[a-zA-Z0-9_.:\\\\-]{1,255}'.($type === 'request' ? '@5[0-9]{2}' : '').'$~D', $name)) {
        $this->error('Use a numeric project ID and an exact identifier. Requests require route_name@5xx, e.g. orders.create@503.');

        return 1;
    }
    DB::transaction(function () use ($id, $type, $name) {
        $project = Project::query()->lockForUpdate()->findOrFail($id);
        $settings = $project->settings ?? [];
        $items = $settings['expected_failures'][$type] ?? [];
        $settings['expected_failures'][$type] = array_values($this->option('remove')
            ? array_diff($items, [$name])
            : array_unique([...$items, $name]));
        $project->update(['settings' => $settings]);
    }, 3);
    $this->info('Updated expected failures for project '.$id.'.');
})->purpose('Exclude a matching failure from new issues while retaining telemetry');
