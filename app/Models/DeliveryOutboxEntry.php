<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DeliveryOutboxEntry extends Model
{
    public $timestamps = false;

    protected $table = 'delivery_outbox';

    protected $hidden = ['body', 'lease'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
