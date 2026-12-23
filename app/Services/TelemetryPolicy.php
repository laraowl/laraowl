<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\DB;

/** Replaceable local admission and accounting. No remote calls in these methods. */
class TelemetryPolicy
{
    public function admit(Project $project, int $count): void
    {
        abort_if($count > max(1, (int) config('laraowl.intake.max_records')), 413);
    }

    public function recordUsage(int $projectId, string $batchId, int $fresh): void
    {
        DB::table('ingest_receipts')->where(['project_id' => $projectId, 'batch_id' => $batchId])->update(['accepted_count' => $fresh]);
    }

    public function prune(): void
    {
        IngestReceipts::prune();
        DB::table('event_receipts')->where('created_at', '<', now()->subDay())->delete();
        DB::table('flow_health')->where('observed_ms', '<', FlowLedger::nowMs() - 86400000)->delete();
        DB::table('flow_runs')->whereNull('check_ms')->where('updated_at', '<', now()->subDays(config('laraowl.flow_retention_days')))->delete();
        foreach (['delivery_inbox', 'delivery_outbox'] as $table) {
            DB::table($table)->whereNull('available_at')->where('created_at', '<', now()->subDays(config('laraowl.quarantine_days')))->delete();
        }
    }
}
