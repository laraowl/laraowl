<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AlertDelivery extends Model
{
    public $timestamps = false;

    protected $hidden = ['recipient_hash', 'payload', 'lease', 'dedupe_key'];

    public function scopeInbox(Builder $query): Builder
    {
        return $query->where('transport', 'inbox');
    }

    public function scopeEmail(Builder $query): Builder
    {
        return $query->where('transport', 'email');
    }

    public function scopeIntegrations(Builder $query): Builder
    {
        return $query->where('transport', 'integration');
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(AlertIncident::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
