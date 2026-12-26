<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Fillable(['key', 'value'])]
class InstanceSetting extends Model
{
    public const CACHE_KEY = 'instance_settings:all';

    private const CACHE_TTL_SECONDS = 21600;

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'key';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The data type of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Retrieve a cached instance setting value, falling back to DB if cache is down.
     */
    public static function getValue(string $key, ?string $default = null): ?string
    {
        $all = self::allCached();

        if (! array_key_exists($key, $all) || $all[$key] === null) {
            return $default;
        }

        return $all[$key];
    }

    /**
     * Determine whether an instance setting has an explicit stored override.
     */
    public static function hasValue(string $key): bool
    {
        $all = self::allCached();

        return array_key_exists($key, $all) && $all[$key] !== null;
    }

    /**
     * Load all instance settings as a single cached associative array.
     *
     * Caching an array (even when empty) avoids cache-miss write amplification
     * on fresh installations where no setting rows exist yet.
     *
     * @return array<string, string|null>
     */
    public static function allCached(): array
    {
        $cacheHealthy = true;

        try {
            $cached = Cache::get(self::CACHE_KEY);

            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable $exception) {
            $cacheHealthy = false;
            report($exception);
        }

        try {
            /** @var array<string, string|null> $values */
            $values = static::query()->pluck('value', 'key')->all();
        } catch (QueryException) {
            // Table may not exist yet (e.g., error pages before migrations run).
            return [];
        }

        if ($cacheHealthy) {
            try {
                Cache::put(self::CACHE_KEY, $values, now()->addSeconds(self::CACHE_TTL_SECONDS));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $values;
    }

    /**
     * Persist an instance setting value and refresh the cache after commit.
     */
    public static function setValue(string $key, ?string $value): void
    {
        if ($value === null) {
            static::query()->whereKey($key)->delete();
        } else {
            static::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $value],
            );
        }

        DB::afterCommit(static function (): void {
            self::flushCache();
        });
    }

    /**
     * Clear the cached instance settings map.
     */
    public static function flushCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
