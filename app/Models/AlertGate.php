<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AlertGate extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'gate';

    protected $keyType = 'string';

    public $incrementing = false;

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'rule_id');
    }
}
