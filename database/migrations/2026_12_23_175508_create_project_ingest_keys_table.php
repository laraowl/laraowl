<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->timestamp('legacy_token_revoked_at')->nullable();
        });
        Schema::create('project_ingest_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('prefix', 16);
            $table->char('digest', 64)->unique();
            $table->timestamp('created_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->index(['project_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_ingest_keys');
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('legacy_token_revoked_at'));
    }
};
