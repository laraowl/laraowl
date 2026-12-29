<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_reports', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->index('project_id');
            $table->string('period', 4);
            $table->string('ordering', 32);
            $table->string('direction', 4);
            $table->uuid('revision');
            $table->timestamp('requested_at')->index();
            $table->timestamp('built_at')->nullable();
            $table->longText('payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_reports');
    }
};
