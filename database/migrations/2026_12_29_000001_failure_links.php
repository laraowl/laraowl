<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('failure_links', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 64);
            $table->string('execution', 64)->nullable();
            $table->string('kind', 16);
            $table->foreignId('issue_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->index();
            $table->primary(['project_id', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('failure_links');
    }
};
