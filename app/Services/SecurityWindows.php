<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** One short-lived buffer per evaluation. Locks and updates use the ingestion connection. */
final class SecurityWindows
{
    private array $values = [];

    private array $dirty = [];

    public function __construct(private bool $buffered = false) {}

    public function reserve(array $keys): void
    {
        if (! $keys) {
            return;
        }
        $digests = [];
        foreach ($keys as $key) {
            $digest = hash('sha256', $key);
            $digests[$digest] = ['digest' => $digest, 'samples' => '[]', 'expires_at' => 0];
        }
        // Every writer acquires rows in the same order, including when a window is new.
        ksort($digests);
        $now = now()->timestamp;
        foreach (array_chunk($digests, 200, true) as $chunk) {
            DB::table('security_windows')->upsert(array_values($chunk), ['digest'], ['digest']);
            $rows = DB::table('security_windows')->whereIn('digest', array_keys($chunk))
                ->orderBy('digest')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $this->values[$row->digest] = $row->expires_at > $now
                    ? json_decode($row->samples, true, 512, JSON_THROW_ON_ERROR) : [];
            }
        }
    }

    public function change(string $key, int $ttl, callable $update): mixed
    {
        if (! $this->buffered) {
            $run = static function () use ($key, $ttl, $update) {
                $store = new self(true);
                $result = $store->change($key, $ttl, $update);
                $store->flush();

                return $result;
            };

            return DB::transactionLevel() ? $run() : DB::transaction($run, 3);
        }
        $digest = hash('sha256', $key);
        if (! isset($this->values[$digest])) {
            $this->reserve([$key]);
        }
        $this->dirty[$digest] = now()->timestamp + $ttl;

        return $update($this->values[$digest]);
    }

    public function flush(): void
    {
        foreach (array_chunk($this->dirty, 100, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $digest => $expiry) {
                $rows[] = ['digest' => $digest, 'samples' => json_encode($this->values[$digest], JSON_THROW_ON_ERROR), 'expires_at' => $expiry];
            }
            DB::table('security_windows')->upsert($rows, ['digest'], ['samples', 'expires_at']);
        }
        $this->dirty = $this->values = [];
    }

    public static function prune(): void
    {
        $now = now()->timestamp;
        do {
            $keys = DB::table('security_windows')->where('expires_at', '<=', $now)->orderBy('expires_at')->limit(500)->pluck('digest');
            if ($keys->isNotEmpty()) {
                DB::table('security_windows')->whereIn('digest', $keys)->where('expires_at', '<=', $now)->delete();
            }
        } while ($keys->count() === 500);
    }
}
