<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->char('identity', 64)->unique();
            $t->string('environment', 64);
            $t->string('definition', 64);
            $t->unsignedSmallInteger('version');
            $t->string('run_key', 96);
            $t->string('state', 32)->default('awaiting_start');
            $t->string('step', 32)->nullable();
            $t->string('next_owner', 64)->nullable();
            $t->bigInteger('start_ms')->nullable();
            $t->bigInteger('deadline_ms')->nullable();
            $t->bigInteger('finish_ms')->nullable();
            $t->bigInteger('check_ms')->nullable()->index();
            $t->unsignedInteger('attempt')->default(0);
            $t->timestamps();
            $t->index(['project_id', 'state', 'id']);
            $t->index(['project_id', 'id']);
        });
        Schema::create('flow_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('flow_runs')->cascadeOnDelete();
            $t->string('event_id', 96);
            $t->char('digest', 64);
            $t->string('step', 32);
            $t->string('service', 80);
            $t->unsignedInteger('attempt');
            $t->bigInteger('occurred_ms');
            $t->char('trace_hex', 32)->nullable();
            $t->string('release_name', 128)->nullable();
            $t->timestamp('created_at');
            $t->unique(['run_id', 'event_id']);
            $t->index(['run_id', 'occurred_ms']);
        });
        Schema::create('flow_observations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('flow_runs')->cascadeOnDelete();
            $t->string('kind', 32);
            $t->timestamp('created_at');
            $t->unique(['run_id', 'kind']);
        });
        Schema::create('flow_health', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('environment', 64);
            $t->string('service', 80);
            $t->bigInteger('observed_ms');
            $t->boolean('healthy');
            $t->unique(['project_id', 'environment', 'service']);
        });
    }

    public function down(): void
    {
        foreach (['flow_health', 'flow_observations', 'flow_events', 'flow_runs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
