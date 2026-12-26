<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->char('identity', 64);
            $table->char('scope', 64);
            $table->string('name', 128);
            $table->string('service', 128);
            $table->string('environment', 64);
            $table->string('branch', 128)->nullable();
            $table->string('repository', 128)->nullable();
            $table->string('commit_sha', 64)->nullable();
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('errors')->default(0);
            $table->json('latencies')->nullable();
            $table->double('p95_ms')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'identity']);
            $table->index(['project_id', 'scope', 'id']);
        });
        Schema::table('issues', function (Blueprint $table) {
            foreach (['first', 'last', 'regressed', 'fixed'] as $field) {
                $table->char($field.'_release', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn(['first_release', 'last_release', 'regressed_release', 'fixed_release']));
        Schema::dropIfExists('project_releases');
    }
};
