<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class IngestReceipts
{
    /**
     * The unique constraint arbitrates concurrent deliveries. A failed
     * transaction releases the receipt along with its rows and rollups.
     */
    public static function claim(int $projectId, string $batchId, array $records): bool
    {
        $key = ['project_id' => $projectId, 'batch_id' => $batchId];
        $hash = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        if (DB::table('ingest_receipts')->insertOrIgnore($key + [
            'payload_hash' => $hash,
            'created_at' => now(),
        ]) === 1) {
            return true;
        }

        // A duplicate insert can already hold a shared InnoDB lock. Keep a
        // current read without competing to upgrade that lock on every replay.
        $stored = DB::table('ingest_receipts')->where($key)->sharedLock()->value('payload_hash');
        if ($stored === null) {
            throw new RuntimeException('Could not record ingest receipt.');
        }

        if ($stored !== $hash) {
            throw new ConflictHttpException('This batch ID was already used for different records.');
        }

        return false;
    }

    public static function prune(): void
    {
        DB::table('ingest_receipts')->select('id')
            ->where('created_at', '<', now()->subHours(24))
            ->chunkById(500, function ($chunk) {
                DB::table('ingest_receipts')->whereIn('id', $chunk->pluck('id'))->delete();
            });
    }
}
