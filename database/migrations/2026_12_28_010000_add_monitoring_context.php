<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_releases', fn (Blueprint $table) => $table->text('resource_totals')->nullable());
        Schema::table('alert_gates', fn (Blueprint $table) => $table->unsignedBigInteger('owner_issue_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('alert_gates', fn (Blueprint $table) => $table->dropColumn('owner_issue_id'));
        Schema::table('project_releases', fn (Blueprint $table) => $table->dropColumn('resource_totals'));
    }
};
