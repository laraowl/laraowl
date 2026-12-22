<?php

use App\Models\Project;
use App\Models\Record;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Facades\Event;

test('records past the retention window are pruned', function () {
    $project = Project::factory()->create(['retention_days' => 7]);

    $stale = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(10),
    ]);

    $fresh = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(1),
    ]);

    $this->artisan('model:prune', ['--model' => [Record::class]])->assertExitCode(0);

    expect(Record::find($stale->id))->toBeNull()
        ->and(Record::find($fresh->id))->not->toBeNull();
});

test('a project with retention disabled keeps its records', function () {
    $project = Project::factory()->create(['retention_days' => 0]);

    $ancient = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subYears(2),
    ]);

    $this->artisan('model:prune', ['--model' => [Record::class]])->assertExitCode(0);

    expect(Record::find($ancient->id))->not->toBeNull();
});

test('retention windows are scoped per project', function () {
    $short = Project::factory()->create(['retention_days' => 1]);
    $long = Project::factory()->create(['retention_days' => 30]);

    $prunedByShortWindow = Record::factory()->create([
        'project_id' => $short->id,
        'created_at' => now()->subDays(5),
    ]);

    $keptByLongWindow = Record::factory()->create([
        'project_id' => $long->id,
        'created_at' => now()->subDays(5),
    ]);

    $this->artisan('model:prune', ['--model' => [Record::class]])->assertExitCode(0);

    expect(Record::find($prunedByShortWindow->id))->toBeNull()
        ->and(Record::find($keptByLongWindow->id))->not->toBeNull();
});

test('the prune query compares against fixed cutoffs on every driver', function (string $grammar) {
    $this->freezeSecond();

    $short = Project::factory()->create(['retention_days' => 1]);
    $long = Project::factory()->create(['retention_days' => 30]);
    Project::factory()->create(['retention_days' => 0]);

    $query = (new Record)->prunable()->toBase();
    $connection = $query->getConnection();
    $sql = str_replace(['`', '"', '[', ']'], '', (new $grammar($connection))->compileSelect($query));

    expect($sql)
        ->toBe('select * from records where ((project_id = ? and created_at < ?) or (project_id = ? and created_at < ?))')
        ->and(array_map(strval(...), $query->getBindings()))
        ->toBe([
            (string) $short->id, (string) now()->subDays(1),
            (string) $long->id, (string) now()->subDays(30),
        ]);
})->with([
    'mysql' => MySqlGrammar::class,
    'mariadb' => MariaDbGrammar::class,
    'pgsql' => PostgresGrammar::class,
    'sqlite' => SQLiteGrammar::class,
    'sqlsrv' => SqlServerGrammar::class,
]);

test('the retention cutoff follows the application clock', function () {
    $this->travelTo(now()->addYear()->startOfSecond());

    $project = Project::factory()->create(['retention_days' => 7]);

    $expired = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(7)->subSecond(),
    ]);

    $atCutoff = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(7),
    ]);

    $this->artisan('model:prune', ['--model' => [Record::class]])->assertExitCode(0);

    $this->assertModelMissing($expired);
    $this->assertModelExists($atCutoff);
});

test('pruning finishes while records keep expiring', function () {
    $this->travelTo(now()->startOfSecond());

    $project = Project::factory()->create(['retention_days' => 7]);

    $expired = Record::factory()->count(3)->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(8),
    ]);

    $expiresDuringRun = Record::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subDays(7)->addMinute(),
    ]);

    Event::listen(ModelsPruned::class, fn () => $this->travel(1)->hours());

    expect((new Record)->pruneAll(2))->toBe(3);

    $expired->each(fn (Record $record) => $this->assertModelMissing($record));
    $this->assertModelExists($expiresDuringRun);
});

test('pruning does nothing when every project keeps its records', function () {
    $project = Project::factory()->create(['retention_days' => 0]);
    Record::factory()->create(['project_id' => $project->id, 'created_at' => now()->subYears(2)]);

    expect((new Record)->pruneAll())->toBe(0);
});
