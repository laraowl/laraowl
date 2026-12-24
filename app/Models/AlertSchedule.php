<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AlertSchedule extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'project_id';

    public $incrementing = false;

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
