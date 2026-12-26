<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AppearanceUpdateRequest;
use App\Http\Requests\Settings\InstanceDefaultThemeRequest;
use App\Services\ThemeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AppearanceController extends Controller
{
    public function __construct(public ThemeService $themeService) {}

    /**
     * Show the appearance and theme settings page.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $canManageInstanceDefault = $user?->isInstanceOperator() ?? false;

        return Inertia::render('settings/appearance', [
            'themes' => $this->themeService->availableFor($user),
            'fonts' => $this->themeService->fontOptions(),
            'canManageInstanceDefault' => $canManageInstanceDefault,
            'hasInstanceDefaultOverride' => $canManageInstanceDefault
                ? $this->themeService->hasInstanceDefaultOverride()
                : false,
            'envDefault' => $canManageInstanceDefault
                ? [
                    'theme' => (string) config('themes.default', 'default'),
                    'appearance' => (string) config('themes.default_appearance', 'dark'),
                ]
                : null,
        ]);
    }

    /**
     * Update the authenticated user's theme and appearance preferences.
     */
    public function update(AppearanceUpdateRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $updates = [];

        if (array_key_exists('appearance', $validated)) {
            $updates['appearance'] = $validated['appearance'] ?: null;
        }

        if (array_key_exists('theme', $validated)) {
            $updates['theme'] = $validated['theme'] ?: null;
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
            $this->themeService->resetMemo();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Appearance updated.'),
        ]);

        return back();
    }

    /**
     * Update the instance-wide default theme and appearance mode (operator only).
     */
    public function updateInstanceDefault(InstanceDefaultThemeRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $this->themeService->setInstanceDefaults(
            $validated['theme'],
            $validated['appearance'],
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Instance default theme updated.'),
        ]);

        return back();
    }

    /**
     * Reset instance-wide defaults back to the environment configuration (operator only).
     */
    public function resetInstanceDefault(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isInstanceOperator() ?? false, 403);

        $this->themeService->resetInstanceDefaults();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Instance default reset to environment configuration.'),
        ]);

        return back();
    }
}
