<?php

namespace App\Policies;

use App\Models\Theme;
use App\Models\User;
use App\Services\ThemeService;
use Illuminate\Auth\Access\Response;

class ThemePolicy
{
    public function __construct(public ThemeService $themeService) {}

    /**
     * Determine whether the user can update the theme.
     */
    public function update(User $user, Theme $theme): Response
    {
        if (! $theme->is_shared && $theme->user_id !== $user->id) {
            return Response::denyAsNotFound();
        }

        if ($theme->slug === $this->themeService->instanceDefaultThemeSlug()) {
            return $user->isInstanceOperator()
                ? Response::allow()
                : Response::deny('Only the instance operator can modify the active instance default theme.');
        }

        if ($theme->user_id === $user->id || ($theme->is_shared && $user->isInstanceOperator())) {
            return Response::allow();
        }

        return Response::deny();
    }

    /**
     * Determine whether the user can delete the theme.
     */
    public function delete(User $user, Theme $theme): Response
    {
        return $this->update($user, $theme);
    }
}
