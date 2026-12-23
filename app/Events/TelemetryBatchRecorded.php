<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Synchronous extension point inside the ingest transaction. Listeners may
 * stage local work on the same connection. Do not perform external I/O here.
 */
final readonly class TelemetryBatchRecorded
{
    use Dispatchable;

    /** @param list<array<string, mixed>> $records */
    public function __construct(
        public int $projectId,
        public string $batchId,
        public array $records,
        public CarbonInterface $recordedAt,
        public array $ordinals,
    ) {}

    public function occurrenceId(int $index): string
    {
        $record = $this->records[$index] ?? throw new \OutOfBoundsException;

        return isset($record['event_id'])
            ? $this->projectId.':event:'.$record['event_id']
            : $this->projectId.':batch:'.$this->batchId.':'.$this->ordinals[$index];
    }
}
