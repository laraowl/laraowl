<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IngestKeys
{
    private const PREFIX = 'owl_ing_';

    public static function resolve(string $token): ?Project
    {
        if (strlen($token) > 64) {
            return null;
        }

        if (str_starts_with($token, self::PREFIX)) {
            return Project::whereIn('id', DB::table('project_ingest_keys')
                ->select('project_id')
                ->where('digest', hash('sha256', $token))
                ->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            )->first();
        }

        $project = Project::whereNull('legacy_token_revoked_at')->where('api_token', $token)->first();

        // Some SQL collations are case-insensitive.
        return $project && hash_equals($project->api_token, $token) ? $project : null;
    }

    public static function hasActive(Project $project): bool
    {
        return $project->legacy_token_revoked_at === null || DB::table('project_ingest_keys')
            ->where('project_id', $project->id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    public static function listing(Project $project): array
    {
        return DB::table('project_ingest_keys')
            ->where('project_id', $project->id)->whereNull('revoked_at')
            ->orderByDesc('id')->get(['id', 'name', 'prefix', 'expires_at'])->map(function ($key) {
                if ($key->expires_at !== null) {
                    $key->expires_at = Carbon::parse($key->expires_at)->toIso8601String();
                }

                return $key;
            })->all();
    }

    public static function issue(Project $project, string $name, ?int $days): array
    {
        $token = self::PREFIX.Str::random(48);
        $prefix = substr($token, 0, 16);
        $created = now();
        $id = DB::table('project_ingest_keys')->insertGetId([
            'project_id' => $project->id,
            'name' => $name,
            'prefix' => $prefix,
            'digest' => hash('sha256', $token),
            'created_at' => $created,
            'expires_at' => $days === null ? null : $created->copy()->addDays($days),
        ]);

        return compact('id', 'prefix', 'token');
    }

    public static function revoke(Project $project, string $key): void
    {
        if ($key === 'legacy') {
            // Replace the old value too, so a code rollback cannot reactivate it.
            Project::whereKey($project->id)->whereNull('legacy_token_revoked_at')
                ->update(['legacy_token_revoked_at' => now(), 'api_token' => Str::random(64)]);

            return;
        }

        $updated = DB::table('project_ingest_keys')->where('project_id', $project->id)
            ->where('id', $key)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        abort_unless($updated, 404);
    }
}
