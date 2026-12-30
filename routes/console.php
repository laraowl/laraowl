<?php

use App\Services\Dependencies\Feed;
use App\Services\Dependencies\Inventory;
use App\Services\Dependencies\Lifecycle;
use App\Services\Dependencies\Monitor;
use App\Services\Dependencies\ReleaseSources;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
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

Artisan::command('dependencies:sync {--ecosystem=} {--archive=}', function () {
    $eco = $this->option('ecosystem');
    $archive = $this->option('archive');
    if ($archive && ! $eco) {
        throw new InvalidArgumentException('Select the archive ecosystem');
    }
    $fail = false;
    foreach ($eco ? [$eco] : Inventory::ECOSYSTEMS as $name) {
        try {
            Feed::sync($name, $archive);
            $this->info("Updated $name");
        } catch (Throwable $e) {
            report($e);
            $fail = true;
            $this->error("Unable to update $name");
        }
    }

    return $fail ? 1 : 0;
});
Artisan::command('dependencies:review {--all}', function () {
    if ($this->option('all')) {
        DB::table('dependency_instances')->update(['dirty' => true]);
    }
    $worker = app(Monitor::class);
    $total = 0;
    do {
        $n = $worker->run();
        $total += $n;
    } while ($n === 200 && $total < 10000);
    $this->info("Reviewed $total scopes");
});
Artisan::command('dependencies:packagist {--full : Rebuild the complete advisory index}', function () {
    Feed::packagist((bool) $this->option('full'));
    $this->info('Packagist advisories updated.');
});

Artisan::command('dependencies:lifecycle {--due}', function () {
    $fail = false;
    $sources = new ReleaseSources;
    foreach (array_keys(ReleaseSources::OFFICIAL) as $product) {
        foreach (['official', 'endoflife.date'] as $provider) {
            try {
                Lifecycle::sync($product, $provider, (bool) $this->option('due'), $sources);
            } catch (Throwable $e) {
                report($e);
                $reason = match (true) {
                    $e instanceof ConnectionException => 'connection failed after two attempts',
                    $e instanceof RequestException => 'HTTP '.$e->response->status(),
                    $e instanceof UnexpectedValueException => 'invalid release data',
                    default => 'see application log',
                };
                $source = $provider === 'endoflife.date' && $sources->usingRepository() ? 'endoflife.date on GitHub' : $provider;
                $this->error("Failed to update $product from $source ($reason). Existing data was left in place.");
                $fail = true;
            }
        }
    }

    if ($sources->usingRepository()) {
        $this->warn('Fallback: endoflife.date API unavailable. Using its GitHub repository for this run.');
    }

    return $fail ? 1 : 0;
})->purpose('Refresh runtime and framework release and support information');

if (config('dependencies.enabled')) {
    Schedule::command('dependencies:review')->everyMinute()->withoutOverlapping(60)->runInBackground();
    Schedule::command('dependencies:review --all')->dailyAt('00:15')->timezone('UTC')->withoutOverlapping(60)->runInBackground();
    if (config('dependencies.sync')) {
        Schedule::command('dependencies:sync')->hourlyAt(7)->withoutOverlapping(90)->runInBackground();
        Schedule::command('dependencies:packagist')->hourlyAt(23)->withoutOverlapping(60)->runInBackground();
        Schedule::command('dependencies:lifecycle --due')->hourlyAt(3)->timezone('UTC')->withoutOverlapping(30)->runInBackground();
    }
}
