<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    /**
     * Get the prunable model query.
     *
     * Cutoffs are fixed when the query is built and paired with a project id,
     * so every pass is a range scan on (project_id, created_at) and pruning
     * stops once the backlog is gone. Comparing against the database clock
     * scanned the whole table per pass and kept matching newly expired rows.
     */
    public function prunable(): Builder
    {
        $projects = Project::query()
            ->where('retention_days', '>', 0)
            ->get(['id', 'retention_days']);

        if ($projects->isEmpty()) {
            return static::query()->whereRaw('1 = 0');
        }

        return static::query()->where(function (Builder $query) use ($projects) {
            foreach ($projects as $project) {
                $query->orWhere(function (Builder $builder) use ($project) {
                    $builder->where('project_id', $project->id)
                        ->where('created_at', '<', now()->subDays($project->retention_days));
                });
            }
        });
    }
}
