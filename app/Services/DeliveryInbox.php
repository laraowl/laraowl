<?php

namespace App\Services;

use App\Jobs\ProcessInbox;
use App\Models\Project;
use App\Services\Dependencies\Inventory;
use App\Support\TelemetryPrivacy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class DeliveryInbox
{
    public function __construct(private IngestService $ingest) {}

    public function accept(Project $project, array $records, ?string $batchId = null): void
    {
        app(TelemetryPolicy::class)->admit($project, count($records));
        $records = Inventory::extract($project, $records);
        if (! $records) {
            return;
        }
        $id = strtolower($batchId ?? (string) Str::uuid());
        $clean = (new TelemetryPrivacy(config('laraowl.intake.redact_keys', [])))->clean($records);
        if (config('queue.default') === 'sync') {
            $this->ingest->ingest($project, $clean, $id);

            return;
        }

        $body = json_encode($clean, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $digest = hash('sha256', $body);
        $key = ['project_id' => $project->id, 'batch_id' => $id];
        $row = DB::transaction(function () use ($key, $body, $digest) {
            $stored = DB::table('ingest_receipts')->where($key)->value('payload_hash');
            if ($stored !== null) {
                if ($stored !== $digest) {
                    throw new ConflictHttpException('Batch ID conflict.');
                }

                return null;
            }
            $new = DB::table('delivery_inbox')->insertOrIgnore($key + [
                'body' => $body, 'digest' => $digest, 'created_at' => now(), 'available_at' => now()->addMinutes(2),
            ]);
            $entry = DB::table('delivery_inbox')->where($key)->sharedLock()->first();
            if (! $entry || $entry->digest !== $digest) {
                throw new ConflictHttpException('Batch ID conflict.');
            }

            return $new === 1 ? $entry->id : null;
        }, 3);
        if ($row !== null) {
            $this->enqueue($row);
        }
    }

    private function enqueue(int $id): void
    {
        try {
            ProcessInbox::dispatch($id);
        } catch (Throwable) {
            // The scheduler can recover even when the initial queue push fails.
            DB::table('delivery_inbox')->where('id', $id)->update(['available_at' => now()]);
            Log::warning('Ingest dispatch deferred.', ['inbox_id' => $id]);
        }
    }

    public function recover(): void
    {
        $ids = DB::table('delivery_inbox')->where('available_at', '<=', now())->orderBy('available_at')->limit(200)->pluck('id');
        foreach ($ids as $id) {
            if (DB::table('delivery_inbox')->where('id', $id)->where('available_at', '<=', now())
                ->update(['available_at' => now()->addMinutes(2)])) {
                $this->enqueue($id);
            }
        }
    }

    public function process(int $id): void
    {
        try {
            DB::transaction(function () use ($id) {
                $entry = DB::table('delivery_inbox')->where('id', $id)->lockForUpdate()->first();
                if (! $entry || ! $entry->available_at) {
                    return;
                }
                $project = Project::findOrFail($entry->project_id);
                $this->ingest->ingest($project, json_decode($entry->body, true, 512, JSON_THROW_ON_ERROR), $entry->batch_id);
                DB::table('delivery_inbox')->where('id', $id)->delete();
            }, 3);
        } catch (Throwable $failure) {
            DB::transaction(function () use ($id, $failure) {
                $entry = DB::table('delivery_inbox')->where('id', $id)->lockForUpdate()->first();
                if (! $entry || ! $entry->available_at) {
                    return;
                }
                $count = $entry->attempts + 1;
                $terminal = $failure instanceof ConflictHttpException || $count >= 5;
                DB::table('delivery_inbox')->where('id', $id)->update([
                    'attempts' => $count, 'available_at' => $terminal ? null : now()->addSeconds(15 * 2 ** $count),
                ]);
                Log::error('Ingest batch deferred.', ['inbox_id' => $id, 'terminal' => $terminal, 'cause' => $failure::class]);
            });
        }
    }
}
