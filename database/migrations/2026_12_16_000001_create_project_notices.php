<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->text('title');
            $table->text('message');
            $table->timestamp('created_at')->index();
            $table->index(['project_id', 'id']);
        });
        Schema::create('project_notice_reads', function (Blueprint $table) {
            $table->foreignId('notice_id')->constrained('project_notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->primary(['notice_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_notice_reads');
        Schema::dropIfExists('project_notices');
    }
};
