<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('last_issue_number')->default(0);
        });
        Schema::table('issues', function (Blueprint $table) {
            $table->unsignedBigInteger('issue_number')->default(0);
        });

        // Rank the original insert IDs, independent of mutable timestamps and status.
        $ranked = 'SELECT id, ROW_NUMBER() OVER (PARTITION BY project_id ORDER BY id) AS num FROM issues';
        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb') {
            DB::statement("UPDATE issues i JOIN ($ranked) r ON r.id = i.id SET i.issue_number = r.num");
        } else {
            DB::statement("UPDATE issues SET issue_number = r.num FROM ($ranked) r WHERE r.id = issues.id");
        }

        Schema::table('issues', function (Blueprint $table) {
            $table->unique(['project_id', 'issue_number']);
        });
        DB::statement('UPDATE projects SET last_issue_number = COALESCE(
            (SELECT MAX(issue_number) FROM issues WHERE project_id = projects.id), 0
        )');

        $this->remapPendingLinks('id', 'issue_number');
    }

    // In-app notices retain their foreign keys. Only unsent mail and integrations embed URLs.
    private function remapPendingLinks(string $from, string $to): void
    {
        DB::table('alert_deliveries')->whereIn('transport', ['email', 'integration'])
            ->whereNotNull('payload')->select('id', 'project_id', 'payload')
            ->chunkById(250, function ($rows) use ($from, $to) {
                foreach ($rows as $row) {
                    $payload = json_decode($row->payload);
                    if (! is_array($payload) || ! is_string($payload[3] ?? null)
                        || ! preg_match('~/issues/([1-9][0-9]{0,17})(?=[?#]|$)~', $payload[3], $match)) {
                        continue;
                    }
                    $number = DB::table('issues')->where('project_id', $row->project_id)
                        ->where($from, $match[1])->value($to);
                    $payload[3] = str_replace($match[0], $number ? '/issues/'.$number : '/issues', $payload[3]);
                    DB::table('alert_deliveries')->where('id', $row->id)->where('payload', $row->payload)
                        ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
                }
            });
    }

    public function down(): void
    {
        $this->remapPendingLinks('issue_number', 'id');
        Schema::table('issues', function (Blueprint $table) {
            $table->dropUnique(['project_id', 'issue_number']);
        });
        Schema::table('issues', function (Blueprint $table) {
            $table->dropColumn('issue_number');
        });
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('last_issue_number');
        });
    }
};
