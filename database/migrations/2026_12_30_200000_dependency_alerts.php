<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', fn (Blueprint $table) => $table->string('dependency_alert_level', 12)->nullable());
        // No new external recipients on upgrade. Owners can choose destinations.
        DB::table('projects')->select('id')->whereNotExists(fn ($q) => $q->from('alert_rules')
            ->whereColumn('alert_rules.project_id', 'projects.id')->where('event_type', 'vulnerable_dependency'))
            ->chunkById(100, function ($projects) {
                DB::table('alert_rules')->insert($projects->map(fn ($p) => [
                    'project_id' => $p->id, 'name' => 'Vulnerable dependency', 'event_type' => 'vulnerable_dependency',
                    'is_enabled' => true, 'settings' => json_encode(['inbox_enabled' => true, 'email_enabled' => false]),
                    'created_at' => now(), 'updated_at' => now(),
                ])->all());
            });
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('event_type', 'vulnerable_dependency')->delete();
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('dependency_alert_level'));
    }
};
