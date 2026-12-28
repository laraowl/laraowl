<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Issue extends Model
{
    public ?string $alertEnvironment = null;

    protected $fillable = [
        'project_id',
        'hash',
        'type',
        'title',
        'message',
        'status',
        'priority',
        'assigned_to',
        'occurrences_count',
        'users_count',
        'first_seen_at',
        'last_seen_at',
    ];

    public function getRouteKeyName(): string
    {
        return 'issue_number';
    }

    // Keep the counter and insert in one transaction, including firstOrCreate races.
    // Only new fingerprints contend on this project's row. Never recycle a deleted number.
    protected function performInsert(Builder $query): bool
    {
        return $this->getConnection()->transaction(function () use ($query) {
            $project = Project::on($this->getConnectionName())->whereKey($this->project_id)->toBase();
            $project->increment('last_issue_number');
            $this->issue_number = $project->value('last_issue_number');

            return parent::performInsert($query);
        });
    }

    protected $hidden = ['security_context'];

    protected $casts = [
        'security_context' => 'array',
        'issue_number' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /**
     * Get the absolute URL to this issue.
     *
     * Built against the configured app URL so it stays correct when generated
     * outside of an HTTP request, such as from a queued job or scheduled command.
     */
    public function url(): string
    {
        $this->loadMissing('project.team');

        return rtrim(config('app.url'), '/').route('issues.show', [
            'current_team' => $this->project->team,
            'project' => $this->project,
            'issue' => $this,
        ], absolute: false);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(IssueActivity::class);
    }
}
