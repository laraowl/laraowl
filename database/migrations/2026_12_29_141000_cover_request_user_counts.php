<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Keep the existing uniqueness constraint. Only request buckets need
        // the count on the index for the dashboard's per-user ranking.
        DB::statement(<<<'SQL'
            CREATE INDEX CONCURRENTLY owl_request_user_counts
            ON record_user_buckets (project_id, bucket, user_key) INCLUDE ("count")
            WHERE type = 'request'
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS owl_request_user_counts');
        }
    }
};
