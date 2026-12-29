<?php

namespace App\Services\Dependencies;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnexpectedValueException;

final class Lifecycle
{
    public const PRODUCTS = [
        'Packagist' => ['php' => 'php', 'laravel/framework' => 'laravel'],
        'Go' => ['stdlib' => 'go'],
        'crates.io' => ['rustc' => 'rust'],
    ];

    private ?array $snapshots = null;

    // Each provider has an independent last-known-good snapshot.
    public static function sync(string $product, string $provider, bool $due, ReleaseSources $sources = new ReleaseSources): void
    {
        $key = compact('product', 'provider');
        $previous = DB::table('dependency_lifecycles')->where($key)->first();
        // Due on the same UTC hour the next day. Failed sources retry hourly.
        if ($due && $previous && ! $previous->failed_at && $previous->synced_at > now()->subDay()->endOfHour()->toDateTimeString()) {
            return;
        }
        try {
            $lines = $sources->fetch($product, $provider);
            $old = json_decode($previous->releases ?? '{}', true);
            // Public support tables rotate. Reject a truncated response that drops a
            // still-supported line. Keep historical deadlines once a branch ages out.
            if ($provider === 'official' && in_array($product, ['php', 'laravel'], true)) {
                foreach (array_diff_key($old, $lines) as $line => $previousLine) {
                    if ($previousLine['until'] >= now('UTC')->toDateString()) {
                        throw new UnexpectedValueException('Incomplete support table');
                    }
                    $lines[$line] = $previousLine;
                }
            }
            if ($provider === 'endoflife.date' && array_diff_key($old, $lines)) {
                throw new UnexpectedValueException('Incomplete release history');
            }
            foreach ($lines as $line => $release) {
                if (isset($old[$line]['latest']) && (! isset($release['latest']) || version_compare($release['latest'], $old[$line]['latest'], '<'))) {
                    throw new UnexpectedValueException('Older release snapshot');
                }
            }
            $values = ['releases' => json_encode($lines, JSON_THROW_ON_ERROR), 'synced_at' => now(), 'failed_at' => null];
        } catch (Throwable $e) {
            if ($previous && ! $previous->failed_at) {
                self::save($key, ['failed_at' => now()]);
            }
            throw $e;
        }
        self::save($key, $values);
    }

    private static function save(array $key, array $values): void
    {
        DB::transaction(function () use ($key, $values) {
            DB::table('dependency_lifecycles')->updateOrInsert($key, $values);
            foreach (self::PRODUCTS as $eco => $products) {
                if (in_array($key['product'], $products, true)) {
                    DB::table('dependency_instances')->where('ecosystem', $eco)->where('dirty', false)->update(['dirty' => true]);
                }
            }
        }, 3);
    }

    private function load(): array
    {
        $snapshots = [];
        foreach (DB::table('dependency_lifecycles')->get() as $row) {
            $snapshots[$row->product][$row->provider] = [
                'lines' => json_decode($row->releases, true, flags: JSON_THROW_ON_ERROR),
                'synced' => $row->synced_at,
                'fresh' => ! $row->failed_at && $row->synced_at >= now()->subHours(48)->toDateTimeString(),
            ];
        }

        return $snapshots;
    }

    public function lookup(string $eco, string $name, string $version): ?array
    {
        $product = self::PRODUCTS[$eco][$name] ?? null;
        if (! $product) {
            return null;
        }
        $this->snapshots ??= $this->load();
        $sources = $this->snapshots[$product] ?? [];
        $parts = explode('.', $version);
        $line = implode('.', array_slice($parts, 0, 2));
        if ($product === 'laravel' && ! isset($sources['official']['lines'][$line]) && ! isset($sources['endoflife.date']['lines'][$line])) {
            $line = $parts[0];
        }
        $official = $sources['official']['lines'][$line] ?? null;
        $catalog = $sources['endoflife.date']['lines'][$line] ?? null;
        $primary = $official && ($sources['official']['fresh'] || ! $catalog || ! $sources['endoflife.date']['fresh']);
        $provider = $primary ? 'official' : 'endoflife.date';
        $release = $primary ? $official : $catalog;
        if (! $release) {
            return ['status' => 'Unknown', 'fresh' => false, 'until' => null, 'days' => null, 'latest' => null, 'line' => $line];
        }
        $fresh = $sources[$provider]['fresh'];
        $synced = $sources[$provider]['synced'];
        $latest = $release['latest'] ?? (($sources['endoflife.date']['fresh'] ?? false) ? ($catalog['latest'] ?? null) : null);
        // A release catalog can lag behind the official Rust and Go channels.
        $superseded = false;
        if (($sources['official']['fresh'] ?? false) && in_array($product, ['rust', 'go'], true)) {
            $channels = $sources['official']['lines'];
            $superseded = version_compare($line, (string) array_key_first($channels), '<')
                || ($product === 'rust' && $official && version_compare($version, $official['latest'], '<'));
        }
        $until = $release['until'];
        $active = $release['active'] ?? null;
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $days = $until === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($until, 'UTC'), false);
        $status = match (true) {
            ! $fresh => 'Stale',
            $days === null && $superseded => 'Superseded',
            $days === null => ($release['maintained'] ?? false) ? 'Supported' : 'Unknown',
            $days < 0 || ($days === 0 && in_array($product, ['go', 'rust'], true)) => 'Unsupported',
            $days <= 90 => 'EOL soon',
            $active && $active < $today->toDateString() => 'Security only',
            default => 'Supported',
        };

        return compact('line', 'status', 'until', 'active', 'days', 'latest', 'fresh', 'synced', 'provider');
    }
}
