<?php

namespace App\Services\Dependencies;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

final class Feed
{
    private const BASE = 'https://storage.googleapis.com/osv-vulnerabilities/';

    /** FIRST CVSS v3.0 / v3.1 base formula. Other versions remain unclassified. */
    public static function severity(string $vector): string
    {
        $parts = explode('/', $vector);
        if (! in_array(array_shift($parts), ['CVSS:3.0', 'CVSS:3.1'], true)) {
            return 'unknown';
        }
        $m = [];
        foreach ($parts as $p) {
            $pair = explode(':', $p);
            if (count($pair) !== 2 || isset($m[$pair[0]])) {
                return 'unknown';
            }
            $m[$pair[0]] = $pair[1];
        }
        if (! in_array($m['S'] ?? null, ['C', 'U'], true)) {
            return 'unknown';
        }
        $changed = $m['S'] === 'C';
        $impact = ['N' => 0, 'L' => 0.22, 'H' => 0.56];
        $weights = ['AV' => ['N' => 0.85, 'A' => 0.62, 'L' => 0.55, 'P' => 0.2], 'AC' => ['L' => 0.77, 'H' => 0.44],
            'PR' => ['N' => 0.85, 'L' => $changed ? 0.68 : 0.62, 'H' => $changed ? 0.5 : 0.27], 'UI' => ['N' => 0.85, 'R' => 0.62],
            'C' => $impact, 'I' => $impact, 'A' => $impact];
        foreach ($weights as $key => $weight) {
            if (! isset($weight[$m[$key] ?? ''])) {
                return 'unknown';
            }
            $m[$key] = $weight[$m[$key]];
        }
        $iss = 1 - (1 - $m['C']) * (1 - $m['I']) * (1 - $m['A']);
        $impact = $changed ? 7.52 * ($iss - 0.029) - 3.25 * ($iss - 0.02) ** 15 : 6.42 * $iss;
        if ($impact <= 0) {
            return 'unknown';
        }
        $base = ($changed ? 1.08 : 1) * ($impact + 8.22 * $m['AV'] * $m['AC'] * $m['PR'] * $m['UI']);
        $score = ceil(round(min(10, $base), 5) * 10) / 10;

        return match (true) {
            $score >= 9 => 'critical',$score >= 7 => 'high',$score >= 4 => 'medium',default => 'low'
        };
    }

    public static function fresh(string $eco): bool
    {
        if ($eco === 'Packagist' && DB::table('dependency_feeds')->where('ecosystem', 'Composer')
            ->where(fn ($q) => $q->where('failed', true)->orWhereNull('synced_at')->orWhere('synced_at', '<', now()->subHours(24)))->exists()) {
            return false;
        }

        return DB::table('dependency_feeds')->where('ecosystem', $eco)->where('failed', false)->where('synced_at', '>=', now()->subHours(24))->exists();
    }

    public static function sync(string $eco, ?string $file = null): void
    {
        if (! in_array($eco, Inventory::ECOSYSTEMS, true)) {
            throw new RuntimeException('Unsupported ecosystem');
        }
        $temp = null;
        try {
            $cursor = DB::table('dependency_feeds')->where('ecosystem', $eco)->value('cursor');
            $base = self::BASE.$eco.'/';
            if (! $file && $cursor && ! (now()->dayOfWeek === 0 && now()->hour === 0)) {
                $delta = [];
                $csv = Http::timeout(45)->get($base.'modified_id.csv')->throw()->body();
                if (! str_contains($csv, ',')) {
                    throw new RuntimeException('Invalid OSV index');
                }
                foreach (explode("\n", $csv) as $line) {
                    if (! trim($line)) {
                        continue;
                    }
                    [$stamp,$id] = explode(',', trim($line), 2);
                    if (strtotime($stamp) === false) {
                        throw new RuntimeException('Invalid OSV timestamp');
                    }
                    if (strtotime($stamp) <= (int) $cursor) {
                        continue;
                    }
                    if (! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
                        throw new RuntimeException('Invalid OSV ID');
                    }
                    if (count($delta) > 80) {
                        break;
                    }
                    $delta[$id] = strtotime($stamp);
                }
                if (count($delta) <= 80) {
                    $records = [];
                    foreach ($delta as $id => $stamp) {
                        $record = Http::timeout(12)->get($base.$id.'.json')->throw()->json();
                        if (($record['id'] ?? null) !== $id) {
                            throw new RuntimeException('Unexpected OSV record');
                        }
                        $records[] = $record;
                    }
                    self::import($eco, $records, false);

                    return;
                }
            }
            if (! $file) {
                $file = $temp = tempnam(sys_get_temp_dir(), 'owl-feed');
                Http::timeout(180)->sink($file)->get($base.'all.zip')->throw();
            }
            if (! is_file($file) || filesize($file) > 300000000) {
                throw new RuntimeException('Invalid advisory archive');
            }
            $zip = new ZipArchive;
            if ($zip->open($file) !== true) {
                throw new RuntimeException('Cannot open advisory archive');
            }
            try {
                self::import($eco, (function () use ($zip) {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $stat = $zip->statIndex($i);
                        if (! str_ends_with($stat['name'], '.json')) {
                            continue;
                        }
                        if ($stat['size'] > 16000000) {
                            throw new RuntimeException('Advisory too large');
                        }
                        yield json_decode($zip->getFromIndex($i), true, 64, JSON_THROW_ON_ERROR);
                    }
                })(), true);
            } finally {
                $zip->close();
            }
        } catch (\Throwable $e) {
            DB::table('dependency_feeds')->updateOrInsert(['ecosystem' => $eco], ['failed' => true]);
            throw $e;
        } finally {
            if ($temp) {
                @unlink($temp);
            }
        }
    }

    /** Mirror the global index. No project identifiers or package names are sent. */
    public static function packagist(bool $full = false): void
    {
        // Manual refreshes must not race the scheduled import.
        $lock = Cache::lock('dependencies:packagist:refresh', 600);
        if (! $lock->get()) {
            throw new RuntimeException('Packagist refresh already in progress');
        }
        $key = ['ecosystem' => 'Composer'];
        try {
            $state = DB::table('dependency_feeds')->where($key)->first();
            $started = now('UTC');
            $cursor = (int) ($state->cursor ?? 0);
            // Reconcile withdrawals on the first successful sync of each UTC week.
            $full = $full || $cursor < $started->copy()->startOfWeek(0)->timestamp || $cursor > $started->timestamp;
            // Overlap the previous request start to cover timestamp boundaries and short publication delays.
            $since = $full ? 1 : max(1, $cursor - 300);
            $response = Http::acceptJson()->withUserAgent('LaraOwl (+https://laraowl.com)')
                ->timeout(90)->get('https://packagist.org/api/security-advisories/', ['updatedSince' => $since])
                ->throw();
            $advisories = $response->json('advisories');
            if (! $response->ok() || ! is_array($advisories) || ($full && ! $advisories)) {
                throw new RuntimeException('Invalid Packagist index');
            }
            DB::transaction(function () use ($advisories, $key, $full, $started, $state) {
                if ($full) {
                    DB::table('dependency_advisories')->where($key)->delete();
                }
                $seen = [];
                $batch = [];
                $count = 0;
                foreach ($advisories as $package => $entries) {
                    if (! is_array($entries) || ! array_is_list($entries) || ! $entries || ! is_string($package) || $package === '' || strlen($package) > 160) {
                        throw new RuntimeException('Invalid Packagist package');
                    }
                    foreach ($entries as $a) {
                        $id = $a['advisoryId'] ?? '';
                        $constraint = $a['affectedVersions'] ?? null;
                        if (! is_string($id) || ! preg_match('/^PKSA-[a-zA-Z0-9-]{1,123}$/D', $id) || isset($seen[$id])
                            || ($a['packageName'] ?? $package) !== $package || ! is_string($constraint) || ! trim($constraint)) {
                            throw new RuntimeException('Invalid Packagist advisory');
                        }
                        $seen[$id] = true;
                        $aliases = array_values(array_filter([$a['cve'] ?? null, $a['remoteId'] ?? null, ...array_column($a['sources'] ?? [], 'remoteId')], fn ($v) => is_string($v) && preg_match('/^(CVE|GHSA)-[a-zA-Z0-9-]{1,110}$/D', $v)));
                        $severity = strtolower($a['severity'] ?? 'unknown');
                        if ($severity === 'moderate') {
                            $severity = 'medium';
                        }
                        if (! isset(Matcher::RANK[$severity])) {
                            $severity = 'unknown';
                        }
                        $summary = mb_substr($a['title'] ?? 'Packagist advisory', 0, 400);
                        $batch[] = $key + ['package' => $package, 'advisory' => $id, 'data' => json_encode(compact('id', 'constraint', 'aliases', 'severity', 'summary'), JSON_THROW_ON_ERROR)];
                        if (count($batch) >= 100) {
                            $count += self::storeComposerBatch($batch, $full);
                            $batch = [];
                        }
                    }
                }
                if ($batch) {
                    $count += self::storeComposerBatch($batch, $full);
                }
                DB::table('dependency_feeds')->updateOrInsert($key, [
                    'failed' => false, 'synced_at' => now(), 'cursor' => (string) $started->timestamp,
                ]);
                if ($count || ! $state || $state->failed || $state->synced_at < now()->subDay()->toDateTimeString()) {
                    DB::table('dependency_instances')->where('ecosystem', 'Packagist')->where('dirty', false)->update(['dirty' => true]);
                }
            });
        } catch (\Throwable $e) {
            DB::table('dependency_feeds')->updateOrInsert($key, ['failed' => true]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private static function storeComposerBatch(array $batch, bool $full): int
    {
        if (! $full) {
            // Overlapping responses can repeat unchanged entries. Compare decoded JSON
            // so database-specific JSON formatting does not trigger a new review.
            $current = DB::table('dependency_advisories')->where('ecosystem', 'Composer')
                ->whereIn('advisory', array_column($batch, 'advisory'))->get(['advisory', 'package', 'data'])->keyBy('advisory');
            $batch = array_values(array_filter($batch, static function ($row) use ($current) {
                $previous = $current->get($row['advisory']);

                return ! $previous || $previous->package !== $row['package']
                    || json_decode($previous->data, true) != json_decode($row['data'], true);
            }));
            if (! $batch) {
                return 0;
            }
            // A delta may include only one of several advisories for a package.
            DB::table('dependency_advisories')->where('ecosystem', 'Composer')
                ->whereIn('advisory', array_column($batch, 'advisory'))->delete();
        }
        DB::table('dependency_advisories')->insert($batch);

        return count($batch);
    }

    public static function import(string $eco, iterable $rows, bool $full): void
    {
        DB::transaction(function () use ($eco, $rows, $full) {
            $q = DB::table('dependency_advisories')->where('ecosystem', $eco);
            $count = 0;
            $pending = [];
            $latest = 0;
            if ($full) {
                $q->delete();
            }
            foreach ($rows as $r) {
                $id = $r['id'] ?? '';
                if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D', $id)) {
                    throw new RuntimeException('Missing OSV identifier');
                }
                $latest = max($latest, strtotime($r['modified'] ?? '') ?: 0);
                if (! $full) {
                    (clone $q)->where('advisory', $id)->delete();
                }
                if (! empty($r['withdrawn'])) {
                    continue;
                }
                $aliases = array_values(array_filter($r['aliases'] ?? [], fn ($a) => is_string($a) && preg_match('/^(CVE|GHSA|GO|RUSTSEC|PKSA)-[a-zA-Z0-9-]{1,110}$/D', $a)));
                $severity = strtolower($r['database_specific']['severity'] ?? 'unknown');
                if ($severity === 'moderate') {
                    $severity = 'medium';
                }
                if (! in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
                    $severity = 'unknown';
                }
                if ($severity === 'unknown') {
                    foreach ($r['severity'] ?? [] as $score) {
                        if (($score['type'] ?? '') === 'CVSS_V3' && is_string($score['score'] ?? null)) {
                            $severity = self::severity($score['score']);
                            if ($severity !== 'unknown') {
                                break;
                            }
                        }
                    }
                }
                $summary = mb_substr(trim($r['summary'] ?? $r['details'] ?? 'Published security advisory'), 0, 400);
                foreach ($r['affected'] ?? [] as $a) {
                    if (($a['package']['ecosystem'] ?? null) !== $eco) {
                        continue;
                    }
                    $package = $a['package']['name'] ?? '';
                    if (! $package || strlen($package) > 160) {
                        continue;
                    }
                    $ranges = $a['ranges'] ?? [];
                    $versions = $a['versions'] ?? [];
                    $data = compact('id', 'aliases', 'severity', 'summary', 'ranges', 'versions');
                    $pending[] = ['ecosystem' => $eco, 'package' => $package, 'advisory' => $id, 'data' => json_encode($data, JSON_THROW_ON_ERROR)];
                    $count++;
                    if (count($pending) >= 100) {
                        DB::table('dependency_advisories')->insert($pending);
                        $pending = [];
                    }
                }
            }
            if ($pending) {
                DB::table('dependency_advisories')->insert($pending);
            }
            if ($full && ! $count) {
                throw new RuntimeException('Empty OSV import');
            }
            $state = ['synced_at' => now(), 'failed' => false];
            if ($latest) {
                $state['cursor'] = (string) min(time(), $latest);
            }
            DB::table('dependency_feeds')->updateOrInsert(['ecosystem' => $eco], $state);
            if ($full || $latest || $count) {
                DB::table('dependency_instances')->where('ecosystem', $eco)->update(['dirty' => true]);
            }
        });
    }
}
