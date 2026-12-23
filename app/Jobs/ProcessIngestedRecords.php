<?php

namespace App\Jobs;

use App\Models\Project;
use App\Services\IngestService;
use App\Support\TelemetryPrivacy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class ProcessIngestedRecords implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    // Let the failed transaction release its locks before the queue retries.
    public $backoff = [1, 3];

    protected $project;

    protected $records = [];

    // A missing value is valid for jobs serialized before this field existed.
    protected ?string $batchId = null;

    protected ?string $compressed = null;

    /**
     * Create a new job instance.
     */
    public function __construct(Project $project, array $records, ?string $batchId = null)
    {
        $this->project = $project;
        $this->batchId = strtolower($batchId ?? (string) Str::uuid());
        $records = (new TelemetryPrivacy(config('laraowl.intake.redact_keys', [])))->clean($records);
        // Keep small and synchronous jobs cheap. Text encoding keeps queue JSON valid.
        if (count($records) >= 25 && config('laraowl.compress_ingest') && config('queue.default') !== 'sync'
            && function_exists('gzencode')) {
            $json = json_encode($records, JSON_PRESERVE_ZERO_FRACTION);
            if ($json !== false && strlen($json) >= 4096) {
                $bytes = gzencode($json, 1);
                if ($bytes !== false && strlen($bytes) * 4 < strlen($json) * 3) {
                    $this->compressed = base64_encode($bytes);

                    return;
                }
            }
        }

        $this->records = $records;
    }

    /**
     * Execute the job.
     */
    public function handle(IngestService $ingestService): void
    {
        $records = $this->records;
        if ($this->compressed !== null) {
            $records = json_decode(gzdecode(base64_decode($this->compressed, true)), true, 512, JSON_THROW_ON_ERROR);
        }

        $ingestService->ingest($this->project, $records, $this->batchId);
    }
}
