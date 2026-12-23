<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;

test('benchmark ingestion and dashboard reads', function () {
    if (! getenv('OWL_BENCH')) {
        $this->markTestSkipped('Opt-in benchmark');
    }
    expect(DB::connection()->getDriverName())->toBeIn(['mysql', 'pgsql', 'sqlite']);
    $this->freezeTime();
    $project = Project::factory()->create();
    $ingest = app(IngestService::class);
    $read = app(RecordService::class);
    $count = 0;
    DB::listen(function () use (&$count) {
        $count++;
    });
    $measure = function ($label, $fn) use (&$count) {
        $times = $peaks = [];
        for ($i = 0; $i <= 11; $i++) {
            DB::beginTransaction();
            gc_collect_cycles();
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $count = 0;
            $start = hrtime(true);
            $fn();
            $elapsed = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage() - $base;
            DB::rollBack();
            if ($i) {
                $times[] = $elapsed;
                $peaks[] = $peak;
            }
        }
        sort($times);
        sort($peaks);
        fprintf(STDERR, "\n%s median=%.2f max=%.2f KiB=%.1f SQL=%d", $label, $times[5], $times[10], $peaks[5] / 1024, $count);
    };
    foreach (['query' => [50, 500, 2000], 'request' => [500], 'mixed' => [500]] as $kind => $sizes) {
        foreach ($sizes as $size) {
            $batch = [];
            for ($i = 0; $i < $size; $i++) {
                $type = $kind === 'mixed' ? ['request', 'query', 'query', 'query', 'log'][$i % 5] : $kind;
                $batch[] = ['t' => $type, 'sql' => 'select '.$i % 20, 'duration' => 2000, 'status_code' => 200, 'user' => (string) (1 + $i % 20)];
            }
            $measure("$kind-$size", fn () => $ingest->ingest($project, $batch));
        }
    }
    $ingest->ingest($project, collect(range(1, 20))->map(fn ($id) => ['t' => 'request', 'user' => $id, 'status_code' => 200])->all());
    for ($j = 1; $j <= 20; $j++) {
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = ['t' => 'user', 'id' => (string) (1 + $i % 20), 'name' => 'User '.$j, 'padding' => str_repeat('a', 512)];
        }
        $ingest->ingest($project, $rows);
        if (in_array($j, [2, 20])) {
            $measure('users-'.($j * 500), fn () => $read->getUserStats($project, '24h'));
        }
    }
});
