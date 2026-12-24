<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class AlertIncident extends Model
{
    public $timestamps = false;

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(AlertDelivery::class, 'incident_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
