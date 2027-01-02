<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Support\Collection;

class Record extends Model
{
    use HasFactory, MassPrunable;

    public $timestamps = false;

    protected $fillable = [
        'project_id',
        'issue_id',
        'type',
        'payload',
        'fingerprint',
        'user_key',
        'ip',
        'trace_id',
        'message',
        'created_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    /**
     * Query Scopes
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeLast24Hours($query)
    {
        return $query->where('created_at', '>=', now()->subDay());
    }

    public function scopeForPeriod($query, ?string $period, ?string $from = null, ?string $to = null)
    {
        if ($period === 'custom' && $from && $to) {
            return $query->whereBetween('created_at', [$from, strlen($to) === 10 ? $to.' 23:59:59.999999' : $to]);
        }

        // Floored to the minute so a raw count and the minute-bucketed rollups
        // cover exactly the same window, which lets the rollups supply a
        // paginator's total instead of a COUNT(*) over every record.
        return $query->where('created_at', '>=', static::monitoringStart($period));
    }

    /**
     * Resolve a dashboard period into the instant its window opens.
     *
     * An unrecognised period must never widen the window: returning the query
     * unfiltered turned every such call into a full table scan.
     */
    public static function periodStartsAt(?string $period): CarbonInterface
    {
        return match ($period) {
            '1h' => now()->subHour(),
            '7d' => now()->subDays(7),
            '14d' => now()->subDays(14),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };
    }

    /** Include the current, partial minute exactly once in rolling charts. */
    public static function monitoringStart(?string $period): CarbonInterface
    {
        return static::periodStartsAt($period)->startOfMinute()->addMinute();
    }

    public function scopeFailed($query)
    {
        return $query->where(function ($q) {
            $q->where('payload->status', 'failed')
                ->orWhere('payload->status_code', '>=', 400);
        });
    }

    // Laravel calls this directly for model:prune --pretend. Keep the
    // preview compact even when thousands of projects share a retention rule.
    public function prunable(): Builder
    {
        $now = now()->toImmutable();
        $days = Project::query()->where('retention_days', '>', 0)->distinct()->pluck('retention_days');

        if ($days->isEmpty()) {
            return static::query()->whereRaw('1 = 0');
        }

        return static::query()->where(function (Builder $query) use ($days, $now) {
            foreach ($days as $day) {
                $query->orWhere(function (Builder $builder) use ($day, $now) {
                    $builder->whereIn('project_id', Project::query()->select('id')->where('retention_days', $day))
                        ->where('created_at', '<', $now->subDays((int) $day));
                });
            }
        });
    }

    // Freeze both bounds once. Late arrivals and newly expired records wait
    // for the next run. Limit the number of predicates as well as each delete.
    public function pruneAll(int $chunkSize = 1000): int
    {
        $now = now()->toImmutable();
        $last = static::max('id');
        if ($last === null) {
            return 0;
        }

        $total = 0;
        $size = max(1, $chunkSize);
        Project::query()->where('retention_days', '>', 0)
            ->select(['id', 'retention_days'])->chunkById(64, function (Collection $projects) use ($now, $last, $size, &$total) {
                $query = static::query()->where('id', '<=', $last)->where(function (Builder $query) use ($projects, $now) {
                    foreach ($projects->groupBy('retention_days') as $days => $group) {
                        $query->orWhere(fn (Builder $q) => $q->whereIn('project_id', $group->pluck('id'))
                            ->where('created_at', '<', $now->subDays((int) $days)));
                    }
                })->limit($size);

                do {
                    $count = (clone $query)->delete();
                    if ($count > 0) {
                        $total += $count;
                        event(new ModelsPruned(static::class, $total));
                    }
                } while ($count === $size);
            });

        return $total;
    }
}
