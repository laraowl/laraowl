<?php

namespace App\Models;

use Database\Factories\ThemeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'name', 'slug', 'description', 'is_shared', 'tokens'])]
class Theme extends Model
{
    /** @use HasFactory<ThemeFactory> */
    use HasFactory;

    /**
     * Default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_shared' => false,
    ];

    /**
     * Get the user who created this custom theme.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope themes visible to the given user (owned by them or shared).
     *
     * @param  Builder<Theme>  $query
     * @return Builder<Theme>
     */
    public function scopeVisibleTo(Builder $query, ?User $user, ?string $instanceDefaultSlug = null): Builder
    {
        return $query->where(function (Builder $nested) use ($user, $instanceDefaultSlug): void {
            $nested->where('is_shared', true);

            if ($user !== null) {
                $nested->orWhere('user_id', $user->id);
            }

            if ($instanceDefaultSlug !== null) {
                $nested->orWhere('slug', $instanceDefaultSlug);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_shared' => 'boolean',
            'tokens' => 'array',
        ];
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
