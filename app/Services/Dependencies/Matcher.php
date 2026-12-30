<?php

namespace App\Services\Dependencies;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Illuminate\Support\Facades\DB;

final class Matcher
{
    private Lifecycle $support;

    public function __construct()
    {
        $this->support = new Lifecycle;
    }

    private array $memo = [];

    private array $fresh = [];

    public const RANK = ['unknown' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    // Composer follows Composer constraints. Go and Cargo use SemVer ordering,
    // including numeric prerelease identifiers and ignoring build metadata.
    public static function compare(string $a, string $b, string $eco): int
    {
        if ($eco === 'Packagist') {
            $parser = new VersionParser;

            return version_compare($parser->normalize($a), $parser->normalize($b));
        }
        $parse = static function ($v) {
            if (! preg_match('/^v?(\d+)\.(\d+)(?:\.(\d+))?(?:-([a-zA-Z0-9.-]+))?(?:\+[a-zA-Z0-9.-]+)?$/D', $v, $m)) {
                throw new \InvalidArgumentException('Unknown version');
            }

            return [[(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)], isset($m[4]) ? explode('.', $m[4]) : []];
        };
        if ($b === '0') {
            return 1;
        }
        [$av,$ap] = $parse($a);
        [$bv,$bp] = $parse($b);
        if ($av !== $bv) {
            return $av <=> $bv;
        }
        if (! $ap || ! $bp) {
            return (! $ap) <=> (! $bp);
        }
        foreach ($ap as $i => $x) {
            if (! isset($bp[$i])) {
                return 1;
            }
            $y = $bp[$i];
            if ($x === $y) {
                continue;
            }
            if (ctype_digit($x) !== ctype_digit($y)) {
                return ctype_digit($x) ? -1 : 1;
            }

            return ctype_digit($x) ? ((int) $x <=> (int) $y) : strcmp($x, $y);
        }

        return count($ap) <=> count($bp);
    }

    public static function matchRange(string $eco, string $v, array $rule): array
    {
        $hit = in_array($v, $rule['versions'] ?? [], true);
        $fixed = null;
        $known = ! empty($rule['versions']);
        if ($eco === 'Packagist' && isset($rule['constraint'])) {
            return [Semver::satisfies($v, $rule['constraint']), null];
        }
        foreach ($rule['ranges'] ?? [] as $r) {
            if (! in_array($r['type'] ?? null, ['SEMVER', 'ECOSYSTEM'], true)) {
                continue;
            }
            $open = false;
            foreach ($r['events'] ?? [] as $e) {
                if (isset($e['introduced'])) {
                    $known = true;
                    $open = $e['introduced'] === '0' || self::compare($v, $e['introduced'], $eco) >= 0;

                    continue;
                }
                $end = $e['fixed'] ?? $e['last_affected'] ?? $e['limit'] ?? null;
                if (! $open || ! $end) {
                    continue;
                }
                $cmp = self::compare($v, $end, $eco);
                if ($cmp < 0 || ($cmp === 0 && isset($e['last_affected']))) {
                    $hit = true;
                    if (isset($e['fixed']) && (! $fixed || self::compare($end, $fixed, $eco) < 0)) {
                        $fixed = $end;
                    }
                }
                $open = false;
            }
            if ($open) {
                $hit = true;
            }
        }

        return [$known ? $hit : null, $fixed];
    }

    public function scan(string $eco, array $items): array
    {
        if (count($this->memo[$eco] ?? []) > 3000) {
            $this->memo[$eco] = [];
        }
        $this->fresh[$eco] ??= Feed::fresh($eco);
        $rules = [];
        $missing = array_filter($items, fn ($i) => ! isset($this->memo[$eco][$i[0]][$i[1]]));
        foreach (array_chunk(array_unique(array_column($missing, 0)), 400) as $part) {
            foreach (DB::table('dependency_advisories')->whereIn('ecosystem', $eco === 'Packagist' ? ['Packagist', 'Composer'] : [$eco])->whereIn('package', $part)->orderBy('advisory')->get() as $row) {
                $rules[$row->package][] = json_decode($row->data, true);
            }
        }
        foreach ($rules as &$packageRules) {
            $packageRules = self::groupAliases($packageRules);
        }
        unset($packageRules);
        $report = [];
        foreach ($items as [$name,$version,$kind]) {
            $result = $this->memo[$eco][$name][$version] ??= $this->evaluate($eco, $name, $version, $rules[$name] ?? [], $this->fresh[$eco]);
            $report[] = compact('name', 'version', 'kind') + $result;
        }

        return $report;
    }

    // Merge connected identifiers before filtering by version. A third source
    // can bridge two records even when its own affected range is narrower.
    private static function groupAliases(array $rules): array
    {
        $groups = [];
        foreach ($rules as $rule) {
            $ids = [$rule['id'], ...$rule['aliases']];
            foreach ($ids as $id) {
                $ids = array_merge($ids, $groups[$id] ?? []);
            }
            $ids = array_values(array_unique($ids));
            sort($ids);
            foreach ($ids as $id) {
                $groups[$id] = $ids;
            }
        }
        foreach ($rules as &$rule) {
            $rule['ids'] = $groups[$rule['id']];
        }

        return $rules;
    }

    private static function affected(array $rule): array
    {
        if (isset($rule['constraint'])) {
            return [$rule['constraint']];
        }
        $labels = [];
        foreach ($rule['ranges'] ?? [] as $range) {
            if (! in_array($range['type'] ?? '', ['SEMVER', 'ECOSYSTEM'], true)) {
                continue;
            }
            $start = null;
            foreach ($range['events'] ?? [] as $event) {
                if (isset($event['introduced'])) {
                    $start = $event['introduced'] === '0' ? '' : '≥ '.$event['introduced'];
                } elseif ($start !== null && ($end = $event['fixed'] ?? $event['last_affected'] ?? $event['limit'] ?? null)) {
                    $labels[] = trim($start.(isset($event['last_affected']) ? ' ≤ ' : ' < ').$end);
                    $start = null;
                }
            }
            if ($start !== null) {
                $labels[] = $start ?: 'All versions';
            }
        }

        return $labels ?: array_slice($rule['versions'] ?? [], 0, 10);
    }

    private function evaluate(string $eco, string $name, string $version, array $rules, bool $fresh): array
    {
        $lifecycle = $this->support->lookup($eco, $name, $version);
        $findings = [];
        $unknown = ! $fresh || in_array($name, ['php', 'rustc'], true) || str_starts_with($name, 'ext-');
        foreach ($rules as $rule) {
            try {
                [$hit,$fixed] = self::matchRange($eco, $version, $rule);
            } catch (\Throwable) {
                $hit = null;
            }
            if ($hit === null) {
                $unknown = true;
            }
            if (! $hit) {
                continue;
            }
            $key = $rule['ids'][0];
            $prior = $findings[$key] ?? null;
            $entry = ['ref' => $rule['id'], 'summary' => $rule['summary'], 'severity' => $rule['severity'], 'type' => 'dependency-vulnerability'];
            if ($prior && self::RANK[$prior['severity']] >= self::RANK[$entry['severity']]) {
                $entry = $prior;
            }
            $entry['ids'] = $rule['ids'];
            $entry['fixed'] = $fixed ?? $prior['fixed'] ?? null;
            $entry['affected'] = array_values(array_unique(array_merge($prior['affected'] ?? [], self::affected($rule))));
            $findings[$key] = $entry;
        }
        if (in_array($lifecycle['status'] ?? null, ['EOL soon', 'Unsupported'], true)) {
            $ended = $lifecycle['status'] === 'Unsupported';
            $findings['eol-'.$lifecycle['until']] = ['ref' => 'EOL', 'summary' => 'Security support '.($ended ? 'ended' : 'ends').' on '.$lifecycle['until'].'. Review the upstream upgrade guide.', 'severity' => $ended ? 'high' : ($lifecycle['days'] <= 30 ? 'medium' : 'low'), 'fixed' => null, 'type' => 'runtime-eol'];
        }

        return compact('findings', 'lifecycle', 'unknown');
    }
}
