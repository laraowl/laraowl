<?php

namespace App\Services\Dependencies;

use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

final class Inventory
{
    public const ECOSYSTEMS = ['Packagist', 'Go', 'crates.io'];

    public static function extract(Project $project, array $records): array
    {
        foreach ($records as $k => $row) {
            if (($row['t'] ?? null) !== 'custom-event' || ! isset($row['payload']['inventory_v1'])) {
                continue;
            }
            unset($records[$k]);
            if (config('dependencies.enabled') && RateLimiter::attempt('inventory:'.$project->id, 120, fn () => true, 60)) {
                self::receive($project, $row);
            }
        }

        return array_values($records);
    }

    private static function label(mixed $s, string $default, int $max = 100): string
    {
        return is_string($s) && strlen($s) <= $max && preg_match('~^[a-zA-Z0-9_.:+-]+$~D', $s) && ! preg_match('/owl_ing_|secret|token|password/i', $s) ? $s : $default;
    }

    public static function receive(Project $project, array $row): void
    {
        if (! Policy::enabled($project)) {
            return;
        }
        $d = $row['payload']['inventory_v1'] ?? null;
        $eco = $d['ecosystem'] ?? null;
        if (! in_array($eco, self::ECOSYSTEMS, true)) {
            return;
        }
        foreach (['instance', 'digest'] as $k) {
            if (! is_string($d[$k] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $d[$k])) {
                return;
            }
        }
        $observed = $row['timestamp'] ?? null;
        if (! is_numeric($observed) || $observed < time() - 86400 || $observed > time() + 300) {
            return;
        }
        $service = self::label($row['service_name'] ?? null, 'default');
        $env = self::label($row['environment'] ?? null, 'unknown', 64);
        $release = self::label($row['deploy'] ?? null, '', 120);
        $scope = hash('sha256', json_encode([$service, $env, $eco]));
        $key = ['project_id' => $project->id, 'scope' => $scope, 'instance' => $d['instance']];
        $items = $d['items'] ?? null;
        if ($items !== null) {
            if (! is_array($items) || ! array_is_list($items) || ! count($items) || count($items) > 1000) {
                return;
            }
            foreach ($items as $item) {
                if (! is_array($item) || ! array_is_list($item) || count($item) !== 3 || ! is_string($item[0]) || ! preg_match('~^[A-Za-z0-9][a-zA-Z0-9_./-]{0,149}$~D', $item[0]) || str_contains($item[0], '..') || str_contains($item[0], 'owl_ing_') || ! is_string($item[1]) || ! preg_match('/^[0-9][a-zA-Z0-9.+_-]{0,63}$/D', $item[1]) || ! in_array($item[2], ['runtime', 'extension', 'framework', 'direct', 'transitive', 'linked'], true)) {
                    return;
                }
            }
        }
        $source = $d['source'] ?? 'unknown';
        if (! in_array($source, ['installed', 'lock', 'binary', 'cargo', 'runtime'], true)) {
            return;
        }
        $inventory = json_encode(['items' => $items, 'omitted' => max(0, min(100000, (int) ($d['omitted'] ?? 0))), 'source' => $source], JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($project, $key, $items, $inventory, $d, $observed, $release, $eco, $env, $service) {
            $q = DB::table('dependency_instances')->where($key);
            if (! (clone $q)->exists()) {
                Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            }
            $prev = $q->lockForUpdate()->first();
            $stamp = (int) ($observed * 1000000);
            if ($prev && $prev->observed >= $stamp) {
                return;
            }
            $values = ['observed' => $stamp, 'seen_at' => now()];
            if ($prev && $prev->seen_at >= now()->subHours(config('dependencies.ttl'))->toDateTimeString() && $prev->digest === $d['digest'] && $prev->release === $release && (! $items || json_decode($inventory, true) == json_decode($prev->inventory, true))) {
                $q->update($values);

                return;
            }
            if (! $items && (! $prev || $prev->digest !== $d['digest'])) {
                return;
            }
            if (! $prev) {
                $nodes = DB::table('dependency_instances')->where('project_id', $project->id);
                if ((clone $nodes)->count() >= 250) {
                    $expired = $nodes->where('seen_at', '<', now()->subHours(config('dependencies.ttl')))->oldest('seen_at')->value('id');
                    if (! $expired || ! DB::table('dependency_instances')->where('id', $expired)->where('seen_at', '<', now()->subHours(config('dependencies.ttl')))->delete()) {
                        return;
                    }
                }

            }
            $values += ['inventory' => $items ? $inventory : $prev->inventory, 'digest' => $d['digest'], 'release' => $release, 'ecosystem' => $eco, 'service' => $service, 'environment' => $env, 'dirty' => true, 'report' => null, 'checked_at' => null];
            if ($prev) {
                $values['previous'] = json_encode(['release' => $prev->release, 'items' => json_decode($prev->inventory, true)['items']]);
            }
            DB::table('dependency_instances')->updateOrInsert($key, $values);
        }, 3);
    }
}
