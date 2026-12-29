<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dependency_instances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('scope', 64);
            $t->string('instance', 64);
            $t->string('service', 100);
            $t->string('environment', 64);
            $t->string('ecosystem', 16)->index();
            $t->string('digest', 64);
            $t->string('release', 120)->nullable();
            $t->unsignedBigInteger('observed');
            $t->timestamp('seen_at')->index();
            $t->json('inventory');
            $t->json('previous')->nullable();
            $t->json('report')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->boolean('dirty')->default(true)->index();
            $t->unique(['project_id', 'scope', 'instance'], 'dep_scope_instance');
        });
        Schema::create('dependency_advisories', function (Blueprint $t) {
            $t->id();
            $t->string('ecosystem', 16);
            $t->string('advisory', 128);
            $t->string('package', 160);
            $t->json('data');
            $t->index(['ecosystem', 'package']);
            $t->index(['ecosystem', 'advisory']);
        });
        Schema::create('dependency_feeds', function (Blueprint $t) {
            $t->string('ecosystem', 32)->primary();
            $t->timestamp('synced_at')->nullable();
            $t->string('cursor')->nullable();
            $t->boolean('failed')->default(false);
        });
        Schema::create('dependency_findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('scope', 64);
            $t->string('fingerprint', 64);
            $t->string('severity', 16);
            $t->json('data');
            $t->foreignId('issue_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('first_seen');
            $t->timestamp('resolved')->nullable();
            $t->timestamp('muted_until')->nullable();
            $t->string('reason')->nullable();
            $t->unique(['project_id', 'fingerprint']);
            $t->index(['project_id', 'resolved', 'severity']);
        });
    }

    public function down(): void
    {
        foreach (['findings', 'feeds', 'advisories', 'instances'] as $table) {
            Schema::dropIfExists('dependency_'.$table);
        }
    }
};
