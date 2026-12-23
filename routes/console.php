<?php

use App\Services\TelemetryPolicy;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use App\Services\DeliveryInbox;
use App\Services\DeliveryOutbox;
use App\Services\FlowLedger;
use App\Services\TelemetryStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('projects:check-health')
    ->everyThirtySeconds()
    ->withoutOverlapping(5)
    ->runInBackground();
Schedule::command('model:prune')->daily();
Schedule::call(fn () => app(TelemetryPolicy::class)->prune())->name('prune-ingest-receipts')->hourly()->withoutOverlapping();
Schedule::call(fn () => DB::table('project_notices')
    ->where('created_at', '<', now()->subDays(30))->delete())->daily();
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
Schedule::call(fn () => DB::table('alert_gates')->where('until_at', '<', now())->delete())->daily();

Artisan::command('laraowl:retry-delivery {direction : inbox or outbox} {id}', function () {
    $name = $this->argument('direction');
    if (! in_array($name, ['inbox', 'outbox'], true)) {
        return 1;
    }
    $count = DB::table('delivery_'.$name)->where('id', $this->argument('id'))->whereNull('available_at')
        ->update(['available_at' => now(), 'attempts' => 0]);
    $this->info("Requeued $count delivery.");

    return $count ? 0 : 1;
});

Artisan::command('laraowl:backfill-traces {project} {--after=0} {--limit=500}', function () {
    $this->line((string) app(TelemetryStore::class)->backfill((int) $this->argument('project'), (int) $this->option('after'), (int) $this->option('limit')));
});

Schedule::call(fn () => app(FlowLedger::class)->scan())->name('flow-deadlines')->everyMinute()->withoutOverlapping(5);
