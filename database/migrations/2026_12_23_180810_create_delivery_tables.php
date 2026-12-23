<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingest_receipts', fn (Blueprint $t) => $t->unsignedInteger('accepted_count')->default(0));
        Schema::create('delivery_inbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->uuid('batch_id');
            $t->char('digest', 64);
            $t->longText('body');
            $t->timestamp('created_at');
            $t->timestamp('available_at')->nullable()->index();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unique(['project_id', 'batch_id']);
        });
        Schema::create('delivery_outbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('integration_id')->nullable()->constrained()->cascadeOnDelete();
            $t->longText('body');
            $t->timestamp('created_at');
            $t->timestamp('available_at')->nullable()->index();
            $t->uuid('lease')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
        });
        Schema::create('alert_gates', function (Blueprint $t) {
            $t->string('gate', 128)->primary();
            $t->foreignId('rule_id')->constrained('alert_rules')->cascadeOnDelete();
            $t->timestamp('until_at')->nullable()->index();
        });
        Schema::create('event_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->char('identity', 64);
            $t->char('digest', 64);
            $t->timestamp('created_at')->index();
            $t->unique(['project_id', 'identity']);
        });
        Schema::table('records', function (Blueprint $t) {
            $t->char('trace_hex', 32)->nullable();
            $t->char('span_hex', 16)->nullable();
            $t->char('parent_hex', 16)->nullable();
            $t->string('service_name', 128)->nullable();
            $t->string('environment_name', 64)->nullable();
            $t->string('release_name', 128)->nullable();
            $t->bigInteger('duration_ns')->nullable();
            $t->bigInteger('event_ns')->nullable();
            $t->index(['project_id', 'trace_hex', 'id'], 'records_trace_cursor');
        });
    }

    public function down(): void
    {
        Schema::table('records', function (Blueprint $t) {
            $t->dropIndex('records_trace_cursor');
            $t->dropColumn(['trace_hex', 'span_hex', 'parent_hex', 'service_name', 'environment_name', 'release_name', 'duration_ns', 'event_ns']);
        });
        Schema::table('ingest_receipts', fn (Blueprint $t) => $t->dropColumn('accepted_count'));
        foreach (['event_receipts', 'alert_gates', 'delivery_outbox', 'delivery_inbox'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
