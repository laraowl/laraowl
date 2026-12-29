<?php

namespace App\Models;

use App\Concerns\PrunesByRollupRetention;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecordGroupRollup extends Model
{
    use MassPrunable, PrunesByRollupRetention;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'bucket' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function prunable(): Builder
    {
        return $this->prunableByRollupRetention();
    }

    /**
     * Limit the query to the hours covered by the requested period.
     *
     * @see RecordUserBucket::scopeForPeriod()
     */
    public function scopeForPeriod(Builder $query, ?string $period, ?string $from = null, ?string $to = null): Builder
    {
        if ($period === 'custom' && $from && $to) {
            return $query->whereBetween('bucket', [$from, strlen($to) === 10 ? $to.' 23:59:59.999999' : $to]);
        }

        return $query->where('bucket', '>=', Record::monitoringStart($period)->startOfHour());
    }
}
