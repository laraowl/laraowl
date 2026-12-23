<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Integration extends Model
{
    protected $fillable = [
        'project_id',
        'name',
        'type',
        'data',
        'is_enabled',
        'status',
        'last_error',
    ];

    protected $hidden = ['data', 'last_error'];

    protected $casts = [
        'data' => 'array',
        'is_enabled' => 'boolean',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function alertRules()
    {
        return $this->belongsToMany(AlertRule::class, 'alert_rule_integration');
    }
}
