<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ThemeStoreRequest;
use App\Http\Requests\Settings\ThemeUpdateRequest;
use App\Models\Theme;
use App\Services\ThemeService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ThemeController extends Controller
{
    private const MAX_SLUG_RETRIES = 5;

    public function __construct(public ThemeService $themeService) {}

    /**
     * Create a new custom theme with slug collision retries.
     */
    public function store(ThemeStoreRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $name = trim($validated['name']);
        $description = isset($validated['description']) && trim((string) $validated['description']) !== ''
            ? trim((string) $validated['description'])
            : null;
        $isShared = (bool) ($validated['is_shared'] ?? false);
        $shouldApply = (bool) ($validated['apply'] ?? true);
        $tokens = $this->themeService->normalizeTokens($validated['tokens']);

        $theme = null;

        for ($attempt = 0; $attempt < self::MAX_SLUG_RETRIES; $attempt++) {
            try {
                $theme = DB::transaction(function () use ($user, $name, $description, $isShared, $shouldApply, $tokens): Theme {
                    $created = Theme::query()->create([
                        'user_id' => $user->id,
                        'name' => $name,
                        'slug' => $this->themeService->generateUniqueSlug($name),
                        'description' => $description,
                        'is_shared' => $isShared,
                        'tokens' => $tokens,
                    ]);

                    if ($shouldApply) {
                        $user->forceFill(['theme' => $created->slug])->save();
                    }

                    return $created;
                });

                break;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::MAX_SLUG_RETRIES - 1) {
                    throw $exception;
                }
            }
        }

        $this->themeService->resetMemo();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Theme ":name" created.', ['name' => $theme->name]),
        ]);

        return back();
    }

    /**
     * Update an existing custom theme.
     */
    public function update(ThemeUpdateRequest $request, Theme $theme): RedirectResponse
    {
        $validated = $request->validated();
        $wasShared = $theme->is_shared;
        $nextShared = (bool) ($validated['is_shared'] ?? $theme->is_shared);

        DB::transaction(function () use ($theme, $validated, $wasShared, $nextShared): void {
            $theme->update([
                'name' => trim($validated['name']),
                'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                    ? trim((string) $validated['description'])
                    : null,
                'is_shared' => $nextShared,
                'tokens' => $this->themeService->normalizeTokens($validated['tokens']),
            ]);

            if ($wasShared && ! $nextShared) {
                $this->themeService->handleThemeUnshared($theme);
            }
        });

        $this->themeService->resetMemo();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Theme ":name" updated.', ['name' => $theme->name]),
        ]);

        return back();
    }

    /**
     * Delete a custom theme.
     */
    public function destroy(Theme $theme): RedirectResponse
    {
        Gate::authorize('delete', $theme);

        $name = $theme->name;

        DB::transaction(function () use ($theme): void {
            $this->themeService->handleThemeDeleted($theme);
            $theme->delete();
        });

        $this->themeService->resetMemo();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Theme ":name" deleted.', ['name' => $name]),
        ]);

        return back();
    }
}
