<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AlertRead extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    public function notice(): BelongsTo
    {
        return $this->belongsTo(AlertDelivery::class, 'notice_id');
    }
}
