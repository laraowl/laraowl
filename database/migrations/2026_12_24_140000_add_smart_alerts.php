<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NOTICE = ['id', 'project_id', 'title', 'message', 'created_at'];

    private const READS = ['notice_id', 'user_id', 'read_at'];

    private function advanceSequence(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('$table','id'), COALESCE(MAX(id),1), COUNT(*)>0) FROM $table");
        }
    }

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::statement('LOCK TABLE project_notices, project_notice_reads, delivery_outbox IN ACCESS EXCLUSIVE MODE');
        }
        Schema::table('issues', function (Blueprint $table) {
            $table->string('root_key', 64)->nullable();
            $table->index(['project_id', 'root_key']);
            $table->unsignedInteger('traces_count')->default(0);
            $table->unsignedInteger('regressions')->default(0);
            $table->unsignedBigInteger('episode_start')->nullable();
            $table->unsignedInteger('episode_count')->default(0);
            $table->boolean('manual_priority')->default(false);
        });
        DB::table('issues')->where('priority', '!=', 'none')->update(['manual_priority' => true]);
        Schema::table('records', function (Blueprint $table) {
            $table->index(['issue_id', 'user_key', 'id'], 'issue_user_impact');
            $table->index(['issue_id', 'trace_hex', 'id'], 'issue_trace_impact');
        });
        Schema::create('issue_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rule_id')->constrained('alert_rules')->cascadeOnDelete();
            $table->unique(['issue_id', 'rule_id']);
            $table->timestamp('opened_at');
            $table->timestamp('escalate_at')->nullable()->index();
            $table->boolean('waiting_for_repeat')->default(false);
            $table->timestamp('escalated_at')->nullable();
        });
        Schema::create('alert_schedules', function (Blueprint $t) {
            $t->foreignId('project_id')->primary()->constrained()->cascadeOnDelete();
            $t->timestamp('maintenance_until')->nullable();
            $t->string('quiet_from', 5)->nullable();
            $t->string('quiet_to', 5)->nullable();
            $t->string('timezone', 64)->default('UTC');
        });
        Schema::create('alert_incidents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->char('active_key', 64)->nullable()->unique();
            $t->string('kind', 40);
            $t->string('title');
            $t->foreignId('issue_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('state', 20)->default('firing');
            $t->timestamp('opened_at');
            $t->timestamp('last_seen_at');
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedBigInteger('hits')->default(0);
            $t->unsignedBigInteger('affected')->default(0);
            $t->unsignedBigInteger('notifications')->default(0);
            $t->index(['project_id', 'state', 'id']);
            $t->index(['issue_id', 'state']);
        });
        Schema::create('alert_preferences', function (Blueprint $table) {
            $table->foreignId('membership_id')->constrained('team_members')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->primary(['membership_id', 'project_id']);
            $table->json('flags');
        });

        $this->createDeliveries();
        // Preserve existing inbox links, read positions and pending integration retries.
        DB::table('alert_deliveries')->insertUsing(self::NOTICE, DB::table('project_notices')->select(self::NOTICE));
        $this->advanceSequence('alert_deliveries');
        DB::table('alert_reads')->insertUsing(self::READS, DB::table('project_notice_reads')->select(self::READS));
        $outbox = DB::table('delivery_outbox')->whereNotNull('integration_id');
        DB::table('alert_deliveries')->insertUsing(
            ['project_id', 'integration_id', 'payload', 'attempts', 'lease', 'created_at', 'available_at', 'transport', 'channel', 'status'],
            (clone $outbox)->select('project_id', 'integration_id', 'body', 'attempts', 'lease', 'created_at', 'available_at')
                ->selectRaw("'integration', 'Integration', case when available_at is null then 'failed' when attempts > 0 then 'retry' else 'queued' end")
        );
        $outbox->delete();
        Schema::drop('project_notice_reads');
        Schema::drop('project_notices');

        // Keep the old heartbeat subscription and add a separate job rule, including its destinations.
        DB::table('alert_rules')->where('event_type', 'heartbeat_failed')->where('name', 'Background Job Failed')
            ->chunkById(100, function ($rules) {
                foreach ($rules as $rule) {
                    DB::table('alert_rules')->where('id', $rule->id)->update(['name' => 'Missed heartbeat']);
                    $copy = (array) $rule;
                    unset($copy['id']);
                    $copy['event_type'] = 'job_failed';
                    $settings = json_decode($copy['settings'] ?? '{}', true);
                    $copy['settings'] = json_encode(['split_from' => $rule->id] + $settings);
                    $id = DB::table('alert_rules')->insertGetId($copy);
                    foreach (DB::table('alert_rule_integration')->where('alert_rule_id', $rule->id)->pluck('integration_id') as $target) {
                        DB::table('alert_rule_integration')->insert(['alert_rule_id' => $id, 'integration_id' => $target]);
                    }
                }
            });
    }

    public function createDeliveries(): void
    {
        Schema::create('alert_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('incident_id')->nullable()->constrained('alert_incidents')->nullOnDelete();
            $t->string('transport', 20)->default('inbox');
            $t->string('channel', 100)->default('Inbox');
            $t->string('status', 100)->default('Published');
            $t->string('category', 40)->nullable();
            $t->text('title')->nullable();
            $t->text('message')->nullable();
            $t->string('target_type', 40)->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->foreignId('membership_id')->nullable()->constrained('team_members')->cascadeOnDelete();
            $t->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            $t->char('dedupe_key', 64)->nullable()->unique();
            $t->char('recipient_hash', 64)->nullable();
            $t->longText('payload')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('available_at')->nullable();
            $t->uuid('lease')->nullable();
            $t->timestamp('created_at')->index();
            $t->timestamp('sent_at')->nullable();
            $t->index(['transport', 'available_at', 'id']);
            $t->index(['project_id', 'transport', 'id']);
            $t->index(['project_id', 'created_at', 'id']);
            $t->index(['membership_id', 'project_id', 'id']);
        });
        Schema::create('alert_reads', function (Blueprint $t) {
            $t->foreignId('notice_id')->constrained('alert_deliveries')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamp('read_at');
            $t->primary(['notice_id', 'user_id']);
        });

    }

    public function down(): void
    {
        (require __DIR__.'/2026_12_16_000001_create_project_notices.php')->up();
        DB::table('project_notices')->insertUsing(self::NOTICE, DB::table('alert_deliveries')->where('transport', 'inbox')->select(self::NOTICE));
        $this->advanceSequence('project_notices');
        DB::table('project_notice_reads')->insertUsing(self::READS, DB::table('alert_reads')->select(self::READS));
        DB::table('delivery_outbox')->insertUsing(['project_id', 'integration_id', 'body', 'attempts', 'lease', 'created_at', 'available_at'],
            DB::table('alert_deliveries')->where('transport', 'integration')->whereNotNull('payload')->whereNotNull('integration_id')
                ->select('project_id', 'integration_id', 'payload', 'attempts', 'lease', 'created_at', 'available_at'));
        Schema::drop('alert_reads');
        Schema::drop('alert_deliveries');
        Schema::drop('alert_preferences');
        DB::table('alert_rules')->where('event_type', 'job_failed')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $source = json_decode($row->settings ?? '{}', true)['split_from'] ?? null;
                if ($source && $row->name === 'Background Job Failed' && DB::table('alert_rules')->where('project_id', $row->project_id)
                    ->where('id', $source)->where('name', 'Missed heartbeat')->update(['name' => 'Background Job Failed'])) {
                    DB::table('alert_rules')->where('id', $row->id)->delete();
                }
            }
        });
        Schema::dropIfExists('alert_incidents');
        Schema::dropIfExists('alert_schedules');
        Schema::dropIfExists('issue_alerts');
        Schema::table('records', function (Blueprint $table) {
            $table->dropIndex('issue_user_impact');
            $table->dropIndex('issue_trace_impact');
        });
        Schema::table('issues', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'root_key']);
            $table->dropColumn(['root_key', 'traces_count', 'regressions', 'episode_start', 'episode_count', 'manual_priority']);
        });
    }
};
