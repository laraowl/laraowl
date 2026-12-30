<?php

// Standalone upgrade rehearsal. PostgreSQL builds a concurrent index, so the
// migration and the fixture must not run inside a test transaction.
use App\Models\Project;
use App\Services\IngestService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.isolated-test');
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();

function verifyUpgrade(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

$connection = DB::connection();
$postgres = $connection->getDriverName() === 'pgsql';
$host = (string) $connection->getConfig('host');
$local = $host === '127.0.0.1' || preg_match('#^/tmp/owl-upgrade\.[A-Za-z0-9]+$#D', $host);
verifyUpgrade($app->runningUnitTests() && ! $app->configurationIsCached() && (
    ($postgres && $local
        && $connection->getDatabaseName() === 'owl_upgrade_test' && ! $connection->getConfig('url'))
    || ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:')
), 'Use a disposable test database.');
verifyUpgrade(! Schema::hasTable('migrations') && ! Schema::hasTable('teams'), 'Expected an empty database.');

$previous = realpath($argv[1] ?? '');
verifyUpgrade(isset($argv[1]) && $previous && count(glob($previous.'/*.php')) === 37, 'Supply the v1.4.0 migrations directory.');
verifyUpgrade(Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => [$previous]]) === 0, Artisan::output());
verifyUpgrade(! Schema::hasTable('failure_links'), 'Expected the previous schema.');

$project = Project::factory()->create();
$record = ['t' => 'request', 'method' => 'GET', 'route_path' => '/order', 'status_code' => 503, 'duration' => 2000];
DB::table('records')->insert([
    'project_id' => $project->id, 'trace_id' => 'previous', 'type' => 'request',
    'payload' => json_encode($record, JSON_THROW_ON_ERROR), 'created_at' => now(),
]);

verifyUpgrade(Artisan::call('migrate', ['--force' => true]) === 0, Artisan::output());
$applied = DB::table('migrations')->count();
verifyUpgrade($applied >= 48 && Schema::hasTable('dependency_instances'), 'Missing upgrade migrations.');
verifyUpgrade(Artisan::call('migrate', ['--force' => true]) === 0 && DB::table('migrations')->count() === $applied, 'Migrations repeated.');
verifyUpgrade(Schema::hasColumn('teams', 'dependency_alert_level'), 'Missing dependency alert defaults.');
$rule = $project->alertRules()->where('event_type', 'vulnerable_dependency')->sole();
verifyUpgrade($rule->is_enabled && $rule->settings['inbox_enabled'] && ! $rule->settings['email_enabled'] && ! $rule->integrations()->exists(), 'Unexpected dependency notifications on upgrade.');
verifyUpgrade(DB::table('records')->where('trace_id', 'previous')->count() === 1 && DB::table('issues')->doesntExist(), 'History changed.');
if ($postgres) {
    verifyUpgrade((int) DB::selectOne("SELECT count(*) AS n FROM pg_index WHERE indexrelid = 'owl_request_user_counts'::regclass AND indisvalid")->n === 1, 'Invalid request index.');
}

app(IngestService::class)->ingest($project->fresh(), [$record + ['trace_id' => 'current', 'timestamp' => microtime(true)]]);
verifyUpgrade(DB::table('records')->where('trace_id', 'current')->count() === 1, 'New request missing.');
verifyUpgrade(DB::table('issues')->where('project_id', $project->id)->count() === 1, 'New failure did not create one issue.');
echo "PASS upgrade from v1.4.0, retained history, idempotent migrations and new failure\n";
